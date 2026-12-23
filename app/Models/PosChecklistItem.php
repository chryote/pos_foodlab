<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/** Item checklist sebelum buka booth di layar login kasir (berlaku untuk semua outlet). */
#[Fillable(['key', 'label', 'sort_order', 'is_active'])]
class PosChecklistItem extends Model
{
    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $item): void {
            if (blank($item->key) && filled($item->label)) {
                $base = (string) Str::of($item->label)->slug('_')->limit(50, '');
                $base = $base !== '' ? $base : 'item';
                $candidate = $base;
                $suffix = 2;

                while (static::where('key', $candidate)->exists()) {
                    $candidate = Str::limit($base, 50 - strlen('_'.$suffix), '').'_'.$suffix;
                    $suffix++;
                }

                $item->key = $candidate;
            }
        });
    }

    public function isUsedInShifts(): bool
    {
        return ShiftChecklist::where('item_key', $this->key)->exists();
    }

    /**
     * Daftar item checklist aktif untuk ditampilkan saat kasir membuka booth.
     *
     * @return Collection<int, self>
     */
    public static function activeItems(): Collection
    {
        return static::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
    }

    /**
     * Daftar key item checklist aktif.
     *
     * @return list<string>
     */
    public static function activeKeys(): array
    {
        return static::activeItems()->pluck('key')->all();
    }
}
