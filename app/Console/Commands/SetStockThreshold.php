<?php

namespace App\Console\Commands;

use App\Models\Ingredient;
use App\Models\Outlet;
use App\Models\StockThreshold;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('stk:set-threshold {outlet : Outlet ID} {ingredient : Ingredient ID} {min : Batas minimum stok (min_qty)} {par : Target level pengisian ulang (par_qty)}')]
#[Description('Set/update batas minimum & target par-level stok bahan per outlet — dipakai stk:check-auto-order. Menggantikan panel admin Pusat yang belum dibangun, sama seperti pos:provision-device.')]
class SetStockThreshold extends Command
{
    public function handle(): int
    {
        $outlet = Outlet::findOrFail($this->argument('outlet'));
        $ingredient = Ingredient::findOrFail($this->argument('ingredient'));
        $min = (float) $this->argument('min');
        $par = (float) $this->argument('par');

        if ($par <= $min) {
            $this->error("par_qty ({$par}) harus lebih besar dari min_qty ({$min}) — kalau tidak, auto-order tidak akan pernah cukup mengisi ulang di atas batas minimum.");

            return self::FAILURE;
        }

        $threshold = StockThreshold::updateOrCreate(
            ['outlet_id' => $outlet->id, 'ingredient_id' => $ingredient->id],
            ['min_qty' => $min, 'par_qty' => $par]
        );

        $this->info("Threshold untuk \"{$ingredient->name}\" di outlet \"{$outlet->name}\" disimpan: min_qty={$threshold->min_qty}, par_qty={$threshold->par_qty}.");

        return self::SUCCESS;
    }
}
