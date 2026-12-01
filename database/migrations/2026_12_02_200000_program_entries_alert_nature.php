<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** An activity's task: its alert (minutes from the activity's start, negative = before) and its nature */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('program_entries', function (Blueprint $table) {
            $table->integer('alert_offset')->default(-60)->after('title');
            $table->string('nature', 10)->default('internal')->after('alert_offset'); // internal | external | call
        });
    }

    public function down(): void
    {
        Schema::table('program_entries', function (Blueprint $table) {
            $table->dropColumn(['alert_offset', 'nature']);
        });
    }
};
