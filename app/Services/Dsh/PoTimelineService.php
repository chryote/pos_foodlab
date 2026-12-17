<?php

namespace App\Services\Dsh;

use App\Models\PurchaseOrder;
use App\Services\Pos\DeliveryInvoiceService;
use Filament\Infolists\Components\ViewEntry;
use Illuminate\Support\Carbon;

/**
 * Lini masa satu PO dari diajukan sampai divalidasi Pusat — turunan murni dari data yang sudah ada (tidak ada
 * tabel baru). Dipakai di halaman detail Packing, Pengiriman, Invoice, PO, dan Lacak PO supaya semua peran melihat
 * posisi barang yang sama, bukan hanya status modulnya sendiri.
 */
class PoTimelineService
{
    private const PAYMENT_SOURCE = ['auto' => 'otomatis (stok menipis)', 'retur' => 'penggantian retur', 'susulan' => 'susulan'];

    /**
     * @return list<array{label: string, at: ?Carbon, by: ?string, note: ?string, state: string}>  state: done|current|pending
     */
    public function steps(PurchaseOrder $po): array
    {
        $po->loadMissing([
            'approvedBy', 'parentPo',
            'productionBatches.producedBy', 'productionBatches.packingOrder.packedBy', 'productionBatches.packingOrder.qcBy',
            'productionBatches.packingOrder.shipment.shippedBy', 'productionBatches.packingOrder.shipment.deliveryInvoice.approvedBy',
        ]);

        $batches = $po->productionBatches->sortBy('id');
        $batch = $batches->whereIn('status', ['diproses', 'selesai'])->last() ?? $batches->last();
        $reworks = $batches->where('status', 'dimusnahkan')->count();
        $pack = $batch?->packingOrder;
        $ship = $pack?->shipment;
        $inv = $ship?->deliveryInvoice;

        $source = self::PAYMENT_SOURCE[$po->source] ?? null;
        $variance = $inv?->loadMissing('items')->varianceItems();

        $steps = [
            $this->step('PO diajukan', $po->created_at, null, $source ? ucfirst($source).($po->parentPo ? ' dari '.$po->parentPo->po_no : '') : null),
            $this->step('Disetujui SPV Regional', $po->approved_at, $po->approvedBy?->name, null),
            $this->step('Mulai diproduksi', $batch?->started_at, $batch?->producedBy?->name, $reworks > 0 ? 'Produksi ulang ke-'.($reworks + 1).' (QC sebelumnya gagal)' : ($batch ? $batch->batch_no : null)),
            $this->step('Selesai diproduksi', $batch?->finished_at, null, $batch?->shortfall_reason ? 'Hasil di bawah rencana: '.(\App\Services\Scm\ProductionBatchService::SHORTFALL_REASONS[$batch->shortfall_reason] ?? $batch->shortfall_reason) : null),
            $this->step('Dikemas', $pack?->packed_at, $pack?->packedBy?->name, $pack?->shortfall_reason ? 'Dikemas kurang: '.(\App\Services\Scm\PackingOrderService::SHORTFALL_REASONS[$pack->shortfall_reason] ?? $pack->shortfall_reason) : ($pack?->repack_count ? 'Kemas ulang '.$pack->repack_count.'×' : null)),
            $pack && $pack->status === 'qc_gagal'
                ? $this->step('QC gagal', $pack->qc_failed_at, $pack->qcBy?->name, \App\Services\Scm\PackingOrderService::QC_FAIL_REASONS[$pack->qc_fail_reason] ?? $pack->qc_fail_reason, 'current')
                : $this->step('QC lolos', $pack?->qc_passed_at, $pack?->qcBy?->name, null),
            $this->step('Dikirim', $ship?->shipped_at, $ship?->shippedBy?->name, $ship?->vendor_logistik),
            $this->step('Tiba di outlet', $ship?->delivered_at, null, null),
            $this->step('Diterima outlet (konfirmasi kasir)', $inv?->created_at, null, $inv ? $this->receiptNote($inv, $variance) : null),
            $this->step(
                'Divalidasi',
                $inv?->status === 'disetujui' ? $inv->approved_at : null,
                $inv?->validation === 'otomatis' ? ($variance && $variance->isNotEmpty() ? 'Otomatis (kelebihan dicatat)' : 'Otomatis (tanpa selisih)') : $inv?->approvedBy?->name,
                $inv?->responsible ? 'Penanggung selisih: '.DeliveryInvoiceService::RESPONSIBLE[$inv->responsible] : ($inv?->status === 'cek_ulang' ? 'Menunggu cek ulang kasir' : null),
            ),
        ];

        // Penanda posisi: tahap pertama yang belum selesai = sedang berjalan, sisanya belum (kecuali sudah ditetapkan).
        $currentSet = false;

        foreach ($steps as &$s) {
            if ($s['state'] === 'current') {
                $currentSet = true;
            } elseif ($s['at'] === null) {
                $s['state'] = $currentSet ? 'pending' : 'current';
                $currentSet = true;
            }
        }

        return $steps;
    }

    /** Baris siap tampil (teks) untuk infolist. */
    public function rows(?PurchaseOrder $po): array
    {
        if (! $po) {
            return [];
        }

        return collect($this->steps($po))->map(fn ($s) => [
            'label' => $s['label'],
            'state' => ['done' => 'Selesai', 'current' => 'Sedang berjalan', 'pending' => 'Belum'][$s['state']],
            'at' => $s['at']?->translatedFormat('d M Y H:i') ?? '—',
            'detail' => collect([$s['by'], $s['note']])->filter()->implode(' · ') ?: '—',
        ])->all();
    }

    /** Komponen infolist siap pakai (daftar ringkas, satu baris per tahap); `$resolvePo` mengubah record halaman menjadi PO-nya. */
    public static function entry(\Closure $resolvePo): ViewEntry
    {
        return ViewEntry::make('timeline')
            ->label('Lini masa PO')
            ->view('filament.infolists.po-timeline')
            ->state(fn ($record) => app(self::class)->rows($resolvePo($record)))
            ->columnSpanFull();
    }

    private function receiptNote($inv, $variance): string
    {
        if (! $inv->shipment_id) {
            return 'Input manual (tanpa acuan pengiriman)';
        }

        if (! $variance || $variance->isEmpty()) {
            return 'Jumlah sesuai kiriman';
        }

        $short = $variance->filter(fn ($i) => $i->variance() < 0)->count();
        $excess = $variance->filter(fn ($i) => $i->variance() > 0)->count();

        return collect([$short ? "Kurang {$short} bahan" : null, $excess ? "Lebih {$excess} bahan (diterima, dicatat)" : null])->filter()->implode(' · ');
    }

    private function step(string $label, ?Carbon $at, ?string $by, ?string $note, ?string $forceState = null): array
    {
        return ['label' => $label, 'at' => $at, 'by' => $by, 'note' => $note, 'state' => $forceState ?? ($at ? 'done' : 'pending')];
    }
}
