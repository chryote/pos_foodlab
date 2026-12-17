<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Kerapian teknis (audit pra-klien kategori D, 2026-09-22) — baris admin_pusat
 * lama di user_outlet_roles sengaja dibiarkan saat migrasi ke user_company_roles
 * (2026_09_22_100001) untuk reversibility. Semua kode yang tadinya query
 * outletRoles untuk admin_pusat sudah dipindah ke companyRoles (ProvisionDevice,
 * ProvisionCompanyDevice — DeliveryInvoiceController/CashHandoverController
 * sudah pakai Auth::user() sejak retrofit login sungguhan). Aman dihapus
 * sekarang supaya cuma ada 1 sumber data untuk role ini.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('user_outlet_roles')->where('role', 'admin_pusat')->delete();
    }

    public function down(): void
    {
        // Tidak direkonstruksi otomatis — kalau perlu dikembalikan, assign ulang
        // manual (data outlet_id mana yang dulu dipakai sudah tidak relevan,
        // role ini sekarang murni company-scoped).
    }
};
