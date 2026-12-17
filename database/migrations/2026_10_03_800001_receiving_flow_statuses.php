<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Alur penerimaan barang di outlet (2026-10-03):
 *
 *  - PO: `dikirim` → `tiba` (konfirmasi tiba oleh Pengiriman) → `diterima_outlet` (kasir mengonfirmasi, butuh tinjauan
 *    Pusat karena ada selisih / tanpa acuan pengiriman) → `diterima` (final: sah / divalidasi).
 *  - Invoice penerimaan: persetujuan berdasarkan PENGECUALIAN. Tanpa selisih → sah otomatis & stok langsung naik.
 *    Kurang → stok naik sesuai yang ada, Pusat menetapkan penyelesaian & penanggung. Lebih → bagian lebih ditahan
 *    sampai Pusat setuju. `qty_posted` = jumlah yang SUDAH menambah stok outlet per baris (buku pencatatan stok).
 *  - Waktu QC lolos disimpan sendiri (`qc_passed_at`) supaya SLA tidak bergantung `updated_at`.
 *  - Status pengiriman `menunggu_pickup` (tak pernah dipakai) dihapus.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE purchase_orders MODIFY status ENUM('draft','menunggu_approval_spv','disetujui_spv','ditolak_spv','diproses_produksi','dikemas','dikirim','tiba','diterima_outlet','diterima') NOT NULL DEFAULT 'draft'");
        DB::statement("ALTER TABLE delivery_invoices MODIFY status ENUM('menunggu_approval','disetujui','cek_ulang') NOT NULL DEFAULT 'menunggu_approval'");
        DB::statement("ALTER TABLE shipments MODIFY status ENUM('dalam_perjalanan','terkirim') NOT NULL DEFAULT 'dalam_perjalanan'");
        DB::statement("ALTER TABLE stock_movements MODIFY type ENUM('masuk_invoice','masuk_manual','keluar_penjualan','penyesuaian_closing','keluar_retur_rusak','keluar_retur_kelebihan','buang','koreksi_invoice') NOT NULL");

        Schema::table('delivery_invoices', function (Blueprint $table) {
            $table->string('validation', 10)->nullable()->after('status');            // otomatis | pusat
            $table->timestamp('stock_posted_at')->nullable()->after('approved_at');    // pertama kali stok outlet bertambah
            $table->json('photo_paths')->nullable()->after('stock_posted_at');
            $table->string('variance_note', 500)->nullable()->after('photo_paths');    // catatan kasir bila ada selisih
            $table->string('responsible', 20)->nullable()->after('variance_note');     // penanggung selisih: packing | pengiriman | outlet
            $table->string('resolution_note')->nullable()->after('responsible');
            $table->string('recheck_note')->nullable()->after('resolution_note');      // permintaan cek ulang dari Pusat
            $table->timestamp('recheck_at')->nullable()->after('recheck_note');
            $table->unique('shipment_id', 'delivery_invoices_shipment_id_unique');      // satu pengiriman = satu invoice penerimaan
        });

        Schema::table('delivery_invoice_items', function (Blueprint $table) {
            $table->decimal('qty_posted', 14, 4)->default(0)->after('qty_real');
            $table->string('variance_reason', 30)->nullable()->after('unit_price');
        });

        Schema::table('packing_orders', function (Blueprint $table) {
            $table->timestamp('qc_passed_at')->nullable()->after('qc_failed_at');
        });

        // ---- data yang sudah ada ----
        // Invoice yang sudah disetujui Pusat: sah (Pusat), stok sudah naik penuh sebesar qty_real.
        DB::statement("UPDATE delivery_invoices SET validation = 'pusat', stock_posted_at = COALESCE(approved_at, created_at) WHERE status = 'disetujui'");
        DB::statement("UPDATE delivery_invoice_items dii JOIN delivery_invoices di ON di.id = dii.delivery_invoice_id SET dii.qty_posted = dii.qty_real WHERE di.status = 'disetujui'");

        // PO yang pengirimannya sudah tiba: tanpa invoice → `tiba`; invoice menunggu persetujuan → `diterima_outlet`.
        DB::statement("UPDATE purchase_orders po
            JOIN production_batches b ON b.purchase_order_id = po.id AND b.status = 'selesai'
            JOIN packing_orders p ON p.production_batch_id = b.id
            JOIN shipments s ON s.packing_order_id = p.id AND s.status = 'terkirim'
            LEFT JOIN delivery_invoices di ON di.shipment_id = s.id
            SET po.status = IF(di.id IS NULL, 'tiba', 'diterima_outlet')
            WHERE po.status = 'dikirim' AND (di.id IS NULL OR di.status = 'menunggu_approval')");

        // Waktu QC lolos: dipulihkan dari updated_at paket yang sudah lolos / diserahkan.
        DB::statement("UPDATE packing_orders SET qc_passed_at = updated_at WHERE status IN ('qc_lolos', 'handover_pengiriman') AND qc_passed_at IS NULL");
    }

    public function down(): void
    {
        Schema::table('packing_orders', fn (Blueprint $t) => $t->dropColumn('qc_passed_at'));
        Schema::table('delivery_invoice_items', fn (Blueprint $t) => $t->dropColumn(['qty_posted', 'variance_reason']));
        Schema::table('delivery_invoices', fn (Blueprint $t) => $t->dropUnique('delivery_invoices_shipment_id_unique'));
        Schema::table('delivery_invoices', fn (Blueprint $t) => $t->dropColumn(['validation', 'stock_posted_at', 'photo_paths', 'variance_note', 'responsible', 'resolution_note', 'recheck_note', 'recheck_at']));

        DB::statement("UPDATE purchase_orders SET status = 'dikirim' WHERE status = 'tiba'");
        DB::statement("UPDATE purchase_orders SET status = 'diterima' WHERE status = 'diterima_outlet'");
        DB::statement("UPDATE delivery_invoices SET status = 'menunggu_approval' WHERE status = 'cek_ulang'");
        DB::statement("DELETE FROM stock_movements WHERE type = 'koreksi_invoice'");
        DB::statement("ALTER TABLE purchase_orders MODIFY status ENUM('draft','menunggu_approval_spv','disetujui_spv','ditolak_spv','diproses_produksi','dikemas','dikirim','diterima') NOT NULL DEFAULT 'draft'");
        DB::statement("ALTER TABLE delivery_invoices MODIFY status ENUM('menunggu_approval','disetujui') NOT NULL DEFAULT 'menunggu_approval'");
        DB::statement("ALTER TABLE shipments MODIFY status ENUM('menunggu_pickup','dalam_perjalanan','terkirim') NOT NULL DEFAULT 'menunggu_pickup'");
        DB::statement("ALTER TABLE stock_movements MODIFY type ENUM('masuk_invoice','masuk_manual','keluar_penjualan','penyesuaian_closing','keluar_retur_rusak','keluar_retur_kelebihan','buang') NOT NULL");
    }
};
