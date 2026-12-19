<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\RolePermissions;
use App\Models\FundTransaction;
use App\Models\Fund;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Carbon\Carbon;

class FundTransactionController extends Controller
{
    public function index(Request $request)
    {
        RolePermissions::require($request->user(), [['dashboard', 'view'], ['payments', 'view'], ['funds', 'view'], ['debts', 'view'], ['reports', 'view']]);

        $transactions = FundTransaction::orderBy('transaction_date', 'desc')->get();
        
        $formatted = $transactions->map(function($transaction) {
            return [
                'id' => (string) $transaction->id,
                'fundId' => (string) $transaction->fund_id,
                'type' => $transaction->type, // إيداع, سحب, تحويل
                'amount' => (float) $transaction->amount,
                'date' => $transaction->transaction_date ? Carbon::parse($transaction->transaction_date)->format('Y-m-d') : null,
                'description' => $transaction->description,
                'toFundId' => $transaction->to_fund_id ? (string) $transaction->to_fund_id : null,
            ];
        });
        
        return response()->json($formatted);
    }

    public function store(Request $request)
    {
        RolePermissions::require($request->user(), [['funds', 'addTransaction']]);

        $validator = Validator::make($request->all(), [
            'fundId' => 'required|exists:funds,id',
            'type' => 'required|string', // 'إيداع', 'سحب', 'تحويل'
            'amount' => 'required|numeric',
            'date' => 'required|date',
            'description' => 'nullable|string',
            'toFundId' => 'nullable|exists:funds,id'
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => $validator->errors()], 400);
        }

        $fund = Fund::find($request->fundId);



        $transaction = FundTransaction::create([
            'fund_id' => $request->fundId,
            'type' => $request->type,
            'amount' => $request->amount,
            'transaction_date' => $request->date,
            'description' => $request->description ?? '',
            'to_fund_id' => $request->toFundId,
            'created_by' => auth()->id() ?? null,
        ]);

        // Update Fund Balances
        if ($request->type === 'إيداع') {
            $fund->current_balance += $request->amount;
        } elseif ($request->type === 'سحب' || $request->type === 'تحويل') {
            $fund->current_balance -= $request->amount;
        }
        $fund->save();

        if ($request->type === 'تحويل' && $request->toFundId) {
            $toFund = Fund::find($request->toFundId);
            $toFund->current_balance += $request->amount;
            $toFund->save();
        }

        return response()->json([
            'id' => (string) $transaction->id,
            'fundId' => (string) $transaction->fund_id,
            'type' => $transaction->type,
            'amount' => (float) $transaction->amount,
            'date' => Carbon::parse($transaction->transaction_date)->format('Y-m-d'),
            'description' => $transaction->description,
            'toFundId' => $transaction->to_fund_id ? (string) $transaction->to_fund_id : null,
        ], 201);
    }

    public function destroy(Request $request)
    {
        RolePermissions::require($request->user(), [['funds', 'addTransaction']]);

        $validator = Validator::make($request->all(), [
            'id' => 'required|exists:fund_transactions,id'
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => $validator->errors()], 400);
        }

        // The operation leaves the record only: the funds keep their balances
        FundTransaction::find($request->id)?->delete();

        return response()->json(['success' => true]);
    }
}
