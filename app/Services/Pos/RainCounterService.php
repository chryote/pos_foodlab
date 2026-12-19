<?php

namespace App\Services\Pos;

use App\Models\Outlet;
use App\Models\User;
use App\Models\WeatherLog;
use App\Services\ActivityLogger;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Penghitung Hujan per outlet: mencatat periode hujan (mulai -> berhenti) per hari dengan cutoff otomatis
 * pukul 22:00 WIB bila kasir lupa mengakhiri periode hujan, serta ringkasan harian beserta total durasi.
 */
class RainCounterService
{
    public const CUTOFF_HOUR = 22;

    /**
     * Tutup periode hujan yang masih terbuka melewati batas cutoff (22:00 WIB pada hari dimulai, atau akhir hari
     * bila dimulai setelah 22:00 dan sudah berganti tanggal).
     */
    public function enforceCutoff(?int $outletId = null, ?Carbon $now = null): int
    {
        $now ??= now();

        $outletIds = $outletId !== null
            ? [$outletId]
            : WeatherLog::query()->distinct()->pluck('outlet_id')->all();

        $closed = 0;

        foreach ($outletIds as $oid) {
            $didClose = DB::transaction(function () use ($oid, $now): bool {
                $latest = WeatherLog::where('outlet_id', $oid)
                    ->orderByDesc('changed_at')
                    ->orderByDesc('id')
                    ->lockForUpdate()
                    ->first();

                if (! $latest || $latest->status !== 'hujan') {
                    return false;
                }

                $startDay = $latest->changed_at->copy()->startOfDay();
                $cutoffAt = $startDay->copy()->setTime(self::CUTOFF_HOUR, 0, 0);
                $closeAt = null;

                if ($latest->changed_at->lt($cutoffAt)) {
                    if ($now->gte($cutoffAt)) {
                        $closeAt = $cutoffAt;
                    }
                } elseif ($now->gt($startDay->copy()->endOfDay())) {
                    $closeAt = $startDay->copy()->endOfDay();
                }

                if (! $closeAt) {
                    return false;
                }

                WeatherLog::create([
                    'outlet_id' => $oid,
                    'status' => 'normal',
                    'changed_by' => $latest->changed_by,
                    'changed_at' => $closeAt,
                    'is_auto_cutoff' => true,
                ]);

                return true;
            });

            if ($didClose) {
                $closed++;
            }
        }

        return $closed;
    }

    /**
     * Mulai atau akhiri periode hujan di outlet.
     */
    public function toggle(Outlet $outlet, User $by, ?Carbon $now = null): WeatherLog
    {
        $now ??= now();
        $this->enforceCutoff($outlet->id, $now);

        $log = DB::transaction(function () use ($outlet, $by, $now): WeatherLog {
            $latest = WeatherLog::where('outlet_id', $outlet->id)
                ->orderByDesc('changed_at')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            $newStatus = ($latest?->status ?? 'normal') === 'normal' ? 'hujan' : 'normal';

            return WeatherLog::create([
                'outlet_id' => $outlet->id,
                'status' => $newStatus,
                'changed_by' => $by->id,
                'changed_at' => $now,
                'is_auto_cutoff' => false,
            ]);
        });

        ActivityLogger::log(
            'pos.rain_toggled',
            $log->status === 'hujan'
                ? "Menandai mulai hujan di {$outlet->name}"
                : "Menandai hujan berhenti di {$outlet->name}",
            $log,
            ['outlet' => $outlet->name, 'status' => $log->status],
            $by
        );

        return $log;
    }

    /**
     * Status cuaca terkini untuk outlet setelah memeriksa cutoff.
     *
     * @return array{status: string, since: ?string}
     */
    public function currentStatus(int $outletId, ?Carbon $now = null): array
    {
        $this->enforceCutoff($outletId, $now);

        $latest = WeatherLog::where('outlet_id', $outletId)
            ->orderByDesc('changed_at')
            ->orderByDesc('id')
            ->first();

        return [
            'status' => $latest?->status ?? 'normal',
            'since' => $latest?->changed_at?->toIso8601String(),
        ];
    }

    /**
     * Ringkasan kejadian hujan per hari (periode & total durasi) selama `$days` hari terakhir.
     *
     * @return list<array{
     *     date: string,
     *     dateLabel: string,
     *     isToday: bool,
     *     periods: list<array{
     *         startAt: string,
     *         startLabel: string,
     *         endAt: ?string,
     *         endLabel: string,
     *         label: string,
     *         durationSeconds: int,
     *         durationMinutes: int,
     *         durationLabel: string,
     *         isOngoing: bool,
     *         isAutoCutoff: bool,
     *     }>,
     *     periodCount: int,
     *     totalSeconds: int,
     *     totalMinutes: int,
     *     totalLabel: string,
     *     hasOngoing: bool,
     * }>
     */
    public function dailySummaries(int $outletId, int $days = 30, ?Carbon $now = null): array
    {
        $now ??= now();
        $this->enforceCutoff($outletId, $now);

        $windowStart = $now->copy()->startOfDay()->subDays(max(0, $days - 1));

        $logs = WeatherLog::where('outlet_id', $outletId)
            ->where('changed_at', '>=', $windowStart)
            ->where('changed_at', '<=', $now)
            ->orderBy('changed_at')
            ->orderBy('id')
            ->get();

        $periodsByDay = [];
        $activeStart = null;

        foreach ($logs as $log) {
            if ($log->status === 'hujan') {
                if ($activeStart === null) {
                    $activeStart = $log;
                }

                continue;
            }

            if ($activeStart !== null) {
                $this->pushPeriods($periodsByDay, $activeStart->changed_at, $log->changed_at, false, (bool) $log->is_auto_cutoff);
                $activeStart = null;
            }
        }

        if ($activeStart !== null) {
            $this->pushPeriods($periodsByDay, $activeStart->changed_at, $now, true, false);
        }

        $todayKey = $now->toDateString();
        $periodsByDay[$todayKey] ??= [];
        krsort($periodsByDay);

        $summaries = [];

        foreach ($periodsByDay as $dateKey => $periods) {
            $totalSeconds = (int) array_sum(array_column($periods, 'durationSeconds'));
            $date = Carbon::parse($dateKey)->locale('id');

            $summaries[] = [
                'date' => $dateKey,
                'dateLabel' => $date->translatedFormat('l, j M Y'),
                'isToday' => $dateKey === $todayKey,
                'periods' => $periods,
                'periodCount' => count($periods),
                'totalSeconds' => $totalSeconds,
                'totalMinutes' => (int) round($totalSeconds / 60),
                'totalLabel' => self::formatDuration($totalSeconds),
                'hasOngoing' => collect($periods)->contains('isOngoing', true),
            ];
        }

        return $summaries;
    }

    public static function formatDuration(int $seconds): string
    {
        if ($seconds <= 0) {
            return '0 menit';
        }

        $totalMinutes = (int) round($seconds / 60);

        if ($totalMinutes <= 0) {
            return '< 1 menit';
        }

        $hours = intdiv($totalMinutes, 60);
        $minutes = $totalMinutes % 60;

        if ($hours === 0) {
            return "{$minutes} menit";
        }

        if ($minutes === 0) {
            return "{$hours} jam";
        }

        return "{$hours} jam {$minutes} menit";
    }

    /**
     * Pecah segmen hujan jika melewati batas tanggal agar tetap rapi per hari.
     *
     * @param  array<string, list<array<string, mixed>>>  $periodsByDay
     */
    private function pushPeriods(array &$periodsByDay, Carbon $start, Carbon $end, bool $isOngoing, bool $isAutoCutoff): void
    {
        if ($end->lt($start)) {
            return;
        }

        $cursor = $start->copy();

        while ($cursor->toDateString() < $end->toDateString()) {
            $dayEnd = $cursor->copy()->endOfDay();
            $this->appendDayPeriod($periodsByDay, $cursor, $dayEnd, false, $isAutoCutoff);
            $cursor = $dayEnd->copy()->addSecond()->startOfDay();
        }

        $this->appendDayPeriod($periodsByDay, $cursor, $end, $isOngoing, $isAutoCutoff);
    }

    /**
     * @param  array<string, list<array<string, mixed>>>  $periodsByDay
     */
    private function appendDayPeriod(array &$periodsByDay, Carbon $start, Carbon $end, bool $isOngoing, bool $isAutoCutoff): void
    {
        $dateKey = $start->toDateString();
        $seconds = max(0, (int) $start->diffInSeconds($end));
        $startLabel = $start->format('H.i');
        $endLabel = $isOngoing ? 'sekarang' : $end->format('H.i');

        $periodsByDay[$dateKey][] = [
            'startAt' => $start->toIso8601String(),
            'startLabel' => $startLabel,
            'endAt' => $isOngoing ? null : $end->toIso8601String(),
            'endLabel' => $endLabel,
            'label' => "{$startLabel} - {$endLabel} Hujan",
            'durationSeconds' => $seconds,
            'durationMinutes' => (int) round($seconds / 60),
            'durationLabel' => self::formatDuration($seconds),
            'isOngoing' => $isOngoing,
            'isAutoCutoff' => $isAutoCutoff,
        ];
    }
}
