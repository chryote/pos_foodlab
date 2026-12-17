<?php

namespace Database\Seeders;

use App\Models\Ingredient;
use App\Models\ProductionSetting;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Nilai awal target produksi & stok minimum (dummy, untuk review) — diturunkan
 * dari permintaan outlet: par_qty ambang stok = 18 hari konsumsi (lihat
 * DummyDataSeeder), jadi konsumsi harian seluruh outlet = Σ(par_qty) / 18.
 *   target produksi / hari = konsumsi harian seluruh outlet
 *   stok minimum gudang    = 1 hari konsumsi (penyangga ringan)
 * Tidak menimpa nilai yang sudah diisi (hanya baris bernilai 0).
 */
class ProductionSettingDummySeeder extends Seeder
{
    public function run(): void
    {
        $dailyDemand = DB::table('stock_thresholds')
            ->selectRaw('ingredient_id, SUM(par_qty) / 18 as daily')
            ->groupBy('ingredient_id')
            ->pluck('daily', 'ingredient_id');

        foreach (Ingredient::all() as $ingredient) {
            $setting = ProductionSetting::firstOrCreate(['ingredient_id' => $ingredient->id]);
            $daily = (float) ($dailyDemand[$ingredient->id] ?? 0);

            if ($daily > 0 && (float) $setting->target_daily_qty == 0) {
                $setting->update([
                    'target_daily_qty' => round($daily, 0),
                    'min_stock_qty' => round($daily, 0),
                ]);
            }
        }

        $this->command?->info('Target produksi & stok minimum dummy terisi.');
    }
}
