<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A voice message's waveform (loudness of each part, 0..1), drawn in the message. Its own migration: the server had
 * already run 2026_12_13_100000 before it held this column, so it is added here when it is not there yet
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('task_messages', 'wave')) {
            return;
        }
        Schema::table('task_messages', function (Blueprint $table) {
            $table->json('wave')->nullable()->after('audio_path');
        });
    }

    public function down(): void
    {
        // The column belongs to 2026_12_13_100000 too (where it was added from the start): it goes with that one
    }
};
