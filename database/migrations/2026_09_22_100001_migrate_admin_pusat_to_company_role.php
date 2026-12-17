<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Login sungguhan Admin Pusat (2026-09-22) — role `admin_pusat` sejak awal
 * modul POS keliru di-scope ke outlet (`user_outlet_roles`), padahal secara
 * konsep dia peran "Pusat" lintas-outlet, bukan milik 1 outlet tertentu.
 * Dipindah ke `user_company_roles` (scoped ke PT Holding) supaya bisa pakai
 * infrastruktur login staf yang sama dengan SPV Produksi/Packing/Pengiriman
 * (Fase 8) — kredensial + face recognition + Auth::login() sungguhan,
 * bukan lagi lookup "user pertama yang ketemu" seperti sebelumnya.
 *
 * Baris lama di user_outlet_roles SENGAJA dibiarkan (tidak dihapus) — enum
 * value admin_pusat di situ juga dibiarkan, supaya migration ini reversibel
 * tanpa perlu tahu lagi baris mana yang harus dikembalikan.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE user_company_roles MODIFY role ENUM('spv_produksi', 'spv_packing', 'spv_pengiriman', 'manajer_holding', 'owner', 'admin_pusat') NOT NULL");

        $holdingId = DB::table('companies')->where('type', 'holding')->value('id');

        if ($holdingId) {
            $adminUsers = DB::table('user_outlet_roles')->where('role', 'admin_pusat')->pluck('user_id')->unique();

            foreach ($adminUsers as $userId) {
                DB::table('user_company_roles')->updateOrInsert(
                    ['user_id' => $userId, 'company_id' => $holdingId, 'role' => 'admin_pusat'],
                    ['is_active' => true, 'created_at' => now(), 'updated_at' => now()]
                );
            }
        }
    }

    public function down(): void
    {
        DB::table('user_company_roles')->where('role', 'admin_pusat')->delete();

        DB::statement("ALTER TABLE user_company_roles MODIFY role ENUM('spv_produksi', 'spv_packing', 'spv_pengiriman', 'manajer_holding', 'owner') NOT NULL");
    }
};
