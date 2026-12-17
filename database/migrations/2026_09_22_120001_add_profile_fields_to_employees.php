<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Review fitur pra-review-klien (2026-09-22) — user menilai `employees` yang
 * dibangun Fase 7 terlalu bare (cuma untuk hitung gaji). Field lengkap
 * (NIK/alamat/tanggal lahir/dll) itu literally Fase 2 di rancangan
 * ("Manajemen SDM Lengkap", terpisah) — user secara eksplisit cuma
 * minta field inti dulu: jenis kelamin, no HP, email. `ended_at` ditambah
 * terpisah untuk menandai pegawai yang sudah berhenti (sebelumnya cuma ada
 * toggle aktif/nonaktif tanpa tanggal, jadi riwayat kapan berhenti hilang).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->enum('jenis_kelamin', ['L', 'P'])->nullable()->after('user_id');
            $table->string('no_hp')->nullable()->after('jenis_kelamin');
            $table->string('email')->nullable()->after('no_hp');
            $table->date('ended_at')->nullable()->after('joined_at');
        });
    }

    public function down(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->dropColumn(['jenis_kelamin', 'no_hp', 'email', 'ended_at']);
        });
    }
};
