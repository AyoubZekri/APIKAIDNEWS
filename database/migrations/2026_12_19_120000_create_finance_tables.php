<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «المالية» (OEO's): the payments and expenses (with the purchases on credit and their payments), the funds and their
 * movements, the debts and their repayments. OEO's columns as they are (individuals_id is the member: a user here).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('funds', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('type'); // its icon: wallet, bank…
            $table->decimal('current_balance', 15, 2)->default(0);
            $table->boolean('status')->default(true);
            $table->timestamps();
        });

        Schema::create('payment_expenses', function (Blueprint $table) {
            $table->id();
            $table->string('transaction_type')->nullable()->default(''); // دفع | مصروف | مصاريف استثنائية
            $table->boolean('is_transferable')->default(false);
            $table->foreignId('individuals_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('first_name')->nullable();
            $table->string('last_name')->nullable();
            $table->string('Payments_data')->nullable();
            $table->string('payment_method')->nullable();
            $table->string('amount_Nature')->nullable();
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->string('Occasion_Reason_numper')->nullable();
            $table->string('postal_check')->nullable();
            $table->decimal('amount', 15, 2)->nullable();
            $table->decimal('paid_amount', 15, 2)->default(0);
            $table->integer('Number_of_months')->nullable();
            $table->string('notes')->nullable();
            $table->string('receipt_file')->nullable();
            $table->foreignId('fund_id')->nullable()->constrained('funds')->nullOnDelete();
            $table->boolean('is_credit')->default(false)->index();
            $table->foreignId('credit_id')->nullable()->constrained('payment_expenses')->nullOnDelete();
            $table->string('creditor')->nullable();
            $table->string('creditor_phone')->nullable();
            $table->date('due_date')->nullable();
            $table->timestamps();
        });

        Schema::create('fund_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('fund_id')->constrained('funds')->cascadeOnDelete();
            $table->foreignId('payment_expenses_id')->nullable()->constrained('payment_expenses')->nullOnDelete();
            $table->string('type');
            $table->decimal('amount', 15, 2);
            $table->string('reference_number')->nullable();
            $table->text('description')->nullable();
            $table->timestamp('transaction_date')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('to_fund_id')->nullable()->constrained('funds')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('debts', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 20); // loan | purchase
            $table->string('creditor');
            $table->string('creditor_phone')->nullable();
            $table->string('title')->nullable();
            $table->decimal('amount', 15, 2);
            $table->decimal('paid_amount', 15, 2)->default(0);
            $table->date('debt_date');
            $table->date('due_date')->nullable();
            $table->foreignId('fund_id')->nullable()->constrained('funds')->nullOnDelete();
            $table->foreignId('fund_transaction_id')->nullable()->constrained('fund_transactions')->nullOnDelete();
            $table->string('expense_nature')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('debt_repayments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('debt_id')->constrained('debts')->cascadeOnDelete();
            $table->decimal('amount', 15, 2);
            $table->date('paid_on');
            $table->foreignId('fund_id')->nullable()->constrained('funds')->nullOnDelete();
            $table->string('payment_method')->nullable();
            $table->foreignId('payment_expense_id')->nullable()->constrained('payment_expenses')->cascadeOnDelete();
            $table->foreignId('fund_transaction_id')->nullable()->constrained('fund_transactions')->cascadeOnDelete();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('credit_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_expense_id')->constrained('payment_expenses')->cascadeOnDelete();
            $table->decimal('amount', 15, 2);
            $table->date('paid_on');
            $table->foreignId('fund_id')->nullable()->constrained('funds')->nullOnDelete();
            $table->string('payment_method')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('fund_transaction_id')->nullable()->constrained('fund_transactions')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('credit_payments');
        Schema::dropIfExists('debt_repayments');
        Schema::dropIfExists('debts');
        Schema::dropIfExists('fund_transactions');
        Schema::dropIfExists('payment_expenses');
        Schema::dropIfExists('funds');
    }
};
