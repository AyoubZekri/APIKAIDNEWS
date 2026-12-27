<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The members' order in «الشبكة البرامجية» (none: after the others, by their number) */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'program_order')) {
            Schema::table('users', fn (Blueprint $table) => $table->unsignedInteger('program_order')->nullable());
        }
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('program_order'));
    }
};
