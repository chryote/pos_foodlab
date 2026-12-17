<?php

namespace App\Filament\Widgets;

use App\Filament\Support\CompanyRoleAccess;
use App\Filament\Support\StatCardsWidget;
use App\Services\Dsh\ScmInsightsService;

/** Dasbor SPV Packing — antrian kemas & QC. */
class PackingQueueWidget extends StatCardsWidget
{
    protected static ?int $sort = 1;

    public static function canView(): bool
    {
        return CompanyRoleAccess::check(['spv_packing']);
    }

    public function cards(): array
    {
        $q = app(ScmInsightsService::class)->packingQueue();
        $list = \App\Filament\Resources\PackingOrders\PackingOrderResource::getUrl('index');
        $by = fn (string $status) => $list.'?filters[status][value]='.$status;

        return [
            ['label' => 'Menunggu Dikemas', 'value' => $q['menungguKemas'], 'description' => 'Paket dari batch yang sudah selesai, belum dikemas', 'icon' => 'archive-box', 'url' => $by('menunggu'), 'accent' => $q['menungguKemas'] > 0 ? 'warning' : 'gray'],
            ['label' => 'Menunggu QC', 'value' => $q['menungguQc'], 'description' => 'Sudah dikemas, belum diperiksa', 'icon' => 'clipboard-document-check', 'url' => $by('dikemas'), 'accent' => $q['menungguQc'] > 0 ? 'primary' : 'gray'],
            ['label' => 'QC Gagal', 'value' => $q['qcGagal'], 'description' => 'Perlu ditindaklanjuti', 'icon' => 'exclamation-triangle', 'url' => $by('qc_gagal'), 'accent' => $q['qcGagal'] > 0 ? 'danger' : 'gray'],
            ['label' => 'Menunggu Diambil Pengiriman', 'value' => $q['siapSerah'], 'description' => 'Lolos QC, belum diambil PT Pengiriman', 'icon' => 'check-circle', 'url' => $list.'?filters[menunggu_diambil][isActive]=true', 'accent' => $q['siapSerah'] > 0 ? 'success' : 'gray'],
            ['label' => 'Sudah Diserahkan (7 hari)', 'value' => $q['diserahkan7'], 'description' => 'Sudah diambil PT Pengiriman', 'icon' => 'truck', 'url' => $list.'?filters[diserahkan_7_hari][isActive]=true', 'accent' => 'gray'],
        ];
    }
}
