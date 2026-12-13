<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A task's conversation: voice messages (their recording), and messages edited by who wrote them (when) */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('task_messages', function (Blueprint $table) {
            $table->string('audio_path')->nullable()->after('body');
            $table->timestamp('edited_at')->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('task_messages', function (Blueprint $table) {
            $table->dropColumn(['audio_path', 'edited_at']);
        });
    }
};
