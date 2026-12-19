<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «النقل والقهوة»: a member's transport paid (an expense «تنقل» in the payments) or coffee sold to a member (money into a
 * fund), and the kinds of coffee with their price.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('coffee_types', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->decimal('price', 12, 2);
            $table->timestamps();
        });

        Schema::create('transport_coffee_ops', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 20); // transport | coffee
            $table->foreignId('member_id')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('amount', 12, 2);
            $table->foreignId('coffee_type_id')->nullable()->constrained('coffee_types')->nullOnDelete();
            $table->string('coffee_name')->nullable(); // as it was sold (the kind may change or go)
            $table->decimal('unit_price', 12, 2)->nullable();
            $table->unsignedInteger('quantity')->nullable();
            $table->foreignId('fund_id')->nullable()->constrained('funds')->nullOnDelete();
            $table->foreignId('payment_expense_id')->nullable()->constrained('payment_expenses')->nullOnDelete();
            $table->foreignId('fund_transaction_id')->nullable()->constrained('fund_transactions')->nullOnDelete();
            $table->date('op_date');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transport_coffee_ops');
        Schema::dropIfExists('coffee_types');
    }
};
