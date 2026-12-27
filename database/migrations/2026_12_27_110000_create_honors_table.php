<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The loyalty and encouragement register (سجلّ الوفاء والتحفيز): who was honoured, for what, how and when */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('honors', function (Blueprint $table) {
            $table->id();
            // loyalty (وفاء) | motivation (تحفيز)
            $table->string('kind', 20)->index();
            // A member, or (null) someone from outside; the name is kept if the member is deleted
            $table->boolean('is_member');
            $table->foreignId('member_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name');
            // What they gave, and the appreciation they received
            $table->text('contribution');
            $table->string('appreciation');
            $table->date('honored_on')->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('honors');
    }
};
