<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** «سجلّ الوفاء والتحفيز» has no honour date any more: not asked for (what was saved before is kept) */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('honors', fn (Blueprint $table) => $table->date('honored_on')->nullable()->change());
    }

    public function down(): void
    {
        // Kept as it is: the lines added since have no date
    }
};
