<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** «إعارة خارجية»: equipment lent outside, to a name (no member) */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('equipment_operations', function (Blueprint $table) {
            $table->string('external_name')->nullable()->after('member_id');
        });
    }

    public function down(): void
    {
        Schema::table('equipment_operations', function (Blueprint $table) {
            $table->dropColumn('external_name');
        });
    }
};
