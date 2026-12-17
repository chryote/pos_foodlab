<?php

namespace App\Services\Dsh;

use App\Models\ActivityLog;
use App\Models\PackingOrder;
use App\Models\Shipment;
use App\Models\ShipmentIncident;
use App\Services\Scm\ShipmentService;
use Carbon\Carbon;
use Carbon\CarbonPeriod;

/**
 * Laporan Pengiriman: jumlah pengiriman, waktu tempuh, keterlambatan, kendala per jenis, kinerja per ekspedisi,
 * paket yang ditolak saat serah terima, dan siapa yang mengonfirmasi tiba (SPV Pengiriman vs kasir outlet).
 * Dasar bagi PT Pengiriman untuk menjawab tagihan selisih dengan data.
 */
class ShippingReportService
{
    /** @return array<string, mixed> */
    public function build(Carbon $from, Carbon $to): array
    {
        $range = [$from, $to];
        $days = max(1, (int) $from->copy()->startOfDay()->diffInDays($to->copy()->startOfDay()) + 1);
        $sla = (int) config('shipping.transit_sla_hours');

        $shipments = Shipment::whereBetween('shipped_at', $range)->withCount('incidents')->get();
        $delivered = $shipments->whereNotNull('delivered_at');
        $hours = fn ($s) => max(0.0, $s->shipped_at->diffInMinutes($s->delivered_at) / 60);
        $transit = $delivered->map($hours);
        $lateDelivered = $delivered->filter(fn ($s) => $hours($s) >= $sla)->count();
        $stillLate = $shipments->where('status', 'dalam_perjalanan')->filter(fn ($s) => $s->isLate())->count();

        $incidents = ShipmentIncident::whereBetween('created_at', $range)->get();
        $incidentTypes = $incidents->countBy('type')
            ->map(fn ($count, $key) => ['label' => ShipmentService::INCIDENT_TYPES[$key] ?? $key, 'count' => $count])
            ->sortByDesc('count')->values()->all();

        $rejectedLogs = ActivityLog::where('action', 'shipment.rejected')->whereBetween('created_at', $range)->get();
        $rejectReasons = $rejectedLogs->map(fn ($l) => $l->properties['alasan'] ?? null)->filter()->countBy()
            ->map(fn ($count, $key) => ['label' => ShipmentService::REJECT_REASONS[$key] ?? $key, 'count' => $count])
            ->sortByDesc('count')->values()->all();

        $perVendor = $shipments->groupBy(fn ($s) => $s->vendor_logistik ?: 'Tanpa ekspedisi')
            ->map(function ($rows, $vendor) use ($hours, $sla) {
                $done = $rows->whereNotNull('delivered_at');

                return [
                    'vendor' => $vendor,
                    'count' => $rows->count(),
                    'delivered' => $done->count(),
                    'avgHours' => $done->isNotEmpty() ? round($done->map($hours)->avg(), 1) : null,
                    'late' => $rows->filter(fn ($s) => $s->delivered_at ? $hours($s) >= $sla : $s->isLate())->count(),
                    'incidents' => (int) $rows->sum('incidents_count'),
                ];
            })->sortByDesc('count')->values()->all();

        $perDay = $shipments->groupBy(fn ($s) => $s->shipped_at->toDateString());
        $daily = [];

        foreach (CarbonPeriod::create($from->copy()->startOfDay(), $to->copy()->startOfDay()) as $d) {
            $daily[] = ['date' => $d->toDateString(), 'label' => $d->format('d/m'), 'count' => ($perDay[$d->toDateString()] ?? collect())->count()];
        }

        return [
            'days' => $days,
            'sla' => $sla,
            'kpi' => [
                'dikirim' => $shipments->count(),
                'tiba' => $delivered->count(),
                'avgTempuhJam' => $transit->isNotEmpty() ? round($transit->avg(), 1) : null,
                'terlambat' => $lateDelivered + $stillLate,
                'kendala' => $incidents->count(),
                'ditolak' => $rejectedLogs->count(),
                'tibaOlehOutlet' => $delivered->where('delivered_source', 'outlet')->count(),
                'tibaOlehSpv' => $delivered->where('delivered_source', '!=', 'outlet')->count(),
                'siapDiambil' => PackingOrder::where('status', 'qc_lolos')->whereDoesntHave('shipment')->count(),
                'diJalanSekarang' => Shipment::where('status', 'dalam_perjalanan')->count(),
                'lewatBatasSekarang' => Shipment::where('status', 'dalam_perjalanan')->get()->filter(fn ($s) => $s->isLate())->count(),
            ],
            'daily' => $daily,
            'incidentTypes' => $incidentTypes,
            'rejectReasons' => $rejectReasons,
            'perVendor' => $perVendor,
        ];
    }
}
