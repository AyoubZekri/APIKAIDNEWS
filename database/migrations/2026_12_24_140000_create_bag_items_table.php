<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** «الحقيبة المؤسسية الرقمية»: a document (its file), a link, or a note («مذكرة»: its text), each with a title */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bag_items', function (Blueprint $table) {
            $table->id();
            $table->string('type', 20); // document | link | note
            $table->string('title', 200);
            $table->text('link')->nullable();
            $table->longText('body')->nullable();
            $table->string('file')->nullable(); // its path on the private disk
            $table->string('file_name')->nullable(); // its name as it was sent
            $table->unsignedBigInteger('file_size')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bag_items');
    }
};
