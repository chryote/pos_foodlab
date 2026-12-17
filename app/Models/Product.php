<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['category_id', 'name', 'price', 'is_active'])]
class Product extends Model
{
    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'is_active' => 'boolean',
        ];
    }

    public function category()
    {
        return $this->belongsTo(ProductCategory::class, 'category_id');
    }

    public function ingredients()
    {
        return $this->hasMany(ProductIngredient::class);
    }

    /**
     * Biaya bahan per 1 porsi: resep x harga serah (jatuh ke biaya produksi bila harga serah kosong). Memuat `ingredients.ingredient`
     * bila belum (daftar sebaiknya eager load agar tidak N+1).
     */
    public function recipeCost(): float
    {
        $this->loadMissing('ingredients.ingredient');

        return (float) $this->ingredients->sum(function ($line) {
            $i = $line->ingredient;
            $price = (float) $i->transfer_price > 0 ? (float) $i->transfer_price : (float) $i->cost_per_unit;

            return (float) $line->qty_per_unit * $price;
        });
    }

    /** Margin (persen) terhadap harga jual; null bila harga 0. */
    public function marginPercent(): ?float
    {
        $price = (float) $this->price;

        return $price > 0 ? round(($price - $this->recipeCost()) / $price * 100, 1) : null;
    }
}
