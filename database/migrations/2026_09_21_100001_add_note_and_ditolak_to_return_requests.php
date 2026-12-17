<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Gap ditemukan saat implementasi Fase 6 SCM (Retur): skema awal
 * (ERD_Skema_Database_STK_SCM_SDM_v1.md Bagian 4.6) tidak punya kolom untuk
 * kasir menjelaskan APA yang diretur/kenapa, dan status enum-nya tidak punya
 * jalur "ditolak" — padahal klaim retur yang keliru/tidak valid dari outlet
 * adalah skenario wajar yang perlu bisa ditolak SPV, sama seperti
 * cancellation_requests dan purchase_orders yang sudah punya jalur tolak.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('return_requests', function (Blueprint $table) {
            $table->string('note')->nullable()->after('type');
        });

        DB::statement("ALTER TABLE return_requests MODIFY status ENUM('diajukan', 'disetujui_spv', 'ditolak', 'diambil_pengiriman', 'selesai') NOT NULL DEFAULT 'diajukan'");
    }

    public function down(): void
    {
        DB::statement("ALTER TABLE return_requests MODIFY status ENUM('diajukan', 'disetujui_spv', 'diambil_pengiriman', 'selesai') NOT NULL DEFAULT 'diajukan'");

        Schema::table('return_requests', function (Blueprint $table) {
            $table->dropColumn('note');
        });
    }
};
