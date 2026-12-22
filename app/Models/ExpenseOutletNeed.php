<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Satu baris kebutuhan outlet non-stok yang dicatat pada pengeluaran. */
#[Fillable(['expense_id', 'outlet_need_id', 'qty'])]
class ExpenseOutletNeed extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'qty' => 'decimal:2',
        ];
    }

    public function expense(): BelongsTo
    {
        return $this->belongsTo(Expense::class);
    }

    public function outletNeed(): BelongsTo
    {
        return $this->belongsTo(OutletNeed::class);
    }
}
