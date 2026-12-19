<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Leaders;
use App\Services\RolePermissions;
use App\Models\PaymentExpense;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Carbon\Carbon;

use App\Models\Fund;
use App\Models\FundTransaction;

class PaymentController extends Controller
{
    public function index(Request $request)
    {
        RolePermissions::require($request->user(), [['dashboard', 'view'], ['payments', 'view'], ['funds', 'view'], ['debts', 'view'], ['reports', 'view']]);

        // A purchase on credit is an expense of what has been paid on it (its paid_amount); not paid yet, it is not one.
        // The payments page lists the purchases on credit from CreditPurchaseController.
        $payments = PaymentExpense::where(fn ($q) => $q->where('is_credit', false)->orWhere('paid_amount', '>', 0))
            ->orderBy('created_at', 'desc')
            ->get();
        
        $formatted = $payments->map(function($payment) {
            return [
                'id' => (string) $payment->id,
                'memberId' => (string) $payment->individuals_id,
                'amount' => (float) ($payment->is_credit ? $payment->paid_amount : $payment->amount),
                'paymentMethod' => $payment->payment_method,
                'paymentDate' => $payment->Payments_data,
                'checkNumber' => $payment->Occasion_Reason_numper, // we mapped conditionally
                'amountNature' => $payment->amount_Nature,
                'numberOfMonths' => $payment->Number_of_months,
                'dateFrom' => $payment->start_date,
                'dateTo' => $payment->end_date,
                'postal_check' => $payment->postal_check,
                'receipt_file' => $payment->receipt_file,
                'notes' => $payment->notes,
                'fund_id' => (string) $payment->fund_id,
                "transactionType" => $payment->transaction_type,
                // A purchase on credit: amount above is what has been paid, creditTotal its full price
                'isCredit' => (bool) $payment->is_credit,
                'creditTotal' => $payment->is_credit ? (float) $payment->amount : null,
                'creditor' => $payment->creditor,
                'isTransferable' => (bool) $payment->is_transferable,
                // Until when it may still be edited or deleted (ms; null: always, a leader)
                'editable_until' => Leaders::editableUntil(request()->user(), $payment->created_at),
                // other conditionals can be stored in notes or other fields if there is no dedicated column
            ];
        });
        
        return response()->json($formatted);
    }

    public function store(Request $request)
    {
        RolePermissions::require($request->user(), [['payments', 'add']]);

        $validator = Validator::make($request->all(), [
            'memberId' => 'nullable|exists:users,id',
            'amount' => 'required|numeric',
            'paymentMethod' => 'required|string',
            'paymentDate' => 'required|string',
            'amountNature' => 'required|string',
            'receipt_file' => 'nullable|file|mimes:jpeg,png,jpg,pdf|max:5120',
            'fund_id' => 'nullable|exists:funds,id',
            'numberOfMonths' => 'nullable|integer',
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => $validator->errors()], 400);
        }

        $receiptPath = null;
        if ($request->hasFile('receipt_file')) {
            $receiptPath = $this->keepReceipt($request->file('receipt_file'));
        }

        $payment = PaymentExpense::create([
            'individuals_id' => $request->memberId,
            'amount' => $request->amount,
            'payment_method' => $request->paymentMethod,
            'Payments_data' => $request->paymentDate,
            'amount_Nature' => $request->amountNature,
            'Occasion_Reason_numper' => $request->checkNumber ?? $request->installmentNumber ?? $request->occasion ?? null,
            'postal_check' => $request->postal_check ?? null,
            'start_date' => $request->dateFrom,
            'end_date' => ($request->dateFrom && $request->numberOfMonths > 1) ? \Carbon\Carbon::parse($request->dateFrom)->addMonths($request->numberOfMonths - 1)->format('Y-m-d') : $request->dateTo,
            'notes' => $request->notes,
            'receipt_file' => $receiptPath,
            'fund_id' => $request->fund_id,
            'Number_of_months' => $request->numberOfMonths ?? 1,
            'is_transferable' => $request->boolean('is_transferable'),
        ]);

        if ($payment->fund_id) {
            $fund = Fund::find($payment->fund_id);
            if ($fund) {
                $isDeposit = ($payment->amount_Nature === 'إرجاع سلفة');
                if ($isDeposit) {
                    $fund->current_balance += $payment->amount;
                } else {
                    $fund->current_balance -= $payment->amount;
                }
                $fund->save();

                $individual = \App\Models\User::find($payment->individuals_id);
                $memberName = $individual ? ($individual->first_name . ' ' . $individual->last_name) : 'مصروف عام';
                
                FundTransaction::create([
                    'fund_id' => $fund->id,
                    'type' => $isDeposit ? 'إيداع' : 'سحب',
                    'amount' => $payment->amount,
                    'transaction_date' => $payment->Payments_data ?? now(),
                    'description' => ($isDeposit ? 'إرجاع سلفة - ' : 'دفع/مصروف (' . $payment->amount_Nature . ') - ') . $memberName,
                    'created_by' => auth()->id() ?? null,
                ]);
            }
        }

        return response()->json([
            'id' => (string) $payment->id,
            'memberId' => (string) $payment->individuals_id,
            'amount' => (float) $payment->amount,
            'paymentMethod' => $payment->payment_method,
            'paymentDate' => $payment->Payments_data,
            'amountNature' => $payment->amount_Nature,
                'numberOfMonths' => $payment->Number_of_months,
            'postal_check' => $payment->postal_check,
            'receipt_file' => $payment->receipt_file,
            'notes' => $payment->notes,
            'fund_id' => (string) $payment->fund_id,
            'isTransferable' => (bool) $payment->is_transferable,
        ], 201);
    }

    public function update(Request $request)
    {
        RolePermissions::require($request->user(), [['payments', 'edit']]);

        $validator = Validator::make($request->all(), [
            'id' => 'required|exists:payment_expenses,id',
            'memberId' => 'nullable|exists:users,id',
            'amount' => 'sometimes|numeric',
            'paymentMethod' => 'sometimes|string',
            'paymentDate' => 'sometimes|string',
            'amountNature' => 'sometimes|string',
            'receipt_file' => 'nullable|file|mimes:jpeg,png,jpg,pdf|max:5120',
            'fund_id' => 'nullable|exists:funds,id',
            'numberOfMonths' => 'nullable|integer',
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => $validator->errors()], 400);
        }

        $payment = PaymentExpense::find($request->id);
        // Anyone but a leader: only in the ten minutes after it was added
        Leaders::guardEdit($request->user(), $payment->created_at);
        $old_amount = (float) $payment->amount;
        $old_fund_id = ($payment->transaction_type === '������ ���������') ? null : $payment->fund_id;
        $old_isDeposit = ($payment->amount_Nature === 'إرجاع سلفة');
        
        if ($request->has('memberId')) {
            $payment->individuals_id = $request->memberId;
        }
        if ($request->has('amount')) {
            $payment->amount = $request->amount;
        }
        if ($request->has('paymentMethod')) {
            $payment->payment_method = $request->paymentMethod;
        }
        if ($request->has('paymentDate')) {
            $payment->Payments_data = $request->paymentDate;
        }
        if ($request->has('amountNature')) {
            $payment->amount_Nature = $request->amountNature;
        }
        if ($request->has('transactionType')) {
            $payment->transaction_type = $request->transactionType;
        }
        if ($request->has('dateFrom')) {
            $payment->start_date = $request->dateFrom;
        }
        if ($request->has('dateTo')) {
            $payment->end_date = $request->dateTo;
        }
        
        if ($payment->start_date && $payment->Number_of_months > 1) {
            $payment->end_date = \Carbon\Carbon::parse($payment->start_date)->addMonths($payment->Number_of_months - 1)->format('Y-m-d');
        }

        // If they send checkNumber, it could be occasion or installment based on legacy
        if ($request->has('checkNumber') || $request->has('installmentNumber') || $request->has('occasion')) {
            $payment->Occasion_Reason_numper = $request->checkNumber ?? $request->installmentNumber ?? $request->occasion ?? $payment->Occasion_Reason_numper;
        }
        if ($request->has('postal_check')) {
            $payment->postal_check = $request->postal_check;
        }
        if ($request->hasFile('receipt_file')) {
            $path = $this->keepReceipt($request->file('receipt_file'));
            $payment->receipt_file = $path;
        }
        if ($request->has('notes')) {
            $payment->notes = $request->notes;
        }
        if ($request->has('is_transferable')) {
            $payment->is_transferable = $request->boolean('is_transferable');
        }
        if ($request->has('fund_id')) {
            $payment->fund_id = $request->fund_id;
        }
        if ($request->has('numberOfMonths')) {
            $payment->Number_of_months = $request->numberOfMonths;
        }
        
        $payment->save();

        $new_amount = (float) $payment->amount;
        $new_fund_id = ($payment->transaction_type === '������ ���������') ? null : $payment->fund_id;
        $new_isDeposit = ($payment->amount_Nature === 'إرجاع سلفة');

        if ($old_fund_id == $new_fund_id && $old_isDeposit == $new_isDeposit && $new_fund_id != null) {
            if ($old_amount != $new_amount) {
                $fund = Fund::find($new_fund_id);
                if ($fund) {
                    $diff = $new_amount - $old_amount; 
                    if ($diff > 0) {
                        if ($new_isDeposit) {
                            $fund->current_balance += $diff;
                            $type = 'إيداع';
                        } else {
                            $fund->current_balance -= $diff;
                            $type = 'سحب';
                        }
                        $fund->save();
                        FundTransaction::create([
                            'fund_id' => $fund->id,
                            'type' => $type,
                            'amount' => $diff,
                            'transaction_date' => $payment->Payments_data ?? now(),
                            'description' => 'تعديل دفعة - الفارق المستحق',
                            'created_by' => auth()->id() ?? null,
                        ]);
                    } else if ($diff < 0) {
                        $diff = abs($diff); 
                        if ($new_isDeposit) {
                            $fund->current_balance -= $diff;
                            $type = 'سحب';
                        } else {
                            $fund->current_balance += $diff;
                            $type = 'إرجاع';
                        }
                        $fund->save();
                        FundTransaction::create([
                            'fund_id' => $fund->id,
                            'type' => $type,
                            'amount' => $diff,
                            'transaction_date' => $payment->Payments_data ?? now(),
                            'description' => 'تعديل دفعة - إرجاع الفارق',
                            'created_by' => auth()->id() ?? null,
                        ]);
                    }
                }
            }
        } else {
            // Complex case where fund or nature changed. 
            if ($old_fund_id) {
                $old_fund = Fund::find($old_fund_id);
                if ($old_fund) {
                    if ($old_isDeposit) {
                        $old_fund->current_balance -= $old_amount;
                    } else {
                        $old_fund->current_balance += $old_amount;
                    }
                    $old_fund->save();
                    FundTransaction::create([
                        'fund_id' => $old_fund->id,
                        'type' => 'إرجاع',
                        'amount' => $old_amount,
                        'transaction_date' => now(),
                        'description' => 'إلغاء لارتباط الصندوق القديم',
                        'created_by' => auth()->id() ?? null,
                    ]);
                }
            }
            if ($new_fund_id) {
                $new_fund = Fund::find($new_fund_id);
                if ($new_fund) {
                    if ($new_isDeposit) {
                        $new_fund->current_balance += $new_amount;
                    } else {
                        $new_fund->current_balance -= $new_amount;
                    }
                    $new_fund->save();
                    $individual = \App\Models\User::find($payment->individuals_id);
                    $memberName = $individual ? ($individual->first_name . ' ' . $individual->last_name) : 'مصروف عام';
                    FundTransaction::create([
                        'fund_id' => $new_fund->id,
                        'type' => $new_isDeposit ? 'إيداع' : 'سحب',
                        'amount' => $new_amount,
                        'transaction_date' => $payment->Payments_data ?? now(),
                        'description' => ($new_isDeposit ? 'إرجاع سلفة - ' : 'دفع/مصروف (' . $payment->amount_Nature . ') - ') . $memberName,
                        'created_by' => auth()->id() ?? null,
                    ]);
                }
            }
        }

        return response()->json([
            'id' => (string) $payment->id,
            'memberId' => (string) $payment->individuals_id,
            'amount' => (float) $payment->amount,
            'paymentMethod' => $payment->payment_method,
            'paymentDate' => $payment->Payments_data,
            'amountNature' => $payment->amount_Nature,
                'numberOfMonths' => $payment->Number_of_months,
            'postal_check' => $payment->postal_check,
            'receipt_file' => $payment->receipt_file,
            'notes' => $payment->notes,
            'fund_id' => (string) $payment->fund_id,
            'isTransferable' => (bool) $payment->is_transferable,
        ]);
    }

    public function destroy(Request $request)
    {
        RolePermissions::require($request->user(), [['payments', 'delete']]);

        $validator = Validator::make($request->all(), [
            'id' => 'required|exists:payment_expenses,id'
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => $validator->errors()], 400);
        }

        Leaders::guardEdit($request->user(), PaymentExpense::find($request->id)?->created_at);
        PaymentExpense::destroy($request->id);
        return response()->json(['success' => true]);
    }

    /**
     * Whether a payment or an expense can be transferred to another fund, changed on its own
     * (nothing else of the operation, nor any fund, is touched)
     */
    public function setTransferable(Request $request)
    {
        RolePermissions::require($request->user(), [['payments', 'edit']]);

        $data = $request->validate([
            'id' => 'required|exists:payment_expenses,id',
            'is_transferable' => 'required|boolean',
        ]);

        $payment = PaymentExpense::findOrFail($data['id']);
        $payment->is_transferable = (bool) $data['is_transferable'];
        $payment->save();

        return response()->json(['id' => $payment->id, 'isTransferable' => (bool) $payment->is_transferable]);
    }

    /**
     * A transferable payment to a member is paid from another fund: its amount goes back into the fund it was
     * paid from and leaves the chosen one; both funds' records show it.
     */
    public function transfer(Request $request)
    {
        RolePermissions::require($request->user(), [['payments', 'edit']]);

        $data = $request->validate([
            'id' => 'required|exists:payment_expenses,id',
            'fund_id' => 'required|exists:funds,id',
        ], [
            'fund_id.required' => 'اختر الصندوق المحول إليه',
        ]);

        $payment = PaymentExpense::findOrFail($data['id']);
        if (!$payment->is_transferable) {
            return response()->json(['message' => 'هذا المبلغ غير قابل للتحويل'], 422);
        }
        if (!$payment->fund_id || $payment->is_credit) {
            return response()->json(['message' => 'هذه العملية غير مرتبطة بصندوق'], 422);
        }
        if ((int) $payment->fund_id === (int) $data['fund_id']) {
            return response()->json(['message' => 'اختر صندوقاً غير صندوقها الحالي'], 422);
        }

        DB::transaction(function () use ($payment, $data) {
            $from = Fund::lockForUpdate()->find($payment->fund_id);
            $to = Fund::lockForUpdate()->find($data['fund_id']);
            $amount = (float) $payment->amount;
            // An advance paid back (إرجاع سلفة) put money in; any other payment took it out
            $sign = $payment->amount_Nature === 'إرجاع سلفة' ? -1 : 1;
            $individual = \App\Models\User::find($payment->individuals_id);
            $who = $individual ? trim($individual->first_name . ' ' . $individual->last_name) : 'مصروف عام';
            $date = $payment->Payments_data ?: now();

            if ($from) {
                $from->current_balance += $sign * $amount;
                $from->save();
                FundTransaction::create([
                    'fund_id' => $from->id,
                    'type' => $sign > 0 ? 'إرجاع' : 'سحب',
                    'amount' => $amount,
                    'transaction_date' => $date,
                    'description' => 'تحويل دفعة (' . $payment->amount_Nature . ') - ' . $who . ' إلى ' . ($to?->name ?? 'صندوق آخر'),
                    'created_by' => auth()->id(),
                ]);
            }

            $to->current_balance -= $sign * $amount;
            $to->save();
            FundTransaction::create([
                'fund_id' => $to->id,
                'type' => $sign > 0 ? 'سحب' : 'إيداع',
                'amount' => $amount,
                'transaction_date' => $date,
                'description' => 'دفع/مصروف (' . $payment->amount_Nature . ') - ' . $who . ' (محوّل من ' . ($from?->name ?? 'صندوق آخر') . ')',
                'created_by' => auth()->id(),
            ]);

            $payment->fund_id = $to->id;
            $payment->save();
        });

        return response()->json(['status' => 'success', 'id' => (string) $payment->id, 'fund_id' => (string) $payment->fresh()->fund_id]);
    }

    /**
     * Every transferable payment to a member paid from one fund is paid from another one:
     * their amounts go back into the first fund and leave the second (one record in each fund).
     */
    public function transferAll(Request $request)
    {
        RolePermissions::require($request->user(), [['payments', 'edit']]);

        $data = $request->validate([
            'from_fund_id' => 'required|exists:funds,id',
            'to_fund_id' => 'required|exists:funds,id|different:from_fund_id',
        ], [
            'from_fund_id.required' => 'اختر الصندوق المحول منه',
            'to_fund_id.required' => 'اختر الصندوق المحول إليه',
            'to_fund_id.different' => 'اختر صندوقين مختلفين',
        ]);

        $payments = PaymentExpense::where('fund_id', $data['from_fund_id'])
            ->where('is_transferable', true)
            ->where(fn ($q) => $q->whereNull('is_credit')->orWhere('is_credit', false))
            ->get();
        if ($payments->isEmpty()) {
            return response()->json(['message' => 'لا توجد دفعات قابلة للتحويل في هذا الصندوق'], 422);
        }

        DB::transaction(function () use ($payments, $data) {
            $from = Fund::lockForUpdate()->find($data['from_fund_id']);
            $to = Fund::lockForUpdate()->find($data['to_fund_id']);
            // An advance paid back (إرجاع سلفة) put money in; any other payment took it out
            $net = $payments->sum(fn ($p) => ($p->amount_Nature === 'إرجاع سلفة' ? -1 : 1) * (float) $p->amount);
            $count = $payments->count();

            $from->current_balance += $net;
            $from->save();
            $to->current_balance -= $net;
            $to->save();

            if (abs($net) > 0.005) {
                $amount = abs($net);
                FundTransaction::create([
                    'fund_id' => $from->id,
                    'type' => $net > 0 ? 'إرجاع' : 'سحب',
                    'amount' => $amount,
                    'transaction_date' => now(),
                    'description' => "تحويل جماعي لـ {$count} دفعات إلى {$to->name}",
                    'created_by' => auth()->id(),
                ]);
                FundTransaction::create([
                    'fund_id' => $to->id,
                    'type' => $net > 0 ? 'سحب' : 'إيداع',
                    'amount' => $amount,
                    'transaction_date' => now(),
                    'description' => "تحويل جماعي لـ {$count} دفعات (محوّلة من {$from->name})",
                    'created_by' => auth()->id(),
                ]);
            }

            PaymentExpense::whereIn('id', $payments->pluck('id'))->update(['fund_id' => $to->id]);
        });

        return response()->json(['status' => 'success', 'count' => $payments->count()]);
    }

    public function returnPayment(Request $request)
    {
        RolePermissions::require($request->user(), [['payments', 'add']]);

        $validator = Validator::make($request->all(), [
            'id' => 'required|exists:payment_expenses,id'
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => $validator->errors()], 400);
        }

        $payment = PaymentExpense::find($request->id);

        if ($payment->fund_id) {
            $fund = Fund::find($payment->fund_id);
            if ($fund) {
                // If the original payment was a return advance (deposit), we subtract. Otherwise, we add.
                $isDeposit = ($payment->amount_Nature === 'إرجاع سلفة');
                
                if ($isDeposit) {
                    $fund->current_balance -= $payment->amount;
                } else {
                    $fund->current_balance += $payment->amount;
                }
                $fund->save();

                FundTransaction::create([
                    'fund_id' => $fund->id,
                    'type' => 'إرجاع',
                    'amount' => $payment->amount,
                    'transaction_date' => now(),
                    'description' => 'إسترجاع مبلغ الدفعة/المصروف الملغاة',
                    'created_by' => auth()->id() ?? null,
                ]);
            }
        }

        // Delete the payment record
        $payment->delete();

        return response()->json(['success' => true]);
    }

    /**
     * The members money is paid to (OEO's «الأفراد»), for every finance page: KaidNews's members, with what the forms,
     * the receipt and the reports show (the post as OEO's member type). Hidden leaders stay hidden, as everywhere.
     */
    public function members(Request $request)
    {
        $me = $request->user();
        RolePermissions::require($me, [['dashboard', 'view'], ['payments', 'view'], ['funds', 'view'], ['debts', 'view'], ['reports', 'view']]);

        return response()->json(
            \App\Models\User::whereNotIn('id', \App\Services\Leaders::hiddenFor($me))
                ->orderBy('first_name')
                ->get(['id', 'first_name', 'last_name', 'photo', 'position', 'phone', 'national_id', 'birth_date', 'place_of_birth', 'status'])
                ->map(fn ($u) => [
                    'id' => (string) $u->id,
                    'type' => $u->position ?: 'عضو',
                    'first_name' => $u->first_name,
                    'last_name' => $u->last_name,
                    'photo' => $u->photo,
                    'phone' => $u->phone,
                    'national_id' => $u->national_id,
                    'birth_date' => $u->birth_date,
                    'place_of_birth' => $u->place_of_birth,
                    'status' => $u->status ?: 'active',
                ])
        );
    }

    /** A receipt in public/uploads/receipts (as KaidNews's other files): its full link */
    private function keepReceipt(\Illuminate\Http\UploadedFile $file): string
    {
        $name = uniqid('r_', true) . '.' . strtolower($file->getClientOriginalExtension() ?: 'bin');
        $file->move(public_path('uploads/receipts'), $name);

        return asset('uploads/receipts/' . $name);
    }
}
