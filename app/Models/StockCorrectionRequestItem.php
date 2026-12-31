<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'stock_correction_request_id',
    'ingredient_id',
    'expected_current_stock',
    'counted_qty',
    'applied_delta',
    'lot_no',
    'expiry_date',
    'stock_movement_id',
])]
class StockCorrectionRequestItem extends Model
{
    protected function casts(): array
    {
        return [
            'expected_current_stock' => 'decimal:4',
            'counted_qty' => 'decimal:4',
            'applied_delta' => 'decimal:4',
            'expiry_date' => 'date',
        ];
    }

    public function stockCorrectionRequest(): BelongsTo
    {
        return $this->belongsTo(StockCorrectionRequest::class);
    }

    public function ingredient(): BelongsTo
    {
        return $this->belongsTo(Ingredient::class);
    }

    public function stockMovement(): BelongsTo
    {
        return $this->belongsTo(StockMovement::class);
    }
}
