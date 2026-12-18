<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * «تقويم التغطيات» as «الشبكة البرامجية»: a coverage sits in a cell — its member and its time slot (the program's
 * slots) on its day — and is an appointment's task of that member (external, alerted two hours before). Its own
 * time and reminders, and its several members, go. The coverages already saved keep their day, their first member,
 * and the slot of their time.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('coverages', function (Blueprint $table) {
            $table->date('date')->nullable()->after('title');
            $table->foreignId('user_id')->nullable()->after('date')->constrained('users')->cascadeOnDelete();
            $table->foreignId('slot_id')->nullable()->after('user_id')->constrained('program_slots')->nullOnDelete();
            $table->foreignId('task_id')->nullable()->after('note')->constrained('tasks')->nullOnDelete();
        });

        // The ones saved before: their day, their first member, the slot their time falls in (else the one before it)
        $slots = DB::table('program_slots')->whereNull('template_id')->orderBy('position')->orderBy('id')->get(['id', 'start_time', 'end_time']);
        foreach (DB::table('coverages')->get(['id', 'starts_at']) as $c) {
            $time = substr((string) $c->starts_at, 11, 5);
            $slot = $slots->first(fn ($s) => $s->start_time <= $time && $time < $s->end_time)
                ?? $slots->filter(fn ($s) => $s->start_time <= $time)->last()
                ?? $slots->first();
            DB::table('coverages')->where('id', $c->id)->update([
                'date' => substr((string) $c->starts_at, 0, 10),
                'user_id' => DB::table('coverage_user')->where('coverage_id', $c->id)->orderBy('user_id')->value('user_id'),
                'slot_id' => $slot?->id,
            ]);
        }

        Schema::dropIfExists('coverage_user');
        if (Schema::hasIndex('coverages', ['starts_at'])) {
            Schema::table('coverages', function (Blueprint $table) {
                $table->dropIndex(['starts_at']);
            });
        }
        Schema::table('coverages', function (Blueprint $table) {
            $table->dropColumn(['starts_at', 'reminders']);
            $table->index(['date', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::table('coverages', function (Blueprint $table) {
            $table->dateTime('starts_at')->nullable();
            $table->json('reminders')->nullable();
        });
        Schema::create('coverage_user', function (Blueprint $table) {
            $table->foreignId('coverage_id')->constrained('coverages')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->primary(['coverage_id', 'user_id']);
        });
        Schema::table('coverages', function (Blueprint $table) {
            $table->dropIndex(['date', 'user_id']);
            $table->dropConstrainedForeignId('task_id');
            $table->dropConstrainedForeignId('slot_id');
            $table->dropConstrainedForeignId('user_id');
            $table->dropColumn('date');
        });
    }
};
