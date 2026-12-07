<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The program's templates (Ramadan, summer, winter…): a model week with its own time slots and activities, and the
 * seasons — a template applied from one day to another, its activities copied into the grid for that time (the usual
 * program hidden then, back after it).
 *
 * program_slots.template_id: a template's slots (none: the usual grid's).
 * program_entries.template_id: a template's activities (their days in the week of 2000-01-01, a Saturday; no tasks).
 * program_entries.season_id: the activities of a season (copied from its template; gone with it).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('program_templates', function (Blueprint $table) {
            $table->id();
            $table->string('name', 60);
            $table->string('color', 12)->default('green');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('program_seasons', function (Blueprint $table) {
            $table->id();
            $table->foreignId('template_id')->constrained('program_templates')->cascadeOnDelete();
            $table->date('from_date');
            $table->date('to_date');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['from_date', 'to_date']);
        });

        Schema::table('program_slots', function (Blueprint $table) {
            $table->foreignId('template_id')->nullable()->after('id')->constrained('program_templates')->cascadeOnDelete();
        });

        Schema::table('program_entries', function (Blueprint $table) {
            $table->foreignId('template_id')->nullable()->after('id')->constrained('program_templates')->cascadeOnDelete();
            $table->foreignId('season_id')->nullable()->after('template_id')->constrained('program_seasons')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('program_entries', function (Blueprint $table) {
            $table->dropConstrainedForeignId('season_id');
            $table->dropConstrainedForeignId('template_id');
        });
        Schema::table('program_slots', function (Blueprint $table) {
            $table->dropConstrainedForeignId('template_id');
        });
        Schema::dropIfExists('program_seasons');
        Schema::dropIfExists('program_templates');
    }
};
