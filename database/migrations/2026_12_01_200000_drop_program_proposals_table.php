<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** «الشبكة البرامجية» without the Briefing / Debriefing proposals (removed from the page) */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('program_proposals');
    }

    public function down(): void
    {
        Schema::create('program_proposals', function (Blueprint $table) {
            $table->id();
            $table->date('date');
            $table->text('body');
            $table->string('status', 10)->default('proposed');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('assignee_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('task_id')->nullable()->constrained('tasks')->nullOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index('date');
        });
    }
};
