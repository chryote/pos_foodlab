<?php

namespace App\Services\Dsh;

use App\Models\Outlet;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Analitik penjualan untuk dasbor manajemen: ringkasan KPI (dengan pertumbuhan
 * dibanding periode sebelumnya yang sama panjang), tren harian per outlet,
 * produk terlaris, dan jam ramai. Murni agregasi read-only dari tabel orders.
 *
 * `$filters` berasal dari filter dasbor: period (hari_ini|7_hari|30_hari|bulan_ini|
 * bulan_lalu|kustom), dari/sampai (untuk kustom), dan outlet (id atau kosong = semua).
 */
class SalesAnalyticsService
{
    public const PERIODS = [
        'hari_ini' => 'Hari ini',
        '7_hari' => '7 hari terakhir',
        '30_hari' => '30 hari terakhir',
        'bulan_ini' => 'Bulan ini',
        'bulan_lalu' => 'Bulan lalu',
        'kustom' => 'Pilih tanggal...',
    ];

    /** @return array{0: Carbon, 1: Carbon} awal & akhir periode (inklusif, seluruh hari). */
    public function range(array $filters): array
    {
        $today = now()->startOfDay();

        [$start, $end] = match ($filters['period'] ?? '30_hari') {
            'hari_ini' => [$today->copy(), $today->copy()],
            '7_hari' => [$today->copy()->subDays(6), $today->copy()],
            'bulan_ini' => [$today->copy()->startOfMonth(), $today->copy()],
            'bulan_lalu' => [$today->copy()->subMonthNoOverflow()->startOfMonth(), $today->copy()->subMonthNoOverflow()->endOfMonth()->startOfDay()],
            'kustom' => [
                Carbon::parse($filters['dari'] ?? $today->copy()->subDays(29)),
                Carbon::parse($filters['sampai'] ?? $today),
            ],
            default => [$today->copy()->subDays(29), $today->copy()],
        };

        if ($start->gt($end)) {
            [$start, $end] = [$end, $start];
        }

        return [$start->copy()->startOfDay(), $end->copy()->endOfDay()];
    }

    /** @return array{0: Carbon, 1: Carbon} periode pembanding: sama panjang, tepat sebelum periode ini. */
    public function previousRange(Carbon $start, Carbon $end): array
    {
        $days = $start->copy()->startOfDay()->diffInDays($end->copy()->startOfDay()) + 1;

        return [$start->copy()->subDays($days)->startOfDay(), $start->copy()->subDay()->endOfDay()];
    }

    public function label(array $filters): string
    {
        [$start, $end] = $this->range($filters);

        return $start->isSameDay($end)
            ? $start->translatedFormat('d M Y')
            : $start->translatedFormat('d M Y').' – '.$end->translatedFormat('d M Y');
    }

    /** @return array{revenue: float, orders: int, avgTicket: float, cancelRate: float, cashVariance: float, prevRevenue: float, prevOrders: int, revenueGrowth: ?float, ordersGrowth: ?float} */
    public function kpi(array $filters): array
    {
        [$start, $end] = $this->range($filters);
        [$pStart, $pEnd] = $this->previousRange($start, $end);

        $current = $this->totals($start, $end, $filters['outlet'] ?? null);
        $previous = $this->totals($pStart, $pEnd, $filters['outlet'] ?? null);

        $variance = (float) DB::table('shifts')
            ->where('status', 'ditutup')
            ->whereBetween('closed_at', [$start, $end])
            ->when($filters['outlet'] ?? null, fn ($q, $o) => $q->where('outlet_id', $o))
            ->sum('selisih');

        return [
            'revenue' => $current['revenue'],
            'orders' => $current['orders'],
            'avgTicket' => $current['orders'] > 0 ? $current['revenue'] / $current['orders'] : 0.0,
            'cancelRate' => $current['all'] > 0 ? $current['cancelled'] / $current['all'] * 100 : 0.0,
            'cashVariance' => $variance,
            'prevRevenue' => $previous['revenue'],
            'prevOrders' => $previous['orders'],
            'revenueGrowth' => $previous['revenue'] > 0 ? ($current['revenue'] - $previous['revenue']) / $previous['revenue'] * 100 : null,
            'ordersGrowth' => $previous['orders'] > 0 ? ($current['orders'] - $previous['orders']) / $previous['orders'] * 100 : null,
        ];
    }

    private function totals(CarbonInterface $start, CarbonInterface $end, ?int $outletId): array
    {
        $row = DB::table('orders')
            ->whereBetween('created_at', [$start, $end])
            ->when($outletId, fn ($q, $o) => $q->where('outlet_id', $o))
            ->selectRaw("sum(case when status <> 'dibatalkan' and payment_method <> 'kupon' then total else 0 end) as revenue,
                         sum(case when status <> 'dibatalkan' then 1 else 0 end) as orders,
                         sum(case when status = 'dibatalkan' then 1 else 0 end) as cancelled,
                         count(*) as total_all")
            ->first();

        return [
            'revenue' => (float) ($row->revenue ?? 0),
            'orders' => (int) ($row->orders ?? 0),
            'cancelled' => (int) ($row->cancelled ?? 0),
            'all' => (int) ($row->total_all ?? 0),
        ];
    }

    /**
     * Pendapatan per hari, satu seri per outlet (atau satu seri bila 1 outlet dipilih).
     * Satu hari saja → rincian per jam.
     *
     * @return array{labels: list<string>, series: list<array{name: string, data: list<float>}>}
     */
    public function revenueTrend(array $filters): array
    {
        [$start, $end] = $this->range($filters);
        $singleDay = $start->isSameDay($end);

        $bucketSql = $singleDay ? 'HOUR(created_at)' : 'DATE(created_at)';

        $rows = DB::table('orders')
            ->where('status', '<>', 'dibatalkan')
            ->where('payment_method', '<>', 'kupon')   // kupon = promosi, bukan pendapatan
            ->whereBetween('created_at', [$start, $end])
            ->when($filters['outlet'] ?? null, fn ($q, $o) => $q->where('outlet_id', $o))
            ->selectRaw("outlet_id, {$bucketSql} as bucket, sum(total) as revenue")
            ->groupBy('outlet_id', DB::raw($bucketSql))
            ->get();

        if ($singleDay) {
            $keys = range(7, 21);
            $labels = array_map(fn ($h) => sprintf('%02d.00', $h), $keys);
        } else {
            $keys = [];
            for ($d = $start->copy(); $d->lte($end); $d->addDay()) {
                $keys[] = $d->toDateString();
            }
            $labels = array_map(fn ($k) => Carbon::parse($k)->translatedFormat('d M'), $keys);
        }

        $outlets = Outlet::orderBy('id')->pluck('name', 'id');
        $byOutlet = $rows->groupBy('outlet_id');
        $series = [];

        foreach ($byOutlet as $outletId => $items) {
            $map = $items->pluck('revenue', 'bucket');
            $series[] = [
                'name' => $outlets[$outletId] ?? 'Outlet #'.$outletId,
                'data' => array_map(fn ($k) => (float) ($map[$k] ?? 0), $keys),
            ];
        }

        usort($series, fn ($a, $b) => strcmp($a['name'], $b['name']));

        return ['labels' => $labels, 'series' => $series];
    }

    /** @return list<array{name: string, qty: int, revenue: float}> */
    public function topProducts(array $filters, int $limit = 8): array
    {
        [$start, $end] = $this->range($filters);

        return DB::table('order_items as i')
            ->join('orders as o', 'o.id', '=', 'i.order_id')
            ->join('products as p', 'p.id', '=', 'i.product_id')
            ->where('o.status', '<>', 'dibatalkan')
            ->where('o.payment_method', '<>', 'kupon')
            ->whereBetween('o.created_at', [$start, $end])
            ->when($filters['outlet'] ?? null, fn ($q, $outlet) => $q->where('o.outlet_id', $outlet))
            ->groupBy('p.id', 'p.name')
            ->selectRaw('p.name as name, sum(i.qty) as qty, sum(i.qty * i.price) as revenue')
            ->orderByDesc('revenue')
            ->limit($limit)
            ->get()
            ->map(fn ($r) => ['name' => $r->name, 'qty' => (int) $r->qty, 'revenue' => (float) $r->revenue])
            ->all();
    }

    /**
     * Jumlah transaksi per jam buka (07–21).
     *
     * @return array{labels: list<string>, data: list<int>}
     */
    public function ordersByHour(array $filters): array
    {
        [$start, $end] = $this->range($filters);

        $rows = DB::table('orders')
            ->where('status', '<>', 'dibatalkan')
            ->whereBetween('created_at', [$start, $end])
            ->when($filters['outlet'] ?? null, fn ($q, $o) => $q->where('outlet_id', $o))
            ->selectRaw('HOUR(created_at) as h, count(*) as n')
            ->groupBy('h')
            ->pluck('n', 'h');

        $hours = range(7, 21);

        return [
            'labels' => array_map(fn ($h) => sprintf('%02d.00', $h), $hours),
            'data' => array_map(fn ($h) => (int) ($rows[$h] ?? 0), $hours),
        ];
    }

    /** @return list<array{name: string, revenue: float, orders: int}> */
    public function revenueByOutlet(array $filters): array
    {
        [$start, $end] = $this->range($filters);

        return DB::table('orders as o')
            ->join('outlets as ou', 'ou.id', '=', 'o.outlet_id')
            ->where('o.status', '<>', 'dibatalkan')
            ->whereBetween('o.created_at', [$start, $end])
            ->groupBy('ou.id', 'ou.name')
            ->selectRaw("ou.name as name, sum(case when o.payment_method <> 'kupon' then o.total else 0 end) as revenue, count(*) as orders")
            ->orderByDesc('revenue')
            ->get()
            ->map(fn ($r) => ['name' => $r->name, 'revenue' => (float) $r->revenue, 'orders' => (int) $r->orders])
            ->all();
    }
}
