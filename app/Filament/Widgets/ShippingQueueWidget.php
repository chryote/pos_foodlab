<?php

namespace App\Filament\Widgets;

use App\Filament\Support\CompanyRoleAccess;
use App\Filament\Support\StatCardsWidget;
use App\Services\Dsh\ScmInsightsService;

/** Dasbor SPV Pengiriman — antrian kirim, perjalanan, dan retur ambil. */
class ShippingQueueWidget extends StatCardsWidget
{
    protected static ?int $sort = 1;

    public static function canView(): bool
    {
        return CompanyRoleAccess::check(['spv_pengiriman']);
    }

    public function cards(): array
    {
        $q = app(ScmInsightsService::class)->shippingQueue();
        $list = \App\Filament\Resources\Shipments\ShipmentResource::getUrl('index');

        return [
            ['label' => 'Siap Dikirim', 'value' => $q['siapKirim'], 'description' => 'Lolos QC, belum diambil dari Packing', 'icon' => 'archive-box', 'url' => $list, 'accent' => $q['siapKirim'] > 0 ? 'warning' : 'gray'],
            ['label' => 'Dalam Perjalanan', 'value' => $q['dalamPerjalanan'], 'description' => 'Menuju outlet', 'icon' => 'truck', 'url' => $list.'?filters[perlu_tindakan][isActive]=true', 'accent' => 'primary'],
            ['label' => 'Menunggu Invoice Outlet', 'value' => $q['menungguInvoice'], 'description' => 'Tiba, outlet belum konfirmasi', 'icon' => 'clock', 'url' => $list.'?filters[menunggu_invoice][isActive]=true', 'accent' => $q['menungguInvoice'] > 0 ? 'warning' : 'gray'],
            ['label' => 'Retur Menunggu Diambil', 'value' => $q['returPickup'], 'description' => 'Kelebihan stok, disetujui SPV', 'icon' => 'arrow-uturn-left', 'url' => \App\Filament\Resources\ReturnRequests\ReturnRequestResource::getUrl('index'), 'accent' => $q['returPickup'] > 0 ? 'danger' : 'gray'],
        ];
    }
}
