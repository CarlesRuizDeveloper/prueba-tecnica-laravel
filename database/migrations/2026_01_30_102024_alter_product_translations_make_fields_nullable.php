<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::statement("ALTER TABLE product_translations MODIFY name VARCHAR(255) NULL");
        DB::statement("ALTER TABLE product_translations MODIFY description TEXT NULL");
        DB::statement("ALTER TABLE tmp_product_translations MODIFY name VARCHAR(255) NULL");
        DB::statement("ALTER TABLE tmp_product_translations MODIFY description TEXT NULL");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement("ALTER TABLE product_translations MODIFY name VARCHAR(255) NOT NULL");
        DB::statement("ALTER TABLE product_translations MODIFY description TEXT NOT NULL");
        DB::statement("ALTER TABLE tmp_product_translations MODIFY name VARCHAR(255) NOT NULL");
        DB::statement("ALTER TABLE tmp_product_translations MODIFY description TEXT NOT NULL");
    }
};
