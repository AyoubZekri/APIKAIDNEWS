<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «كلمات المرور»: the team's shared accounts — what it is for, the user name, the password (encrypted with APP_KEY)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shared_passwords', function (Blueprint $table) {
            $table->id();
            $table->string('title', 120);                   // what it is for (Facebook, the site's admin, the Wi-Fi...)
            $table->string('username', 190)->nullable();
            $table->text('password');                       // encrypted (the model's cast)
            $table->string('url', 255)->nullable();
            $table->string('note', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shared_passwords');
    }
};
