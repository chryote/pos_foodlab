<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['closing_stock_id', 'ingredient_id', 'stok_awal', 'penjualan', 'stok_sistem', 'stok_real', 'selisih'])]
class ClosingStockItem extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'stok_awal' => 'decimal:4',
            'penjualan' => 'decimal:4',
            'stok_sistem' => 'decimal:4',
            'stok_real' => 'decimal:4',
            'selisih' => 'decimal:4',
        ];
    }

    public function closingStock()
    {
        return $this->belongsTo(ClosingStock::class);
    }

    public function ingredient()
    {
        return $this->belongsTo(Ingredient::class);
    }
}
