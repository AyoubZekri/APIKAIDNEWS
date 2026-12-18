<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * «تقويم التغطيات»: a coverage's state — none (to come), done («تمّت») or cancelled («أُلغيت») — in place of its yes / no
 * «done». done_at / done_by: when, and who, set it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('coverages', function (Blueprint $table) {
            $table->string('status', 12)->nullable()->after('poster_path');
        });
        DB::table('coverages')->where('done', true)->update(['status' => 'done']);
        Schema::table('coverages', function (Blueprint $table) {
            $table->dropColumn('done');
        });
    }

    public function down(): void
    {
        Schema::table('coverages', function (Blueprint $table) {
            $table->boolean('done')->default(false)->after('poster_path');
        });
        DB::table('coverages')->where('status', 'done')->update(['done' => true]);
        Schema::table('coverages', function (Blueprint $table) {
            $table->dropColumn('status');
        });
    }
};
