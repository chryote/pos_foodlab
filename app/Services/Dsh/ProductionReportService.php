<?php

namespace App\Services\Dsh;

use App\Models\PackingOrder;
use App\Models\PackingOrderItem;
use App\Models\ProductionBatch;
use App\Models\ProductionBatchItem;
use App\Models\ProductionSetting;
use App\Models\ReturnRequest;
use App\Services\Scm\PackingOrderService;
use Carbon\Carbon;
use Carbon\CarbonPeriod;

/**
 * Laporan Produksi PT Produksi untuk satu periode: volume & capaian vs target,
 * waktu proses, serta mutu (QC gagal, kemas ulang, dimusnahkan, dibatalkan).
 */
class ProductionReportService
{
    public const PERIODS = [
        '7_hari' => '7 hari terakhir',
        '14_hari' => '14 hari terakhir',
        '30_hari' => '30 hari terakhir',
        'bulan_ini' => 'Bulan ini',
        'bulan_lalu' => 'Bulan lalu',
        'kustom' => 'Pilih tanggal',
    ];

    /** @return array{0: Carbon, 1: Carbon} [dari, sampai] — awal hari s/d akhir hari. */
    public static function range(string $period, ?string $from = null, ?string $to = null): array
    {
        $today = now()->startOfDay();

        [$a, $b] = match ($period) {
            '7_hari' => [$today->copy()->subDays(6), $today->copy()],
            '14_hari' => [$today->copy()->subDays(13), $today->copy()],
            'bulan_ini' => [$today->copy()->startOfMonth(), $today->copy()],
            'bulan_lalu' => [$today->copy()->subMonthNoOverflow()->startOfMonth(), $today->copy()->subMonthNoOverflow()->endOfMonth()->startOfDay()],
            'kustom' => [
                $from ? Carbon::parse($from)->startOfDay() : $today->copy()->subDays(29),
                $to ? Carbon::parse($to)->startOfDay() : $today->copy(),
            ],
            default => [$today->copy()->subDays(29), $today->copy()],
        };

        if ($b->lt($a)) {
            [$a, $b] = [$b, $a];
        }

        return [$a, $b->copy()->endOfDay()];
    }

    /**
     * @return array{
     *   days:int,
     *   kpi: array<string, mixed>,
     *   daily: list<array{date:string, label:string, count:int}>,
     *   perIngredient: list<array<string, mixed>>,
     *   failReasons: list<array{label:string, count:int}>
     * }
     */
    public function build(Carbon $from, Carbon $to): array
    {
        $days = (int) $from->copy()->startOfDay()->diffInDays($to->copy()->startOfDay()) + 1;

        $finished = ProductionBatch::with('items')->where('status', 'selesai')->where('kind', '!=', 'dari_stok')->whereBetween('finished_at', [$from, $to])->get();
        $fromStock = ProductionBatch::where('status', 'selesai')->where('kind', 'dari_stok')->whereBetween('finished_at', [$from, $to])->count();
        $cancelled = ProductionBatch::where('status', 'dibatalkan')->whereBetween('cancelled_at', [$from, $to])->count();
        $destroyed = ProductionBatch::where('status', 'dimusnahkan')->whereBetween('cancelled_at', [$from, $to])->count();

        $durations = $finished->map(fn ($b) => $b->started_at->diffInMinutes($b->finished_at));
        $yields = $finished->map(function ($b) {
            $plan = (float) $b->items->sum('qty_rencana');

            return $plan > 0 ? (float) $b->items->sum('qty_dihasilkan') / $plan * 100 : null;
        })->filter(fn ($v) => $v !== null);

        // Mutu: paket yang pernah gagal QC pada periode vs paket yang selesai diperiksa QC pada periode.
        $failed = PackingOrder::whereBetween('qc_failed_at', [$from, $to])->get();
        $checked = PackingOrder::whereNotNull('qc_by')->whereBetween('updated_at', [$from, $to])->count();
        $checked = max($checked, $failed->count());

        $failReasons = $failed->groupBy('qc_fail_reason')->map(fn ($g, $k) => [
            'label' => PackingOrderService::QC_FAIL_REASONS[$k] ?? ($k ?: 'Tidak dicatat'),
            'count' => $g->count(),
        ])->sortByDesc('count')->values()->all();

        // Retur dalam periode (berdasarkan tanggal pengajuan): barang rusak per keputusan, kelebihan stok diterima kembali.
        $rusak = ReturnRequest::where('type', 'barang_rusak')->whereBetween('created_at', [$from, $to])->get();
        $kelebihan = ReturnRequest::where('type', 'kelebihan_stok')->whereBetween('created_at', [$from, $to])->get();

        $daily = [];
        $perDay = $finished->groupBy(fn ($b) => $b->finished_at->toDateString());
        foreach (CarbonPeriod::create($from->copy()->startOfDay(), $to->copy()->startOfDay()) as $d) {
            $daily[] = ['date' => $d->toDateString(), 'label' => $d->format('d/m'), 'count' => ($perDay[$d->toDateString()] ?? collect())->count()];
        }

        $perIngredient = $this->perIngredient($from, $to, $days);
        $receiving = $this->receiving($from, $to);

        return [
            'days' => $days,
            'kpi' => [
                'batchSelesai' => $finished->count(),
                'batchStok' => $finished->where('kind', 'stok')->count(),
                'dariStok' => $fromStock,
                'avgDurationMinutes' => $durations->isNotEmpty() ? (int) round($durations->avg()) : null,
                'avgYield' => $yields->isNotEmpty() ? (int) round($yields->avg()) : null,
                'dibatalkan' => $cancelled,
                'dimusnahkan' => $destroyed,
                'qcDiperiksa' => $checked,
                'qcGagal' => $failed->count(),
                'qcGagalPct' => $checked > 0 ? round($failed->count() / $checked * 100, 1) : null,
                'lotDibuang' => \App\Models\WarehouseStockMovement::where('type', 'buang')->whereBetween('created_at', [$from, $to])->count(),
                'nilaiSusut' => (float) collect($perIngredient)->sum('nilaiSusut'),
                'nilaiKredit' => (float) ReturnRequest::with('items')->where('disposition', 'kredit')->whereBetween('disposition_at', [$from, $to])->get()->sum(fn ($r) => $r->creditValue()),
                'nilaiPengiriman' => (float) \App\Models\DeliveryInvoice::with('items')->where('status', 'disetujui')->whereBetween('approved_at', [$from, $to])->get()->sum(fn ($i) => $i->total()),
                'returRusak' => $rusak->count(),
                'returGanti' => $rusak->where('disposition', 'ganti_baru')->count(),
                'returKredit' => $rusak->where('disposition', 'kredit')->count(),
                'returTolak' => $rusak->where('disposition', 'tolak_klaim')->count() + $rusak->where('status', 'ditolak')->whereNull('disposition')->count(),
                'returKelebihan' => $kelebihan->count(),
                'returKembali' => $kelebihan->where('disposition', 'diterima_kembali')->count(),
                'kemasUlang' => (int) PackingOrder::where('disposition', 'kemas_ulang')->whereBetween('disposition_at', [$from, $to])->count(),
            ],
            'daily' => $daily,
            'receiving' => $receiving,
            'perIngredient' => $perIngredient,
            'failReasons' => $failReasons,
        ];
    }

    /**
     * Selisih penerimaan di outlet pada periode: kekurangan → tagihan per penanggung (nilai = jumlah kurang × harga serah);
     * kelebihan → hanya informasi (diterima langsung).
     *
     * @return array{rows: list<array{label: string, jumlah: int, nilai: float, buka: float}>, kurangJumlah: int, kurangNilai: float, tagihanBukaJumlah: int, tagihanBukaNilai: float, lebihJumlah: int, lebihNilai: float}
     */
    private function receiving(Carbon $from, Carbon $to): array
    {
        $claims = \App\Models\ReceivingClaim::whereBetween('created_at', [$from, $to])->get();
        $rows = [];

        foreach (\App\Services\Pos\DeliveryInvoiceService::RESPONSIBLE as $key => $label) {
            $of = $claims->where('responsible', $key);
            $rows[] = ['label' => $label, 'jumlah' => $of->count(), 'nilai' => (float) $of->sum('amount'), 'buka' => (float) $of->where('status', 'ditagihkan')->sum('amount')];
        }

        $excess = \App\Models\DeliveryInvoice::with('items')->whereNotNull('shipment_id')->whereBetween('created_at', [$from, $to])->get()->filter(fn ($i) => $i->hasExcess());
        $open = \App\Models\ReceivingClaim::where('status', 'ditagihkan');

        return [
            'rows' => $rows,
            'kurangJumlah' => $claims->count(),
            'kurangNilai' => (float) $claims->sum('amount'),
            'tagihanBukaJumlah' => (clone $open)->count(),
            'tagihanBukaNilai' => (float) (clone $open)->sum('amount'),
            'lebihJumlah' => $excess->count(),
            'lebihNilai' => (float) $excess->sum(fn ($i) => $i->excessValue()),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function perIngredient(Carbon $from, Carbon $to, int $days): array
    {
        $produced = ProductionBatchItem::query()
            ->join('production_batches as b', 'b.id', '=', 'production_batch_items.production_batch_id')
            ->where('b.status', 'selesai')
            ->where('b.kind', '!=', 'dari_stok')
            ->whereBetween('b.finished_at', [$from, $to])
            ->groupBy('production_batch_items.ingredient_id')
            ->selectRaw('production_batch_items.ingredient_id as ingredient_id, SUM(qty_dihasilkan) as hasil, SUM(qty_rencana) as rencana')
            ->get()->keyBy('ingredient_id');

        $destroyedQty = PackingOrderItem::query()
            ->join('packing_orders as p', 'p.id', '=', 'packing_order_items.packing_order_id')
            ->where('p.status', 'dimusnahkan')
            ->whereBetween('p.disposition_at', [$from, $to])
            ->groupBy('packing_order_items.ingredient_id')
            ->selectRaw('packing_order_items.ingredient_id as ingredient_id, SUM(qty_dikemas) as qty')
            ->pluck('qty', 'ingredient_id');

        $discarded = \App\Models\WarehouseStockMovement::where('type', 'buang')->whereBetween('created_at', [$from, $to])
            ->selectRaw('ingredient_id, sum(abs(qty)) as qty')->groupBy('ingredient_id')->pluck('qty', 'ingredient_id');

        return ProductionSetting::with('ingredient')->get()
            ->filter(fn ($s) => (float) $s->target_daily_qty > 0 || isset($produced[$s->ingredient_id]))
            ->map(function ($s) use ($produced, $destroyedQty, $discarded, $days) {
                $row = $produced[$s->ingredient_id] ?? null;
                $target = (float) $s->target_daily_qty * $days;
                $hasil = (float) ($row->hasil ?? 0);
                $rencana = (float) ($row->rencana ?? 0);

                return [
                    'name' => $s->ingredient->name,
                    'unit' => $s->ingredient->unit,
                    'target' => $target,
                    'hasil' => $hasil,
                    'pct' => $target > 0 ? (int) round($hasil / $target * 100) : null,
                    'rencana' => $rencana,
                    'capaianRencana' => $rencana > 0 ? (int) round($hasil / $rencana * 100) : null,
                    'dimusnahkan' => (float) ($destroyedQty[$s->ingredient_id] ?? 0),
                    'dibuang' => (float) ($discarded[$s->ingredient_id] ?? 0),
                    // Nilai susut (estimasi) = (dimusnahkan + dibuang) × biaya produksi estimasi.
                    'nilaiSusut' => ((float) ($destroyedQty[$s->ingredient_id] ?? 0) + (float) ($discarded[$s->ingredient_id] ?? 0)) * (float) $s->ingredient->cost_per_unit,
                ];
            })
            ->sortBy('name')
            ->values()
            ->all();
    }

    public static function formatMinutes(?int $m): string
    {
        if ($m === null) {
            return '—';
        }

        return match (true) {
            $m >= 1440 => floor($m / 1440).' hari '.floor(($m % 1440) / 60).' jam',
            $m >= 60 => floor($m / 60).' jam '.($m % 60).' mnt',
            default => $m.' mnt',
        };
    }
}
