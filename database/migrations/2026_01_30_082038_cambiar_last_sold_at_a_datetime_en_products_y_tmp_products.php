<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dateTime('last_sold_at')->nullable()->change();
        });

        Schema::table('tmp_products', function (Blueprint $table) {
            $table->dateTime('last_sold_at')->nullable()->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->date('last_sold_at')->nullable()->change();
        });

        Schema::table('tmp_products', function (Blueprint $table) {
            $table->date('last_sold_at')->nullable()->change();
        });
    }
};
