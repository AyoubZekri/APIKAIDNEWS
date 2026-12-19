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
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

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
                ->orderByDesc('op_date')->orderByDesc('id')->limit(500)->get()
                // Until when each may still be edited or deleted (ms; null: always, a leader)
                ->each(fn (TransportCoffeeOp $o) => $o->setAttribute('editable_until', Leaders::editableUntil($me, $o->created_at))),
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
        $data = $this->validated($request);
        $op = DB::transaction(fn () => $this->apply(new TransportCoffeeOp(), $data, $request->user()->id));

        return response()->json(['message' => 'تم التسجيل', 'data' => $op->load(['member:id,first_name,last_name,photo,position', 'fund:id,name'])], 201);
    }

    /** Changes an operation: what it did (the expense, the money in or out of the fund) is undone, then done again */
    public function update(Request $request)
    {
        // Who adds also edits and marks paid (a role saved before «تعديل» existed has only «إضافة»)
        RolePermissions::require($request->user(), [['transportCoffee', 'edit'], ['transportCoffee', 'add']]);
        $request->validate(['id' => 'required|exists:transport_coffee_ops,id']);
        $data = $this->validated($request);
        $op = TransportCoffeeOp::findOrFail($request->id);
        // Anyone but a leader: only in the ten minutes after it was added
        Leaders::guardEdit($request->user(), $op->created_at);
        $op = DB::transaction(function () use ($op, $data, $request) {
            $this->undo($op);

            return $this->apply($op, $data, $request->user()->id);
        });

        return response()->json(['message' => 'تم التعديل', 'data' => $op->load(['member:id,first_name,last_name,photo,position', 'fund:id,name'])]);
    }

    /** Undoes one operation (id) or several (ids): their expense / their money in the fund go too */
    public function destroy(Request $request)
    {
        RolePermissions::require($request->user(), [['transportCoffee', 'delete']]);
        $request->validate([
            'id' => 'required_without:ids|exists:transport_coffee_ops,id',
            'ids' => 'required_without:id|array|min:1',
            'ids.*' => 'integer|exists:transport_coffee_ops,id',
        ]);
        $ids = $request->filled('ids') ? $request->ids : [$request->id];

        $ops = TransportCoffeeOp::whereIn('id', $ids)->get();
        $ops->each(fn (TransportCoffeeOp $op) => Leaders::guardEdit($request->user(), $op->created_at));
        DB::transaction(function () use ($ops) {
            foreach ($ops as $op) {
                $this->undo($op);
                $op->delete();
            }
        });

        return response()->json(['message' => 'تم الحذف']);
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'kind' => 'required|in:transport,coffee',
            'member_id' => 'required|exists:users,id',
            'amount' => 'required_if:kind,transport|nullable|numeric|min:0.01',
            // Coffee: its kinds (items), or one kind (coffee_type_id, quantity)
            'coffee_type_id' => ['nullable', Rule::requiredIf(fn () => $request->input('kind') === TransportCoffeeOp::COFFEE && ! $request->filled('items')), 'exists:coffee_types,id'],
            'quantity' => 'nullable|integer|min:1|max:1000',
            'items' => 'nullable|array|min:1|max:50',
            'items.*.coffee_type_id' => 'required|distinct|exists:coffee_types,id',
            'items.*.quantity' => 'nullable|integer|min:1|max:1000',
            'paid' => 'nullable|numeric|min:0',
            'fund_id' => 'nullable|exists:funds,id',
            'op_date' => 'nullable|date',
        ], self::MESSAGES + ['amount.required_if' => 'أدخل السعر', 'coffee_type_id.required_if' => 'اختر نوع القهوة', 'paid.min' => 'المبلغ المدفوع غير صحيح']);
    }

    /**
     * Records the operation: transport is a payment «مصاريف التنقل» to the member out of the fund, coffee is its kind's
     * price × how many into the fund. Only what was paid moves; the rest is owed (coffee: a debt on the member).
     */
    private function apply(TransportCoffeeOp $op, array $data, $by): TransportCoffeeOp
    {
        $member = User::find($data['member_id']);
        $who = trim($member->first_name . ' ' . $member->last_name);
        $day = $data['op_date'] ?? ($op->op_date?->toDateString() ?? now()->toDateString());
        $fundId = $data['fund_id'] ?? null;

        if ($data['kind'] === TransportCoffeeOp::TRANSPORT) {
            $amount = round((float) $data['amount'], 2);
            $fields = ['coffee_type_id' => null, 'coffee_name' => null, 'unit_price' => null, 'quantity' => null, 'items' => null];
        } else {
            // One row for all the kinds: each with its name, price and how many
            $wanted = $data['items'] ?? [['coffee_type_id' => $data['coffee_type_id'], 'quantity' => $data['quantity'] ?? 1]];
            $items = collect($wanted)->map(function ($w) {
                $type = CoffeeType::findOrFail($w['coffee_type_id']);

                return ['coffee_type_id' => $type->id, 'name' => $type->name, 'unit_price' => (float) $type->price, 'quantity' => (int) ($w['quantity'] ?? 1)];
            })->values()->all();
            $amount = round(collect($items)->sum(fn ($i) => $i['unit_price'] * $i['quantity']), 2);
            $one = count($items) === 1 ? $items[0] : null;
            $fields = [
                'coffee_type_id' => $one['coffee_type_id'] ?? null,
                'coffee_name' => $one['name'] ?? collect($items)->map(fn ($i) => $i['quantity'] > 1 ? "{$i['name']} × {$i['quantity']}" : $i['name'])->implode('، '),
                'unit_price' => $one['unit_price'] ?? null,
                'quantity' => collect($items)->sum('quantity'),
                'items' => $items,
            ];
        }
        $paid = array_key_exists('paid', $data) && $data['paid'] !== null ? round((float) $data['paid'], 2) : $amount;
        if ($paid > $amount) {
            throw ValidationException::withMessages(['paid' => 'المبلغ المدفوع أكبر من المبلغ']);
        }

        $op->fill($fields + [
            'kind' => $data['kind'], 'member_id' => $data['member_id'], 'amount' => $amount, 'paid' => $paid,
            'fund_id' => $fundId, 'op_date' => $day,
        ]);
        if (! $op->exists) {
            $op->created_by = $by;
        }
        $this->recordMoney($op, $who, $by);
        $op->save();

        return $op;
    }

    /** «دفع»: the operations chosen, not paid yet, paid in full now (their money moves then) */
    public function pay(Request $request)
    {
        // Who adds also edits and marks paid (a role saved before «تعديل» existed has only «إضافة»)
        RolePermissions::require($request->user(), [['transportCoffee', 'edit'], ['transportCoffee', 'add']]);
        $request->validate(['ids' => 'required|array|min:1', 'ids.*' => 'integer|exists:transport_coffee_ops,id']);
        $by = $request->user()->id;

        DB::transaction(function () use ($request, $by) {
            foreach (TransportCoffeeOp::with('member')->whereIn('id', $request->ids)->get() as $op) {
                if ((float) $op->paid >= (float) $op->amount) {
                    continue;
                }
                $this->undo($op);
                $op->paid = $op->amount;
                $this->recordMoney($op, trim(($op->member->first_name ?? '') . ' ' . ($op->member->last_name ?? '')), $by);
                $op->save();
            }
        });

        return response()->json(['message' => 'تم الدفع']);
    }

    /**
     * What was paid moves: transport is a payment «مصاريف التنقل» to the member out of the fund, coffee comes into the
     * fund. Nothing moves while it is not paid.
     */
    private function recordMoney(TransportCoffeeOp $op, string $who, $by): void
    {
        $paid = (float) $op->paid;
        $day = $op->op_date instanceof \DateTimeInterface ? $op->op_date->format('Y-m-d') : (string) $op->op_date;
        $payment = null;
        $tx = null;
        if ($op->kind === TransportCoffeeOp::TRANSPORT && $paid > 0) {
            // A payment «مصاريف التنقل» to the member, as on «المصاريف والمدفوعات»
            $payment = PaymentExpense::create([
                'transaction_type' => 'دفع',
                'individuals_id' => $op->member_id,
                'amount' => $paid,
                'payment_method' => 'نقدا',
                'Payments_data' => $day,
                'amount_Nature' => 'مصاريف التنقل',
                'Occasion_Reason_numper' => 'مصاريف النقل',
                'fund_id' => $op->fund_id,
                'Number_of_months' => 1,
            ]);
            $tx = $op->fund_id ? $this->move($op->fund_id, -$paid, 'سحب', 'دفع/مصروف (مصاريف التنقل) - ' . $who, $day, $by) : null;
            $tx?->update(['payment_expenses_id' => $payment->id]);
        } elseif ($op->kind === TransportCoffeeOp::COFFEE && $paid > 0 && $op->fund_id) {
            $label = count($op->items ?? []) > 1 || $op->quantity <= 1 ? $op->coffee_name : "{$op->coffee_name} × {$op->quantity}";
            $tx = $this->move($op->fund_id, $paid, 'إيداع', "بيع قهوة ({$label}) - {$who}", $day, $by);
        }
        $op->payment_expense_id = $payment?->id;
        $op->fund_transaction_id = $tx?->id;
    }

    /** What an operation did is undone: its money back in / out of the fund, its expense gone */
    private function undo(TransportCoffeeOp $op): void
    {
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

    /** One kind (id) or several (ids) gone: the coffee already sold keeps its name and price */
    public function destroyType(Request $request)
    {
        RolePermissions::require($request->user(), [['transportCoffee', 'manageTypes']]);
        $request->validate([
            'id' => 'required_without:ids|exists:coffee_types,id',
            'ids' => 'required_without:id|array|min:1',
            'ids.*' => 'integer|exists:coffee_types,id',
        ]);
        CoffeeType::whereIn('id', $request->filled('ids') ? $request->ids : [$request->id])->delete();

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
