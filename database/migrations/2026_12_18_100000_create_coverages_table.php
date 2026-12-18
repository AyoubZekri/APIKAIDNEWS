<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «تقويم التغطيات»: each coverage on its day — its poster, the activity's name and time, who covers it, when they
 * are reminded (minutes before), and its evaluation (covered or not, and a note), each on its own.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('coverages', function (Blueprint $table) {
            $table->id();
            $table->string('title', 200);                   // the activity's name
            $table->dateTime('starts_at');                  // its day and time (the club's time)
            $table->string('poster_path', 500)->nullable(); // the coverage's poster (public/uploads/coverages)
            $table->json('reminders')->nullable();          // minutes before it: [1440, 60] = a day and an hour before
            $table->boolean('done')->default(false);        // «تمّت التغطية»
            $table->dateTime('done_at')->nullable();
            $table->foreignId('done_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('note')->nullable();               // late, photos missing, anything to follow
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index('starts_at');
        });

        // Who covers it: one member or more
        Schema::create('coverage_user', function (Blueprint $table) {
            $table->foreignId('coverage_id')->constrained('coverages')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->primary(['coverage_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('coverage_user');
        Schema::dropIfExists('coverages');
    }
};
