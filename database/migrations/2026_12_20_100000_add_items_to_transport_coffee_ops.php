<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** «النقل والقهوة»: a coffee operation may hold several kinds, each with its price and how many */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transport_coffee_ops', function (Blueprint $table) {
            $table->json('items')->nullable()->after('quantity');
        });
    }

    public function down(): void
    {
        Schema::table('transport_coffee_ops', function (Blueprint $table) {
            $table->dropColumn('items');
        });
    }
};
