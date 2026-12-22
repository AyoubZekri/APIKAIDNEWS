<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** «الغيابات»: a member's absence request (its reason as written, its days, a proof) and its answer, or an absence recorded for them */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('absence_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('reason', 500);
            $table->date('start_date');
            $table->date('end_date');
            $table->string('attachment')->nullable();
            $table->string('status', 20)->default('pending'); // pending | approved | rejected; recorded: unjustified | approved
            // Recorded by a manager (not asked for): who recorded it
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('reject_reason', 500)->nullable();
            $table->timestamps();
            $table->index(['status', 'start_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('absence_requests');
    }
};
