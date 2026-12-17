<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['shift_id', 'item_key', 'checked_at'])]
class ShiftChecklist extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'checked_at' => 'datetime',
        ];
    }

    public function shift()
    {
        return $this->belongsTo(Shift::class);
    }
}
