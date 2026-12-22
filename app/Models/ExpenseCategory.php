<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['key', 'name', 'is_active', 'sort_order'])]
class ExpenseCategory extends Model
{
    public const RESERVED_KEYS = ['belanja_bahan'];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function outletNeeds(): HasMany
    {
        return $this->hasMany(OutletNeed::class);
    }

    public function isUsedInExpenses(): bool
    {
        return Expense::where('category', $this->key)->exists();
    }

    /**
     * Daftar kategori pengeluaran manual yang aktif untuk layar POS.
     *
     * @return Collection<int, self>
     */
    public static function activeManual(): Collection
    {
        return static::query()
            ->where('is_active', true)
            ->whereNotIn('key', self::RESERVED_KEYS)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();
    }

    /**
     * Peta key => label semua kategori (menggabungkan master DB dengan config lama agar riwayat tetap terbaca).
     *
     * @return array<string, string>
     */
    public static function labelMap(): array
    {
        $fromDb = static::query()
            ->orderBy('sort_order')
            ->orderBy('name')
            ->pluck('name', 'key')
            ->all();

        return array_merge(config('kas.expense_categories', []), $fromDb);
    }
}
