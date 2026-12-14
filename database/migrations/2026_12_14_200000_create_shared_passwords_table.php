<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «كلمات المرور»: the team's shared passwords — what each is for, and the password (encrypted with APP_KEY)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shared_passwords', function (Blueprint $table) {
            $table->id();
            $table->string('title', 120);                   // what it is for (Facebook, the site's admin, the Wi-Fi...)
            $table->text('password');                       // encrypted (the model's cast)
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
