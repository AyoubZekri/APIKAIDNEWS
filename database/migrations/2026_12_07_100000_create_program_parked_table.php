<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The program's cancelled activities, kept in the tray at the bottom of the page: cancelled for the week («week») or
 * for good («all»); dragged back into the grid (or thrown away), they leave it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('program_parked', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('slot_id')->nullable()->constrained('program_slots')->nullOnDelete();
            $table->unsignedTinyInteger('span')->default(1);
            $table->string('type', 12)->default('other');
            $table->string('title', 150)->nullable();
            $table->integer('alert_offset')->default(-60);
            $table->string('nature', 10)->default('internal');
            $table->string('scope', 5);                 // week | all
            $table->date('from_date');                  // the day it was cancelled from
            $table->date('until_date')->nullable();     // «week»: the last day of that week
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('program_parked');
    }
};
