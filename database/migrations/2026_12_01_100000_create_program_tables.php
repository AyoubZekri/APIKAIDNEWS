<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * «الشبكة البرامجية»: the day's time slots (the grid's columns), each member's activities in them (one per cell,
 * possibly over several slots), and the Briefing / Debriefing proposals (an approved one becomes a task).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('program_slots', function (Blueprint $table) {
            $table->id();
            $table->string('label', 20);       // as shown on top: «9:30», «2-3»
            $table->string('start_time', 5);   // HH:MM
            $table->string('end_time', 5);     // HH:MM
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();
        });

        Schema::create('program_entries', function (Blueprint $table) {
            $table->id();
            $table->date('date');
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('slot_id')->constrained('program_slots')->cascadeOnDelete();
            $table->unsignedTinyInteger('span')->default(1); // how many slots it takes, from slot_id on
            $table->string('type', 12);                       // shoot | edit | publish | host | reply | prep
            $table->string('title', 150)->nullable();         // «الموجز», «أصل التسمية»…
            $table->foreignId('task_id')->nullable()->constrained('tasks')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['date', 'user_id']);
        });

        Schema::create('program_proposals', function (Blueprint $table) {
            $table->id();
            $table->date('date');
            $table->text('body');
            $table->string('status', 10)->default('proposed'); // proposed | approved | rejected
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('assignee_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('task_id')->nullable()->constrained('tasks')->nullOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index('date');
        });

        // The grid's slots as in the presentation (9 … 06), changeable from the page's settings
        $now = now();
        $slots = [['9', '09:00', '09:30'], ['9:30', '09:30', '10:30'], ['10:30', '10:30', '11:30'], ['11:30', '11:30', '12:30'],
            ['12:30', '12:30', '13:30'], ['13:30', '13:30', '14:00'], ['2-3', '14:00', '15:00'], ['3-4', '15:00', '16:00'],
            ['4-5', '16:00', '17:00'], ['06', '18:00', '19:00']];
        foreach ($slots as $i => [$label, $start, $end]) {
            DB::table('program_slots')->insert(['label' => $label, 'start_time' => $start, 'end_time' => $end, 'position' => $i, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('program_proposals');
        Schema::dropIfExists('program_entries');
        Schema::dropIfExists('program_slots');
    }
};
