<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['company_id', 'ingredient_id', 'current_stock'])]
class WarehouseStock extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'current_stock' => 'decimal:4',
        ];
    }

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    public function ingredient()
    {
        return $this->belongsTo(Ingredient::class);
    }

    /**
     * Stok layak kemas = total dikurangi lot yang sudah kedaluwarsa. Memakai kolom `expired_qty`
     * bila query sudah menyertakannya (daftar Stok Gudang), jika tidak dihitung dari lot.
     */
    public function usableStock(): float
    {
        $expired = $this->getAttribute('expired_qty') ?? WarehouseStockLot::where('company_id', $this->company_id)
            ->where('ingredient_id', $this->ingredient_id)->where('qty_remaining', '>', 0)
            ->whereNotNull('expiry_date')->where('expiry_date', '<', now()->toDateString())->sum('qty_remaining');

        return max(0.0, (float) $this->current_stock - (float) $expired);
    }

    /** Lot (batch) bahan ini di gudang PT yang sama, dengan kedaluwarsa. */
    public function lots()
    {
        return $this->hasMany(WarehouseStockLot::class, 'ingredient_id', 'ingredient_id')
            ->where('company_id', $this->company_id);
    }

    /** Riwayat gerakan stok bahan ini di gudang PT yang sama. */
    public function movements()
    {
        return $this->hasMany(WarehouseStockMovement::class, 'ingredient_id', 'ingredient_id')
            ->where('company_id', $this->company_id);
    }
}
