<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Gap ditemukan saat implementasi Fase 6 (Dashboard Kasir — Stock Kecil):
 * ERD Dokumen 3 cuma mendefinisikan 3 jenis stock_movements (masuk_invoice,
 * keluar_penjualan, penyesuaian_closing), padahal fitur "Stock Kecil" (input
 * manual saat bahan datang, di luar alur invoice pengiriman resmi) butuh
 * jenis pemasukan tersendiri supaya tetap tercatat di ledger.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE stock_movements MODIFY type ENUM('masuk_invoice', 'masuk_manual', 'keluar_penjualan', 'penyesuaian_closing') NOT NULL");
    }

    public function down(): void
    {
        DB::statement("ALTER TABLE stock_movements MODIFY type ENUM('masuk_invoice', 'keluar_penjualan', 'penyesuaian_closing') NOT NULL");
    }
};
