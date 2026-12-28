<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The user's phone has the reception's own sound (its app told so with its token): the server sends to its channel */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('users', 'reception_sound')) {
            Schema::table('users', function (Blueprint $table) {
                $table->boolean('reception_sound')->default(false);
            });
        }
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('reception_sound');
        });
    }
};
