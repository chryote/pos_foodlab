<?php

namespace App\Models;

use App\Models\Concerns\HasDocuments;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['outlet_id', 'shift_id', 'category', 'nominal', 'note', 'photo_path', 'goods_photo_path', 'review_flag', 'created_by', 'created_at'])]
class Expense extends Model
{
    use HasDocuments;

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'nominal' => 'decimal:2',
            'created_at' => 'datetime',
        ];
    }

    public function items()
    {
        return $this->hasMany(ExpenseItem::class);
    }

    public function outletNeeds()
    {
        return $this->hasMany(ExpenseOutletNeed::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function outlet()
    {
        return $this->belongsTo(Outlet::class);
    }

    public function shift()
    {
        return $this->belongsTo(Shift::class);
    }

    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
