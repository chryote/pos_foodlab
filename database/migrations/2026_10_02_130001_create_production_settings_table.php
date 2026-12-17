<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Target produksi harian & stok minimum gudang PT Produksi per bahan.
 * Fitur usulan (belum ada brief klien) untuk dasbor SPV Produksi — nilai
 * default 0 = tidak ditargetkan / tidak dipantau.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('production_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ingredient_id')->unique()->constrained()->cascadeOnDelete();
            $table->decimal('target_daily_qty', 14, 4)->default(0);
            $table->decimal('min_stock_qty', 14, 4)->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('production_settings');
    }
};
