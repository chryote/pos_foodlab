<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 3C (2026-10-03) — harga antar PT, tingkat 1: harga serah PT Produksi ke outlet per item,
 * dicatat sebagai snapshot di PO, invoice pengiriman, dan nilai kredit retur. `cost_per_unit`
 * kini berarti "biaya produksi (estimasi)" — dasar nilai susut, sampai modul bahan mentah ada.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ingredients', function (Blueprint $table) {
            $table->decimal('transfer_price', 14, 2)->default(0)->after('cost_per_unit');
        });

        Schema::table('purchase_order_items', function (Blueprint $table) {
            $table->decimal('unit_price', 14, 2)->nullable()->after('qty_disetujui');
        });

        Schema::table('delivery_invoice_items', function (Blueprint $table) {
            $table->decimal('unit_price', 14, 2)->default(0)->after('qty_real');
        });

        Schema::table('return_request_items', function (Blueprint $table) {
            $table->decimal('unit_price', 14, 2)->nullable()->after('qty_diterima');
        });

        // Data yang sudah ada: harga serah awal = biaya + 20% (ASUMSI demo, ubah di Master Item).
        DB::statement('UPDATE ingredients SET transfer_price = ROUND(cost_per_unit * 1.2, 2) WHERE transfer_price = 0 AND cost_per_unit > 0');
        DB::statement('UPDATE purchase_order_items poi JOIN ingredients i ON i.id = poi.ingredient_id SET poi.unit_price = i.transfer_price WHERE poi.unit_price IS NULL');
        DB::statement('UPDATE delivery_invoice_items dii JOIN ingredients i ON i.id = dii.ingredient_id SET dii.unit_price = i.transfer_price WHERE dii.unit_price = 0');
    }

    public function down(): void
    {
        Schema::table('return_request_items', fn (Blueprint $t) => $t->dropColumn('unit_price'));
        Schema::table('delivery_invoice_items', fn (Blueprint $t) => $t->dropColumn('unit_price'));
        Schema::table('purchase_order_items', fn (Blueprint $t) => $t->dropColumn('unit_price'));
        Schema::table('ingredients', fn (Blueprint $t) => $t->dropColumn('transfer_price'));
    }
};
