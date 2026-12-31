<?php

namespace App\Console\Commands;

use App\Models\Ingredient;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('stk:set-threshold {ingredient : Ingredient ID} {min : Batas minimum stok} {max : Batas maksimum stok}')]
#[Description('Set/update batas minimum & maksimum stok global per item — sama untuk semua outlet.')]
class SetStockThreshold extends Command
{
    public function handle(): int
    {
        $ingredient = Ingredient::findOrFail($this->argument('ingredient'));
        $min = (float) $this->argument('min');
        $max = (float) $this->argument('max');

        if ($max <= $min) {
            $this->error("Stok maksimum ({$max}) harus lebih besar dari stok minimum ({$min}).");

            return self::FAILURE;
        }

        $ingredient->update(['min_stock_qty' => $min, 'max_stock_qty' => $max]);

        $this->info("Batas stok global untuk \"{$ingredient->name}\" disimpan: minimum={$ingredient->min_stock_qty}, maksimum={$ingredient->max_stock_qty}.");

        return self::SUCCESS;
    }
}
