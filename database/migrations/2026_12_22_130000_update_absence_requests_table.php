<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «الغيابات» as it is now, on a table made by the first version: the reason written (longer), no half day nor note,
 * and who recorded an absence (not asked for). Nothing changes on a table that already has it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('absence_requests', function (Blueprint $table) {
            $table->string('reason', 500)->change();
        });
        foreach (['half_day', 'note'] as $column) {
            if (Schema::hasColumn('absence_requests', $column)) {
                Schema::table('absence_requests', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
        if (! Schema::hasColumn('absence_requests', 'recorded_by')) {
            Schema::table('absence_requests', function (Blueprint $table) {
                $table->foreignId('recorded_by')->nullable()->after('status')->constrained('users')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        // Kept as it is
    }
};
