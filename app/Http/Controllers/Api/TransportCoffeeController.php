<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CoffeeType;
use App\Models\Fund;
use App\Models\FundTransaction;
use App\Models\PaymentExpense;
use App\Models\TransportCoffeeOp;
use App\Models\User;
use App\Services\Leaders;
use App\Services\RolePermissions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * «النقل والقهوة», one screen: a member's transport paid (an expense «تنقل» in the payments, out of the fund) or coffee
 * sold to a member (its kind and how many, the money into the fund), and the kinds of coffee with their price.
 */
class TransportCoffeeController extends Controller
{
    private const MESSAGES = [
        'member_id.required' => 'اختر العضو',
        'amount.required' => 'أدخل السعر',
        'amount.min' => 'السعر غير صحيح',
        'coffee_type_id.required' => 'اختر نوع القهوة',
        'name.required' => 'أدخل اسم النوع',
        'price.required' => 'أدخل السعر',
    ];

    /** The operations (newest first), the coffee kinds, the members and the funds */
    public function index(Request $request)
    {
        $me = $request->user();
        RolePermissions::require($me, [['transportCoffee', 'view']]);

        return response()->json([
            'data' => TransportCoffeeOp::with(['member:id,first_name,last_name,photo,position', 'fund:id,name'])
                ->orderByDesc('op_date')->orderByDesc('id')->limit(500)->get(),
            'types' => CoffeeType::orderBy('name')->get(),
            'members' => User::where(fn ($q) => $q->whereNull('status')->orWhere('status', 'active'))
                ->whereNotIn('id', Leaders::hiddenFor($me))
                ->orderBy('first_name')
                ->get(['id', 'first_name', 'last_name', 'photo', 'position']),
            'funds' => Fund::where('status', true)->orderBy('id')->get(['id', 'name', 'type', 'current_balance']),
        ]);
    }

    public function store(Request $request)
    {
        RolePermissions::require($request->user(), [['transportCoffee', 'add']]);
        $data = $request->validate([
            'kind' => 'required|in:transport,coffee',
            'member_id' => 'required|exists:users,id',
            'amount' => 'required_if:kind,transport|nullable|numeric|min:0.01',
            'coffee_type_id' => 'required_if:kind,coffee|nullable|exists:coffee_types,id',
            'quantity' => 'nullable|integer|min:1|max:1000',
            'fund_id' => 'nullable|exists:funds,id',
            'op_date' => 'nullable|date',
        ], self::MESSAGES + ['amount.required_if' => 'أدخل السعر', 'coffee_type_id.required_if' => 'اختر نوع القهوة']);

        $member = User::find($data['member_id']);
        $who = trim($member->first_name . ' ' . $member->last_name);
        $day = $data['op_date'] ?? now()->toDateString();
        $fundId = $data['fund_id'] ?? null;

        $op = DB::transaction(function () use ($data, $request, $who, $day, $fundId) {
            if ($data['kind'] === TransportCoffeeOp::TRANSPORT) {
                $amount = round((float) $data['amount'], 2);
                // A payment «مصاريف التنقل» to the member, as on «المصاريف والمدفوعات»
                $payment = PaymentExpense::create([
                    'transaction_type' => 'دفع',
                    'individuals_id' => $data['member_id'],
                    'amount' => $amount,
                    'payment_method' => 'نقدا',
                    'Payments_data' => $day,
                    'amount_Nature' => 'مصاريف التنقل',
                    'Occasion_Reason_numper' => 'مصاريف النقل',
                    'fund_id' => $fundId,
                    'Number_of_months' => 1,
                ]);
                $tx = $fundId ? $this->move($fundId, -$amount, 'سحب', 'دفع/مصروف (مصاريف التنقل) - ' . $who, $day, $request->user()->id) : null;
                if ($tx) {
                    $tx->update(['payment_expenses_id' => $payment->id]);
                }

                return TransportCoffeeOp::create([
                    'kind' => TransportCoffeeOp::TRANSPORT, 'member_id' => $data['member_id'], 'amount' => $amount,
                    'fund_id' => $fundId, 'payment_expense_id' => $payment->id, 'fund_transaction_id' => $tx?->id,
                    'op_date' => $day, 'created_by' => $request->user()->id,
                ]);
            }

            // Coffee sold: its kind's price × how many, into the fund
            $type = CoffeeType::findOrFail($data['coffee_type_id']);
            $qty = (int) ($data['quantity'] ?? 1);
            $amount = round($type->price * $qty, 2);
            $label = $qty > 1 ? "{$type->name} × {$qty}" : $type->name;
            $tx = $fundId ? $this->move($fundId, $amount, 'إيداع', "بيع قهوة ({$label}) - {$who}", $day, $request->user()->id) : null;

            return TransportCoffeeOp::create([
                'kind' => TransportCoffeeOp::COFFEE, 'member_id' => $data['member_id'], 'amount' => $amount,
                'coffee_type_id' => $type->id, 'coffee_name' => $type->name, 'unit_price' => $type->price, 'quantity' => $qty,
                'fund_id' => $fundId, 'fund_transaction_id' => $tx?->id, 'op_date' => $day, 'created_by' => $request->user()->id,
            ]);
        });

        return response()->json(['message' => 'تم التسجيل', 'data' => $op->load(['member:id,first_name,last_name,photo,position', 'fund:id,name'])], 201);
    }

    /** Undoes an operation: its expense / its money in the fund go too */
    public function destroy(Request $request)
    {
        RolePermissions::require($request->user(), [['transportCoffee', 'delete']]);
        $request->validate(['id' => 'required|exists:transport_coffee_ops,id']);
        $op = TransportCoffeeOp::findOrFail($request->id);

        DB::transaction(function () use ($op) {
            if ($op->fund_transaction_id && ($tx = FundTransaction::find($op->fund_transaction_id))) {
                $fund = Fund::lockForUpdate()->find($tx->fund_id);
                if ($fund) {
                    $fund->current_balance += $tx->type === 'إيداع' ? -$tx->amount : $tx->amount;
                    $fund->save();
                }
                $tx->delete();
            }
            if ($op->payment_expense_id) {
                PaymentExpense::where('id', $op->payment_expense_id)->delete();
            }
            $op->delete();
        });

        return response()->json(['message' => 'تم الحذف']);
    }

    public function storeType(Request $request)
    {
        RolePermissions::require($request->user(), [['transportCoffee', 'manageTypes']]);
        $data = $request->validate(['name' => 'required|string|max:100', 'price' => 'required|numeric|min:0'], self::MESSAGES);

        return response()->json(['data' => CoffeeType::create($data)], 201);
    }

    public function updateType(Request $request)
    {
        RolePermissions::require($request->user(), [['transportCoffee', 'manageTypes']]);
        $data = $request->validate([
            'id' => 'required|exists:coffee_types,id',
            'name' => 'required|string|max:100',
            'price' => 'required|numeric|min:0',
        ], self::MESSAGES);
        $type = CoffeeType::findOrFail($data['id']);
        $type->update(collect($data)->except('id')->all());

        return response()->json(['data' => $type]);
    }

    /** A kind gone: the coffee already sold keeps its name and price */
    public function destroyType(Request $request)
    {
        RolePermissions::require($request->user(), [['transportCoffee', 'manageTypes']]);
        $request->validate(['id' => 'required|exists:coffee_types,id']);
        CoffeeType::where('id', $request->id)->delete();

        return response()->json(['message' => 'تم الحذف']);
    }

    /** Money into (+) or out of (−) a fund, recorded as its movement */
    private function move($fundId, float $delta, string $type, string $description, string $day, $by): FundTransaction
    {
        $fund = Fund::lockForUpdate()->findOrFail($fundId);
        $fund->current_balance += $delta;
        $fund->save();

        return FundTransaction::create([
            'fund_id' => $fund->id,
            'type' => $type,
            'amount' => abs($delta),
            'transaction_date' => $day,
            'description' => $description,
            'created_by' => $by,
        ]);
    }
}
