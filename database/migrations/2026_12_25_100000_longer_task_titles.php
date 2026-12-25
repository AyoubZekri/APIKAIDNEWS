<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A task's text up to 1000 characters (200 before); the appointments are in the same table */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->string('title', 1000)->change();
        });
    }

    public function down(): void
    {
        // Kept as it is: a longer text would be cut
    }
};
