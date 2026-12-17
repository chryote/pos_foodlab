<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 3A/3B (2026-10-03): pembuangan lot, PO susulan untuk kekurangan produksi, dan jenis batch
 * (pesanan / stok / dari_stok) untuk produksi di luar pesanan.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE warehouse_stock_movements MODIFY type ENUM('produksi_masuk','keluar_ke_packing','penyesuaian','retur_masuk','buang') NOT NULL");
        DB::statement("ALTER TABLE purchase_orders MODIFY source ENUM('auto','manual','retur','susulan') NOT NULL");

        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->foreignId('parent_po_id')->nullable()->after('source')->constrained('purchase_orders')->nullOnDelete();
        });

        Schema::table('production_batches', function (Blueprint $table) {
            $table->enum('kind', ['pesanan', 'stok', 'dari_stok'])->default('pesanan')->after('batch_no');
            $table->json('plan_items')->nullable()->after('kind');          // rencana produksi stok (tanpa PO)
            $table->string('shortfall_reason', 30)->nullable()->after('cancelled_at');
            $table->string('shortfall_note')->nullable()->after('shortfall_reason');
        });
    }

    public function down(): void
    {
        Schema::table('production_batches', function (Blueprint $table) {
            $table->dropColumn(['kind', 'plan_items', 'shortfall_reason', 'shortfall_note']);
        });

        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('parent_po_id');
        });

        DB::statement("ALTER TABLE purchase_orders MODIFY source ENUM('auto','manual','retur') NOT NULL");
        DB::statement("ALTER TABLE warehouse_stock_movements MODIFY type ENUM('produksi_masuk','keluar_ke_packing','penyesuaian','retur_masuk') NOT NULL");
    }
};
