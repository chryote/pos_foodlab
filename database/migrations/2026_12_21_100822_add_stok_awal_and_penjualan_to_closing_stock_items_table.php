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
        Schema::table('closing_stock_items', function (Blueprint $table) {
            $table->decimal('stok_awal', 14, 4)->default(0)->after('ingredient_id');
            $table->decimal('penjualan', 14, 4)->default(0)->after('stok_awal');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('closing_stock_items', function (Blueprint $table) {
            $table->dropColumn(['stok_awal', 'penjualan']);
        });
    }
};
