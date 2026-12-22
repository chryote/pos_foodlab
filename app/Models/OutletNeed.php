<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Master kebutuhan outlet non-stok (mis. gunting, lakban, perlengkapan operasional). */
#[Fillable(['name', 'unit', 'expense_category_id', 'is_active', 'sort_order'])]
class OutletNeed extends Model
{
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function expenseCategory(): BelongsTo
    {
        return $this->belongsTo(ExpenseCategory::class);
    }

    public function expenseOutletNeeds(): HasMany
    {
        return $this->hasMany(ExpenseOutletNeed::class);
    }

    /**
     * Daftar kebutuhan outlet aktif untuk dipilih di POS.
     *
     * @return Collection<int, self>
     */
    public static function activeList(): Collection
    {
        return static::query()
            ->where('is_active', true)
            ->with('expenseCategory:id,key,is_active')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();
    }
}
