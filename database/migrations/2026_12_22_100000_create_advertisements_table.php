<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «الإشهارات»: an audiovisual one (its client, legal representative, address, phone, email, contract's end and price),
 * or a newspaper one (its picture, client, phone, price and what was paid)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('advertisements', function (Blueprint $table) {
            $table->id();
            $table->string('type', 20); // audiovisual | newspaper
            $table->string('name', 200); // the client / institution
            $table->string('legal_rep', 200)->nullable();
            $table->string('address', 255)->nullable();
            $table->string('phone', 40)->nullable();
            $table->string('email', 150)->nullable();
            $table->date('contract_end')->nullable();
            $table->decimal('price', 14, 2)->default(0);
            $table->decimal('paid', 14, 2)->nullable();
            $table->string('image')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('advertisements');
    }
};
