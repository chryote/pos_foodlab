<?php

namespace App\Filament\Widgets;

use App\Filament\Support\CompanyRoleAccess;
use App\Filament\Support\StatCardsWidget;
use App\Services\Dsh\ScmInsightsService;

/** Dasbor SPV Produksi — antrian kerja produksi. */
class ProductionQueueWidget extends StatCardsWidget
{
    protected static ?int $sort = 1;

    public static function canView(): bool
    {
        return CompanyRoleAccess::check(['spv_produksi']);
    }

    public function cards(): array
    {
        $q = app(ScmInsightsService::class)->productionQueue();

        return [
            ['label' => 'Order Masuk', 'value' => $q['siapProduksi'], 'description' => match (true) {
                $q['gantiRetur'] > 0 && $q['produksiUlang'] > 0 => $q['produksiUlang'].' produksi ulang, '.$q['gantiRetur'].' prioritas',
                $q['produksiUlang'] > 0 => $q['produksiUlang'].' di antaranya produksi ulang (QC gagal)',
                $q['gantiRetur'] > 0 => $q['gantiRetur'].' di antaranya prioritas (ganti retur / susulan)',
                default => 'Disetujui SPV Regional, belum dimulai',
            }, 'icon' => 'clipboard-document-check', 'accent' => $q['siapProduksi'] > 0 ? 'warning' : 'gray'],
            ['label' => 'Batch Diproses', 'value' => $q['diproses'], 'description' => 'Sedang berjalan, menunggu diselesaikan', 'icon' => 'building-office-2', 'accent' => 'primary'],
            ['label' => 'Batch Selesai (7 hari)', 'value' => $q['selesai7d'], 'description' => 'Produksi selesai seminggu terakhir', 'icon' => 'check-circle', 'accent' => 'success'],
            ['label' => 'Retur Perlu Diproses', 'value' => $q['returRusak'], 'description' => 'Barang rusak menunggu keputusan, kelebihan stok menunggu pemeriksaan', 'icon' => 'arrow-uturn-left', 'accent' => $q['returRusak'] > 0 ? 'danger' : 'gray'],
        ];
    }
}
