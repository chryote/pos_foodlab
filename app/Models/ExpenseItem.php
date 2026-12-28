<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** Satu baris bahan pada belanja bahan (pengeluaran yang sekaligus menambah stok outlet). */
#[Fillable(['expense_id', 'ingredient_id', 'qty', 'unit_cost', 'expiry_date'])]
class ExpenseItem extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return ['qty' => 'decimal:4', 'unit_cost' => 'decimal:4', 'expiry_date' => 'date'];
    }

    public function expense()
    {
        return $this->belongsTo(Expense::class);
    }

    public function ingredient()
    {
        return $this->belongsTo(Ingredient::class);
    }
}
