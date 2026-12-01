<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** One table for the members and their accounts: every member is a user (signs in with its email) */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            // The account
            $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->text('password_copy')->nullable(); // encrypted copy, shown to the managers
            $table->foreignId('role_id')->nullable()->constrained('roles')->nullOnDelete();
            $table->text('permissions')->nullable(); // own permissions, in place of the role's
            // The member's information
            $table->string('photo')->nullable();
            $table->string('first_name');
            $table->string('last_name');
            $table->string('national_id')->nullable();
            $table->string('phone')->nullable();
            $table->date('birth_date')->nullable();
            $table->string('place_of_birth')->nullable();
            $table->string('bank_account_number')->nullable(); // حساب مالي
            $table->string('position')->nullable(); // المنصب
            // The fixed documents (the others are in member_documents)
            $table->string('national_id_document')->nullable();
            $table->string('medical_certificate')->nullable();
            $table->string('insurance_document')->nullable();
            $table->string('status')->default('active'); // active | inactive | suspended
            $table->foreignId('added_by')->nullable()->constrained('users')->nullOnDelete();
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('password_reset_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('sessions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->foreignId('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('users');
        Schema::dropIfExists('password_reset_tokens');
        Schema::dropIfExists('sessions');
    }
};
