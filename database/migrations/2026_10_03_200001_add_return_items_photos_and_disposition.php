<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tahap 2 SPV Produksi (2026-10-03): retur per bahan (qty + alasan) dengan foto,
 * keputusan SPV Produksi (ganti baru / kredit / tolak klaim), pencatatan keluar stok
 * outlet, dan pemeriksaan sebelum retur kelebihan stok masuk kembali ke gudang.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('return_request_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('return_request_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ingredient_id')->constrained()->cascadeOnDelete();
            $table->decimal('qty', 14, 4);                           // diminta outlet
            $table->string('reason', 30)->nullable();                // barang_rusak: rusak | kemasan_bocor | kedaluwarsa | tidak_sesuai
            $table->decimal('qty_diterima', 14, 4)->nullable();      // klaim yang diakui SPV Produksi (rusak) / layak (kelebihan)
            $table->date('expiry_date')->nullable();                 // kedaluwarsa lot saat dimasukkan kembali ke gudang
        });

        Schema::table('return_requests', function (Blueprint $table) {
            $table->json('photo_paths')->nullable()->after('note');
            $table->string('disposition', 20)->nullable()->after('approved_by');   // ganti_baru | kredit | tolak_klaim | diterima_kembali
            $table->foreignId('disposition_by')->nullable()->after('disposition')->constrained('users')->nullOnDelete();
            $table->timestamp('disposition_at')->nullable()->after('disposition_by');
            $table->string('disposition_note')->nullable()->after('disposition_at');
            $table->foreignId('replacement_po_id')->nullable()->after('disposition_note')->constrained('purchase_orders')->nullOnDelete();
            $table->timestamp('outlet_stock_out_at')->nullable()->after('replacement_po_id');   // stok outlet sudah dikurangi (anti ganda)
        });

        DB::statement("ALTER TABLE stock_movements MODIFY type ENUM('masuk_invoice','masuk_manual','keluar_penjualan','penyesuaian_closing','keluar_retur_rusak','keluar_retur_kelebihan') NOT NULL");
        DB::statement("ALTER TABLE warehouse_stock_movements MODIFY type ENUM('produksi_masuk','keluar_ke_packing','penyesuaian','retur_masuk') NOT NULL");
        DB::statement("ALTER TABLE purchase_orders MODIFY source ENUM('auto','manual','retur') NOT NULL");
    }

    public function down(): void
    {
        DB::statement("ALTER TABLE purchase_orders MODIFY source ENUM('auto','manual') NOT NULL");
        DB::statement("ALTER TABLE warehouse_stock_movements MODIFY type ENUM('produksi_masuk','keluar_ke_packing','penyesuaian') NOT NULL");
        DB::statement("ALTER TABLE stock_movements MODIFY type ENUM('masuk_invoice','masuk_manual','keluar_penjualan','penyesuaian_closing') NOT NULL");

        Schema::table('return_requests', function (Blueprint $table) {
            $table->dropConstrainedForeignId('replacement_po_id');
            $table->dropConstrainedForeignId('disposition_by');
            $table->dropColumn(['photo_paths', 'disposition', 'disposition_at', 'disposition_note', 'outlet_stock_out_at']);
        });

        Schema::dropIfExists('return_request_items');
    }
};
