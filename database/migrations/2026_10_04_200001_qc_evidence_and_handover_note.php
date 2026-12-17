<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bukti QC (2026-10-04): setiap keputusan QC wajib berfoto; QC lolos wajib mencentang daftar periksa. Bukti ini dasar
 * Pusat menetapkan penanggung selisih penerimaan (Packing / Pengiriman) dan melengkapi Berita Acara Pemusnahan.
 * `handover_note` = catatan serah terima ke PT Pengiriman (mis. "mudah pecah").
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('packing_orders', function (Blueprint $table) {
            $table->json('qc_checklist')->nullable()->after('qc_note');            // poin daftar periksa yang dicentang (QC lolos)
            $table->json('qc_photo_paths')->nullable()->after('qc_checklist');     // foto bukti keputusan QC terakhir
            $table->json('qc_fail_photo_paths')->nullable()->after('qc_photo_paths');   // foto QC gagal terakhir (tetap ada setelah kemas ulang & lolos)
            $table->string('handover_note')->nullable()->after('qc_fail_photo_paths');
        });
    }

    public function down(): void
    {
        Schema::table('packing_orders', function (Blueprint $table) {
            $table->dropColumn(['qc_checklist', 'qc_photo_paths', 'qc_fail_photo_paths', 'handover_note']);
        });
    }
};
