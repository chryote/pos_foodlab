<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 3D (2026-10-03) — stok outlet per LOT untuk item yang mencatat kedaluwarsa. Lot terbentuk dari
 * pengiriman PT Produksi (menyimpan lot asal gudang untuk telusur), pembelian darurat outlet, atau
 * rekonsiliasi. Invarian (item berkedaluwarsa): ingredient_stocks.current_stock = jumlah qty_remaining.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('outlet_stock_lots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ingredient_id')->constrained()->cascadeOnDelete();
            $table->string('lot_no');
            $table->string('source', 20);   // pengiriman | manual | rekonsiliasi | stok_awal
            $table->date('expiry_date')->nullable();
            $table->decimal('qty_received', 14, 4);
            $table->decimal('qty_remaining', 14, 4);
            $table->foreignId('warehouse_stock_lot_id')->nullable()->constrained('warehouse_stock_lots')->nullOnDelete();
            $table->foreignId('delivery_invoice_id')->nullable()->constrained('delivery_invoices')->nullOnDelete();
            $table->timestamp('received_at')->useCurrent();
            $table->index(['outlet_id', 'ingredient_id', 'expiry_date']);
            $table->index('expiry_date');
        });

        Schema::table('stock_movements', function (Blueprint $table) {
            $table->string('note')->nullable()->after('ref_id');
        });

        DB::statement("ALTER TABLE stock_movements MODIFY type ENUM('masuk_invoice','masuk_manual','keluar_penjualan','penyesuaian_closing','keluar_retur_rusak','keluar_retur_kelebihan','buang') NOT NULL");
    }

    public function down(): void
    {
        DB::statement("ALTER TABLE stock_movements MODIFY type ENUM('masuk_invoice','masuk_manual','keluar_penjualan','penyesuaian_closing','keluar_retur_rusak','keluar_retur_kelebihan') NOT NULL");

        Schema::table('stock_movements', fn (Blueprint $t) => $t->dropColumn('note'));
        Schema::dropIfExists('outlet_stock_lots');
    }
};
