<?php

namespace App\Services\Dsh;

use App\Models\ActivityLog;
use App\Models\PackingOrder;
use App\Services\Scm\PackingOrderService;
use App\Support\PackingStatus;
use Carbon\Carbon;
use Carbon\CarbonPeriod;

/**
 * Laporan Packing: jumlah paket dikemas, mutu QC (lolos / gagal per alasan), kemas ulang, dimusnahkan, kemas kurang
 * (+ PO susulan), serta kecepatan kerja (menunggu → dikemas → QC). Hanya membaca data paket dan log aktivitas;
 * kejadian QC dihitung dari log supaya paket yang gagal lalu lolos tercatat dua kali, sesuai kenyataan kerja.
 */
class PackingReportService
{
    /** @return array<string, mixed> */
    public function build(Carbon $from, Carbon $to): array
    {
        $range = [$from, $to];
        $days = max(1, (int) $from->copy()->startOfDay()->diffInDays($to->copy()->startOfDay()) + 1);

        $packed = PackingOrder::whereBetween('packed_at', $range)->get();
        $qcPassed = ActivityLog::where('action', 'packing.qc_passed')->whereBetween('created_at', $range)->count();
        $qcFailedLogs = ActivityLog::where('action', 'packing.qc_failed')->whereBetween('created_at', $range)->get();
        $qcFailed = $qcFailedLogs->count();
        $checked = $qcPassed + $qcFailed;

        $failReasons = $qcFailedLogs->map(fn ($l) => $l->properties['alasan'] ?? null)->filter()->countBy()
            ->map(fn ($count, $key) => ['label' => PackingOrderService::QC_FAIL_REASONS[$key] ?? $key, 'count' => $count])
            ->sortByDesc('count')->values()->all();

        $short = $packed->whereNotNull('shortfall_reason');
        $shortReasons = $short->countBy('shortfall_reason')
            ->map(fn ($count, $key) => ['label' => PackingOrderService::SHORTFALL_REASONS[$key] ?? $key, 'count' => $count])
            ->sortByDesc('count')->values()->all();

        $waitToPack = $packed->filter(fn ($p) => $p->created_at)->map(fn ($p) => (int) $p->created_at->diffInMinutes($p->packed_at));
        $packToQc = PackingOrder::whereBetween('qc_passed_at', $range)->whereNotNull('packed_at')->get()
            ->map(fn ($p) => max(0, (int) $p->packed_at->diffInMinutes($p->qc_passed_at)));

        $perDay = $packed->groupBy(fn ($p) => $p->packed_at->toDateString());
        $daily = [];

        foreach (CarbonPeriod::create($from->copy()->startOfDay(), $to->copy()->startOfDay()) as $d) {
            $daily[] = ['date' => $d->toDateString(), 'label' => $d->format('d/m'), 'count' => ($perDay[$d->toDateString()] ?? collect())->count()];
        }

        $actionable = PackingOrder::whereIn('status', PackingStatus::ACTIONABLE)->get();

        return [
            'days' => $days,
            'kpi' => [
                'dikemas' => $packed->count(),
                'qcDiperiksa' => $checked,
                'qcLolos' => $qcPassed,
                'qcGagal' => $qcFailed,
                'qcGagalPct' => $checked > 0 ? round($qcFailed / $checked * 100, 1) : null,
                'kemasUlang' => ActivityLog::where('action', 'packing.repacked')->whereBetween('created_at', $range)->count(),
                'dimusnahkan' => ActivityLog::where('action', 'packing.destroyed')->whereBetween('created_at', $range)->count(),
                'kemasKurang' => $short->count(),
                'poSusulan' => ActivityLog::where('action', 'packing.backorder')->whereBetween('created_at', $range)->count(),
                'avgMenungguDikemas' => $waitToPack->isNotEmpty() ? (int) round($waitToPack->avg()) : null,
                'avgDikemasKeQc' => $packToQc->isNotEmpty() ? (int) round($packToQc->avg()) : null,
                'antreanSekarang' => $actionable->count(),
                'lewatBatasSekarang' => $actionable->filter(fn ($p) => $p->isOverdue())->count(),
            ],
            'daily' => $daily,
            'failReasons' => $failReasons,
            'shortReasons' => $shortReasons,
        ];
    }
}
