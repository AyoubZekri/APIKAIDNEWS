<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** The posts are now «القائد», «مدير تنفيذي» and «موظف»: «القائد» is the former «مشرف» */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('users')->where('position', 'مشرف')->update(['position' => 'القائد']);
    }

    public function down(): void
    {
        DB::table('users')->where('position', 'القائد')->update(['position' => 'مشرف']);
    }
};
