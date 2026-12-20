<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** «الشكاوي والآراء والاقتراحات»: the text only (no title), always under the writer's name (no anonymous) */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['title', 'anonymous'] as $column) {
            if (Schema::hasColumn('feedbacks', $column)) {
                Schema::table('feedbacks', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }

    public function down(): void
    {
        Schema::table('feedbacks', function (Blueprint $table) {
            $table->string('title', 200)->nullable()->after('kind');
            $table->boolean('anonymous')->default(false)->after('user_id');
        });
    }
};
