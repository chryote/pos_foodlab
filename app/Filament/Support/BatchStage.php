<?php

namespace App\Filament\Support;

use App\Models\ProductionBatch;

/** Posisi sebuah batch di rantai produksi → packing → QC → kirim → diterima. */
class BatchStage
{
    /** @return array{0: string, 1: string} [label, warna Filament] */
    public static function of(ProductionBatch $batch): array
    {
        return match ($batch->status) {
            'diproses' => ['Sedang diproduksi', 'warning'],
            'dibatalkan' => [str_starts_with((string) $batch->cancel_reason, 'dilepas_') ? 'Dilepas (PO kembali ke Order Masuk)' : 'Dibatalkan', 'gray'],
            'dimusnahkan' => ['Dimusnahkan (QC gagal)', 'danger'],
            default => self::afterProduction($batch),
        };
    }

    /** @return array{0: string, 1: string} */
    private static function afterProduction(ProductionBatch $batch): array
    {
        if ($batch->kind === 'stok') {
            return ['Masuk stok gudang', 'success'];
        }

        $po = $batch->purchaseOrder;
        $packing = $batch->packingOrder;

        if ($po?->status === 'diterima') {
            return ['Diterima & divalidasi Pusat', 'success'];
        }

        if ($po?->status === 'diterima_outlet') {
            return ['Diterima outlet, menunggu validasi Pusat', 'warning'];
        }

        if ($po?->status === 'tiba') {
            return ['Tiba di outlet', 'warning'];
        }

        if ($po?->status === 'dikirim') {
            return ['Dalam pengiriman', 'info'];
        }

        return match ($packing?->status) {
            null, 'menunggu' => ['Menunggu dikemas', 'gray'],
            'dikemas' => ['Menunggu QC', 'warning'],
            'qc_gagal' => ['QC gagal — karantina', 'danger'],
            'qc_lolos', 'handover_pengiriman' => ['Lolos QC, siap dikirim', 'success'],
            default => ['—', 'gray'],
        };
    }

    /** Durasi produksi (mulai → selesai) dalam teks singkat; null bila belum selesai. */
    public static function duration(ProductionBatch $batch): ?string
    {
        if (! $batch->finished_at) {
            return null;
        }

        $minutes = (int) $batch->started_at->diffInMinutes($batch->finished_at);

        if ($minutes >= 1440) {
            return floor($minutes / 1440).' hari '.floor(($minutes % 1440) / 60).' jam';
        }

        return $minutes >= 60 ? floor($minutes / 60).' jam '.($minutes % 60).' mnt' : $minutes.' mnt';
    }

    /** Persentase hasil terhadap rencana (jumlah semua item); null bila rencana tak tercatat. */
    public static function yieldPercent(ProductionBatch $batch): ?int
    {
        $plan = (float) $batch->items->sum('qty_rencana');

        return $plan > 0 ? (int) round((float) $batch->items->sum('qty_dihasilkan') / $plan * 100) : null;
    }
}
