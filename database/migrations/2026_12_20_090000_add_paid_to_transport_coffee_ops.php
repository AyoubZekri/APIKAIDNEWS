<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** «النقل والقهوة»: what was paid of the amount; the rest is owed (coffee: a debt on the member) */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transport_coffee_ops', function (Blueprint $table) {
            $table->decimal('paid', 12, 2)->nullable()->after('amount');
        });
        // The operations already there were paid in full
        DB::table('transport_coffee_ops')->update(['paid' => DB::raw('amount')]);
    }

    public function down(): void
    {
        Schema::table('transport_coffee_ops', function (Blueprint $table) {
            $table->dropColumn('paid');
        });
    }
};
