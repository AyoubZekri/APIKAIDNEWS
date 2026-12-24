<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** «إعارة خارجية»: the day the equipment is to come back (an alert and a notification when it arrives) */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('equipment_operations', function (Blueprint $table) {
            $table->date('due_back')->nullable()->after('operation_date');
        });
    }

    public function down(): void
    {
        Schema::table('equipment_operations', function (Blueprint $table) {
            $table->dropColumn('due_back');
        });
    }
};
