<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Panel Filament kedua untuk SPV Regional (2026-09-23) — approve PO/retur
 * lintas-outlet di region-nya, sambil TETAP login overlay fisik di kasir
 * (user_outlet_roles) untuk ambil kas seperti biasa. Sama polanya dengan
 * migrasi admin_pusat (2026_09_22_100001) TAPI baris lama di
 * user_outlet_roles SENGAJA TIDAK dihapus (beda dari cleanup admin_pusat,
 * lihat 2026_09_22_110001) — baris itu jadi definisi "outlet mana saja
 * termasuk region SPV ini" untuk Resource Filament baru
 * (PurchaseOrderResource/ReturnRequestResource), bukan cuma riwayat.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE user_company_roles MODIFY role ENUM('spv_produksi', 'spv_packing', 'spv_pengiriman', 'manajer_holding', 'owner', 'admin_pusat', 'spv_regional') NOT NULL");

        $penjualanId = DB::table('companies')->where('type', 'penjualan')->value('id');

        if ($penjualanId) {
            $spvUsers = DB::table('user_outlet_roles')
                ->where('role', 'spv_regional')
                ->where('is_active', true)
                ->pluck('user_id')
                ->unique();

            foreach ($spvUsers as $userId) {
                DB::table('user_company_roles')->updateOrInsert(
                    ['user_id' => $userId, 'company_id' => $penjualanId, 'role' => 'spv_regional'],
                    ['is_active' => true, 'created_at' => now(), 'updated_at' => now()]
                );
            }
        }
    }

    public function down(): void
    {
        DB::table('user_company_roles')->where('role', 'spv_regional')->delete();

        DB::statement("ALTER TABLE user_company_roles MODIFY role ENUM('spv_produksi', 'spv_packing', 'spv_pengiriman', 'manajer_holding', 'owner', 'admin_pusat') NOT NULL");
    }
};
