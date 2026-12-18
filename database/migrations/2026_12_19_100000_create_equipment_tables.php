<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «العتاد» (OEO's): the equipment (its picture, how many in all and in store), the operations (handing some to a
 * member on a date) and each operation's movements (one item, its quantity, its state when handed and when returned).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('equipments', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->unsignedInteger('total_quantity')->default(0);
            $table->unsignedInteger('available_quantity')->default(0);
            $table->string('image')->nullable();
            $table->foreignId('added_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('equipment_operations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('member_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('operation_date');
            $table->foreignId('added_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('equipment_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('operation_id')->constrained('equipment_operations')->cascadeOnDelete();
            $table->foreignId('equipment_id')->constrained('equipments')->cascadeOnDelete();
            $table->unsignedInteger('quantity');
            $table->string('movement_status', 20)->default('تسليم');
            $table->date('delivery_date')->nullable();
            $table->string('delivery_condition')->nullable();
            $table->date('return_date')->nullable();
            $table->string('return_condition')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('equipment_movements');
        Schema::dropIfExists('equipment_operations');
        Schema::dropIfExists('equipments');
    }
};
