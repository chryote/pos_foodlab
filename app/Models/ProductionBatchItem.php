<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['production_batch_id', 'ingredient_id', 'qty_dihasilkan', 'qty_rencana', 'expiry_date'])]
class ProductionBatchItem extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'qty_dihasilkan' => 'decimal:4',
            'qty_rencana' => 'decimal:4',
            'expiry_date' => 'date',
        ];
    }

    public function productionBatch()
    {
        return $this->belongsTo(ProductionBatch::class);
    }

    public function ingredient()
    {
        return $this->belongsTo(Ingredient::class);
    }
}
