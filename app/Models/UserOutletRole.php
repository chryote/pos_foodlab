<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['user_id', 'outlet_id', 'role', 'shift', 'is_active'])]
class UserOutletRole extends Model
{
    protected function casts(): array
    {
        return [
            'shift' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /**
     * Ambil nomor shift (1 atau 2) untuk staf kasir/barista aktif di outlet tertentu.
     */
    public static function shiftForOutletUser(int $userId, int $outletId): ?int
    {
        $shift = static::query()
            ->where('user_id', $userId)
            ->where('outlet_id', $outletId)
            ->whereIn('role', ['kasir', 'barista'])
            ->where('is_active', true)
            ->orderByRaw('case when shift is not null then 0 else 1 end')
            ->orderByRaw("case when role = 'kasir' then 0 else 1 end")
            ->orderBy('id')
            ->value('shift');

        return $shift !== null ? (int) $shift : null;
    }

    /**
     * Peta user_id -> nomor shift (1 atau 2) untuk daftar staf outlet tanpa query N+1.
     *
     * @param  list<int>  $userIds
     * @return array<int, ?int>
     */
    public static function shiftMapForOutlet(int $outletId, array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        return static::query()
            ->where('outlet_id', $outletId)
            ->whereIn('user_id', $userIds)
            ->whereIn('role', ['kasir', 'barista'])
            ->where('is_active', true)
            ->orderByRaw('case when shift is not null then 0 else 1 end')
            ->orderByRaw("case when role = 'kasir' then 0 else 1 end")
            ->orderBy('id')
            ->get(['user_id', 'shift'])
            ->unique('user_id')
            ->mapWithKeys(fn (self $row): array => [(int) $row->user_id => $row->shift !== null ? (int) $row->shift : null])
            ->all();
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function outlet()
    {
        return $this->belongsTo(Outlet::class);
    }
}
