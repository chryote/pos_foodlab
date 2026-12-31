<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'brand_id', 'code', 'name', 'category', 'cost_group', 'item_form', 'unit', 'purchase_uom', 'purchase_conversion', 'net_content',
    'net_content_uom', 'track_batch', 'track_expiry', 'shelf_life_days', 'outlet_purchasable', 'is_active',
    'needs_confirmation', 'notes', 'cost_per_unit', 'transfer_price', 'min_stock_qty', 'max_stock_qty',
])]
class Ingredient extends Model
{
    /** @var array<string, mixed> */
    protected $attributes = [
        'unit' => 'unit',
        'cost_group' => 'hpp',
    ];

    protected function casts(): array
    {
        return [
            'brand_id' => 'integer',
            'cost_per_unit' => 'decimal:2',
            'transfer_price' => 'decimal:2',
            'min_stock_qty' => 'decimal:4',
            'max_stock_qty' => 'decimal:4',
            'purchase_conversion' => 'decimal:4',
            'net_content' => 'decimal:4',
            'track_batch' => 'boolean',
            'track_expiry' => 'boolean',
            'outlet_purchasable' => 'boolean',
            'is_active' => 'boolean',
            'needs_confirmation' => 'boolean',
        ];
    }

    public function brand()
    {
        return $this->belongsTo(Brand::class);
    }

    public function productIngredients()
    {
        return $this->hasMany(ProductIngredient::class);
    }

    public function productionSetting()
    {
        return $this->hasOne(ProductionSetting::class);
    }

    public function stocks()
    {
        return $this->hasMany(IngredientStock::class);
    }
}
