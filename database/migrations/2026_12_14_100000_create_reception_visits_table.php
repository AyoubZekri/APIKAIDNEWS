<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «الاستقبال»: a visitor at the desk, the member asked for, and their answer (enter / wait / refuse, or a word)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reception_visits', function (Blueprint $table) {
            $table->id();
            $table->string('visitor_name', 120);
            $table->string('origin', 120)->nullable();      // where they come from (optional)
            $table->string('reason', 200)->nullable();
            $table->foreignId('member_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 10)->default('pending'); // pending | enter | wait | refuse
            $table->string('reply', 200)->nullable();         // the member's own word
            $table->timestamp('answered_at')->nullable();
            $table->timestamp('reminded_at')->nullable();
            $table->timestamps();
            $table->index(['member_id', 'status']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reception_visits');
    }
};
