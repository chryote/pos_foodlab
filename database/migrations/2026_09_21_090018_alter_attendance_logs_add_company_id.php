<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Perluasan untuk absensi staf non-kasir (PT Produksi/Packing/Pengiriman/Holding),
 * yang dapat web app/link absensi sendiri di luar POS outlet — lihat
 * ERD_Skema_Database_STK_SCM_SDM_v1.md Bagian 7. outlet_id tetap wajib untuk
 * kasir, company_id dipakai staf PT lain; salah satu dari keduanya wajib terisi.
 *
 * Validasi "salah satu wajib terisi" TIDAK dibuat sebagai CHECK constraint di
 * level database — MySQL 8 menolak CHECK pada kolom yang punya FK dengan aksi
 * SET NULL/CASCADE (error 3823), dan kedua kolom di sini memang butuh
 * nullOnDelete/cascadeOnDelete. Validasi ini jadi tanggung jawab model
 * AttendanceLog (rule aplikasi), bukan constraint DB.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendance_logs', function (Blueprint $table) {
            $table->foreignId('company_id')->nullable()->after('outlet_id')->constrained()->nullOnDelete();
        });

        DB::statement('ALTER TABLE attendance_logs MODIFY outlet_id BIGINT UNSIGNED NULL');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE attendance_logs MODIFY outlet_id BIGINT UNSIGNED NOT NULL');

        Schema::table('attendance_logs', function (Blueprint $table) {
            $table->dropForeign(['company_id']);
            $table->dropColumn('company_id');
        });
    }
};
