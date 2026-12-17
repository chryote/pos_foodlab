<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['return_request_id', 'ingredient_id', 'qty', 'reason', 'qty_diterima', 'unit_price', 'expiry_date'])]
class ReturnRequestItem extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'qty' => 'decimal:4',
            'qty_diterima' => 'decimal:4',
            'unit_price' => 'decimal:2',
            'expiry_date' => 'date',
        ];
    }

    /** Nilai kredit baris = jumlah diakui × harga satuan terkunci (hanya bermakna untuk keputusan kredit). */
    public function creditValue(): float
    {
        return (float) $this->qty_diterima * (float) $this->unit_price;
    }

    public function returnRequest()
    {
        return $this->belongsTo(ReturnRequest::class);
    }

    public function ingredient()
    {
        return $this->belongsTo(Ingredient::class);
    }
}
