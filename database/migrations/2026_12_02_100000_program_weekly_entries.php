<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * «الشبكة البرامجية» is a weekly program: an activity comes back every week on its day and time, from its first date
 * («date») until «until» (deleted for good from a day on), except the days it was deleted for that time only
 * (program_occurrences.skipped). Each day it happens has its own task (program_occurrences.task_id).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('program_entries', function (Blueprint $table) {
            $table->date('until')->nullable()->after('date');
        });

        Schema::create('program_occurrences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entry_id')->constrained('program_entries')->cascadeOnDelete();
            $table->date('date');
            $table->boolean('skipped')->default(false);
            $table->foreignId('task_id')->nullable()->constrained('tasks')->nullOnDelete();
            $table->timestamps();
            $table->unique(['entry_id', 'date']);
        });

        // The activities written before: their task becomes their first day's
        $now = now();
        DB::table('program_entries')->whereNotNull('task_id')->orderBy('id')->get()->each(function ($e) use ($now) {
            DB::table('program_occurrences')->insert([
                'entry_id' => $e->id, 'date' => $e->date, 'task_id' => $e->task_id, 'skipped' => false,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('program_occurrences');
        Schema::table('program_entries', function (Blueprint $table) {
            $table->dropColumn('until');
        });
    }
};
