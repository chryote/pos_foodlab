<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Untuk HPP/COGS dummy di Laporan Keuangan (Fase 11 KEU) — biaya per satuan
 * bahan baku. Nilai yang diisi RecipeDummySeeder murni placeholder/ilustrasi,
 * BUKAN harga asli dari klien — resep (product_ingredients) sendiri juga
 * masih menunggu sesi pemetaan dengan klien sejak awal modul POS.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ingredients', function (Blueprint $table) {
            $table->decimal('cost_per_unit', 12, 2)->default(0)->after('unit');
        });
    }

    public function down(): void
    {
        Schema::table('ingredients', function (Blueprint $table) {
            $table->dropColumn('cost_per_unit');
        });
    }
};
