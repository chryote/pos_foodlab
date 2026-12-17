<?php

use Database\Seeders\ItemMasterSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Perbaikan modul Produksi (2026-10-03): 22 item master belum punya biaya & harga serah (Rp0), sehingga invoice
 * pengiriman bernilai 0 dan nilai susut 0. Diisi PERKIRAAN (ItemMasterSeeder::COST) hanya untuk item yang masih
 * 0 — biaya yang sudah diisi admin tidak disentuh. Harga serah = biaya x 1,2 (asumsi, lihat docs/Asumsi_Sementara.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (ItemMasterSeeder::COST as $code => $cost) {
            DB::table('ingredients')
                ->where('code', $code)
                ->where(fn ($q) => $q->whereNull('cost_per_unit')->orWhere('cost_per_unit', 0))
                ->update(['cost_per_unit' => $cost, 'transfer_price' => round($cost * 1.2, 2)]);
        }

        // Harga serah yang masih 0 padahal biaya ada (mis. diisi manual hanya biayanya).
        DB::statement('UPDATE ingredients SET transfer_price = ROUND(cost_per_unit * 1.2, 2) WHERE transfer_price = 0 AND cost_per_unit > 0');
    }

    public function down(): void
    {
        // Data perkiraan tidak dikembalikan ke 0 (tidak aman menimpa koreksi admin).
    }
};
