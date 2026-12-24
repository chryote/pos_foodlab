<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Pengaturan global jadwal menu tidak tersedia ("Habis") di seluruh outlet pada jam tertentu.
 */
#[Fillable(['product_id', 'unavailable_from', 'unavailable_until', 'days_of_week', 'note', 'is_active'])]
class MenuSchedule extends Model
{
    /** @var array<int, string> */
    public const DAY_LABELS = [
        1 => 'Senin',
        2 => 'Selasa',
        3 => 'Rabu',
        4 => 'Kamis',
        5 => 'Jumat',
        6 => 'Sabtu',
        7 => 'Minggu',
    ];

    /** @var array<int, string> */
    public const DAY_SHORT_LABELS = [
        1 => 'Sen',
        2 => 'Sel',
        3 => 'Rab',
        4 => 'Kam',
        5 => 'Jum',
        6 => 'Sab',
        7 => 'Min',
    ];

    protected function casts(): array
    {
        return [
            'days_of_week' => 'array',
            'is_active' => 'boolean',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * Daftar hari ISO (1=Senin..7=Minggu) yang dipilih; array kosong berarti berlaku setiap hari.
     *
     * @return list<int>
     */
    public function normalizedDays(): array
    {
        $days = collect($this->days_of_week ?? [])
            ->map(fn ($day): int => (int) $day)
            ->filter(fn (int $day): bool => $day >= 1 && $day <= 7)
            ->unique()
            ->sort()
            ->values()
            ->all();

        if (count($days) === 7) {
            return [];
        }

        return $days;
    }

    public function daysLabel(): string
    {
        $days = $this->normalizedDays();

        if ($days === []) {
            return 'Setiap hari';
        }

        return collect($days)
            ->map(fn (int $day): string => self::DAY_SHORT_LABELS[$day] ?? (string) $day)
            ->implode(', ');
    }

    public function windowLabel(): string
    {
        $from = substr((string) $this->unavailable_from, 0, 5);
        $until = filled($this->unavailable_until) ? substr((string) $this->unavailable_until, 0, 5) : null;

        if ($until === null) {
            return "Mulai {$from} WIB";
        }

        return "{$from} - {$until} WIB";
    }

    public function isActiveAt(?Carbon $at = null): bool
    {
        if (! $this->is_active) {
            return false;
        }

        $at = ($at ?? now())->copy()->timezone((string) config('app.timezone', 'Asia/Jakarta'));
        $time = $at->format('H:i');
        $from = substr((string) $this->unavailable_from, 0, 5);
        $until = filled($this->unavailable_until) ? substr((string) $this->unavailable_until, 0, 5) : null;
        $days = $this->normalizedDays();

        if ($until === null) {
            if ($days !== [] && ! in_array($at->dayOfWeekIso, $days, true)) {
                return false;
            }

            return $time >= $from;
        }

        if ($from === $until) {
            return $days === [] || in_array($at->dayOfWeekIso, $days, true);
        }

        if ($from < $until) {
            if ($days !== [] && ! in_array($at->dayOfWeekIso, $days, true)) {
                return false;
            }

            return $time >= $from && $time < $until;
        }

        // Jadwal melewati tengah malam (mis. 22:00 - 06:00).
        if ($time >= $from) {
            return $days === [] || in_array($at->dayOfWeekIso, $days, true);
        }

        if ($time < $until) {
            return $days === [] || in_array($at->copy()->subDay()->dayOfWeekIso, $days, true);
        }

        return false;
    }

    /**
     * Peta status & aturan aktif per product_id untuk dikirim ke layar POS outlet.
     *
     * @return array<int, array{unavailable: bool, schedules: list<array{from: string, until: ?string, days: list<int>, note: ?string}>}>
     */
    public static function activeMap(?Carbon $at = null): array
    {
        $at = ($at ?? now())->copy()->timezone((string) config('app.timezone', 'Asia/Jakarta'));

        $grouped = static::query()
            ->where('is_active', true)
            ->orderBy('unavailable_from')
            ->orderBy('id')
            ->get()
            ->groupBy('product_id');

        $result = [];

        foreach ($grouped as $productId => $schedules) {
            $result[(int) $productId] = [
                'unavailable' => $schedules->contains(fn (self $schedule): bool => $schedule->isActiveAt($at)),
                'schedules' => $schedules->map(fn (self $schedule): array => [
                    'from' => substr((string) $schedule->unavailable_from, 0, 5),
                    'until' => filled($schedule->unavailable_until) ? substr((string) $schedule->unavailable_until, 0, 5) : null,
                    'days' => $schedule->normalizedDays(),
                    'note' => $schedule->note,
                ])->values()->all(),
            ];
        }

        return $result;
    }

    /**
     * Daftar nama menu yang sedang tidak tersedia (habis) pada waktu tertentu.
     *
     * @param  array<int, int|string>  $productIds
     * @return list<string>
     */
    public static function unavailableProductNames(array $productIds, ?Carbon $at = null): array
    {
        if ($productIds === []) {
            return [];
        }

        $at = ($at ?? now())->copy()->timezone((string) config('app.timezone', 'Asia/Jakarta'));

        return static::query()
            ->with('product:id,name')
            ->whereIn('product_id', $productIds)
            ->where('is_active', true)
            ->get()
            ->filter(fn (self $schedule): bool => $schedule->isActiveAt($at) && $schedule->product !== null)
            ->map(fn (self $schedule): string => $schedule->product->name)
            ->unique()
            ->values()
            ->all();
    }
}
