<?php

namespace App\Services\Dsh;

use App\Models\CashHandover;
use App\Models\Order;
use App\Models\PackingOrder;
use App\Models\ProductionBatch;
use App\Models\PurchaseOrder;
use App\Models\Shipment;
use App\Models\WeatherLog;
use Illuminate\Support\Collection;

/**
 * Dashboard & Analitik (Fase 12, penutup roadmap 12 fase) — sesuai keputusan
 * sesi perencanaan besar: TETAP POLLING (konsisten dengan Keputusan Arsitektur
 * POS yang sudah dikunci — bukan WebSocket/Laravel Reverb meski rancangan awal
 * sempat menyebutnya), dan TIDAK ADA tabel baru — murni agregasi read-only
 * lintas semua modul yang sudah dibangun (POS, SCM, KAS).
 */
class DashboardService
{
    public function build(): array
    {
        return [
            'salesToday' => $this->salesToday(),
            'weatherVsRevenue' => $this->weatherVsRevenue(),
            'kasRecap' => $this->kasRecap(),
            'scmPipeline' => $this->scmPipeline(),
        ];
    }

    /**
     * Method publik per-bagian (2026-09-22, migrasi Filament Fase 6) — widget
     * Filament dipecah per kartu (pola umum Filament, tiap widget independen
     * + polling sendiri), jadi butuh akses ke tiap bagian tanpa harus hitung
     * ulang semuanya lewat build(). build() sendiri tetap dipertahankan apa
     * adanya untuk siapa pun yang butuh payload lengkap sekali panggil.
     */
    /** $outletId null = konsolidasi semua outlet. */
    public function salesToday(?int $outletId = null): array
    {
        $todayOrders = Order::when($outletId, fn ($q) => $q->where('outlet_id', $outletId))
            ->whereDate('created_at', today())
            ->where('status', '!=', 'dibatalkan')
            ->get();

        return [
            'orderCount' => $todayOrders->count(),
            'totalRevenue' => (float) $todayOrders->sum('total'),
        ];
    }

    /**
     * $outletId null = konsolidasi semua outlet. Cuaca dicocokkan per outlet
     * (cuaca outlet A tidak mempengaruhi order outlet B).
     */
    public function weatherVsRevenue(?int $outletId = null): array
    {
        $orders = Order::when($outletId, fn ($q) => $q->where('outlet_id', $outletId))
            ->where('status', '!=', 'dibatalkan')
            ->whereDate('created_at', '>=', now()->subDays(30))
            ->orderBy('created_at')
            ->get(['outlet_id', 'total', 'created_at']);

        $logsByOutlet = WeatherLog::when($outletId, fn ($q) => $q->where('outlet_id', $outletId))
            ->orderBy('changed_at')
            ->get(['outlet_id', 'status', 'changed_at'])
            ->groupBy('outlet_id');

        $buckets = ['normal' => collect(), 'hujan' => collect()];

        foreach ($orders->groupBy('outlet_id') as $oid => $outletOrders) {
            $logs = $logsByOutlet->get($oid, collect())->values();
            $i = 0;
            $status = 'normal';

            // order & log sama-sama terurut waktu — satu kali jalan (two-pointer).
            foreach ($outletOrders as $order) {
                while ($i < $logs->count() && $logs[$i]->changed_at <= $order->created_at) {
                    $status = $logs[$i++]->status;
                }
                $buckets[$status]->push((float) $order->total);
            }
        }

        return collect($buckets)->map(fn (Collection $revenues, $status) => [
            'status' => $status,
            'orderCount' => $revenues->count(),
            'avgRevenue' => $revenues->count() > 0 ? $revenues->avg() : 0.0,
        ])->values()->all();
    }

    public function kasRecap(): array
    {
        return CashHandover::selectRaw('status, count(*) as jumlah, sum(total_kas_fisik) as total')
            ->groupBy('status')
            ->get()
            ->map(fn ($row) => [
                'status' => $row->status,
                'jumlah' => (int) $row->jumlah,
                'total' => (float) $row->total,
            ])->all();
    }

    public function scmPipeline(): array
    {
        return [
            'purchaseOrders' => PurchaseOrder::selectRaw('status, count(*) as jumlah')->groupBy('status')->pluck('jumlah', 'status'),
            'productionBatches' => ProductionBatch::selectRaw('status, count(*) as jumlah')->groupBy('status')->pluck('jumlah', 'status'),
            'packingOrders' => PackingOrder::selectRaw('status, count(*) as jumlah')->groupBy('status')->pluck('jumlah', 'status'),
            'shipments' => Shipment::selectRaw('status, count(*) as jumlah')->groupBy('status')->pluck('jumlah', 'status'),
        ];
    }
}
