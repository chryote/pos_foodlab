<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 8 — device provisioning untuk staf non-kasir (PT Produksi/Packing/
 * Pengiriman) butuh varian tanpa outlet, sama seperti perluasan attendance_logs
 * di migration awal STK/SCM/SDM. Pola yang sama: outlet_id jadi nullable,
 * tambah company_id nullable, validasi "salah satu wajib" di level model
 * (bukan CHECK constraint — MySQL menolak CHECK pada kolom ber-FK dengan
 * aksi SET NULL/CASCADE, sudah pernah kena ini di migration attendance_logs).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('device_provisionings', function (Blueprint $table) {
            $table->foreignId('company_id')->nullable()->after('outlet_id')->constrained()->nullOnDelete();
        });

        DB::statement('ALTER TABLE device_provisionings MODIFY outlet_id BIGINT UNSIGNED NULL');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE device_provisionings MODIFY outlet_id BIGINT UNSIGNED NOT NULL');

        Schema::table('device_provisionings', function (Blueprint $table) {
            $table->dropForeign(['company_id']);
            $table->dropColumn('company_id');
        });
    }
};
