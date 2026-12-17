<?php

namespace App\Filament\Widgets;

use App\Filament\Support\CompanyRoleAccess;
use App\Filament\Support\Idr;
use App\Filament\Support\StatCardsWidget;
use App\Services\Dsh\ScmInsightsService;
use Illuminate\Support\Facades\Auth;

/** Dasbor SPV Regional — approval menunggu & penjualan outlet di region-nya. */
class RegionApprovalWidget extends StatCardsWidget
{
    protected static ?int $sort = 1;

    public static function canView(): bool
    {
        return CompanyRoleAccess::check(['spv_regional']);
    }

    public function cards(): array
    {
        $q = app(ScmInsightsService::class)->regionApproval(Auth::user());
        $po = \App\Filament\Resources\PurchaseOrders\PurchaseOrderResource::getUrl('index');
        $retur = \App\Filament\Resources\ReturnRequests\ReturnRequestResource::getUrl('index');

        return [
            ['label' => 'Order Bahan Menunggu', 'value' => $q['poMenunggu'], 'description' => 'Perlu disetujui atau ditolak', 'icon' => 'clipboard-document-check', 'url' => $po.'?filters[perlu_tindakan][isActive]=true', 'accent' => $q['poMenunggu'] > 0 ? 'warning' : 'gray'],
            ['label' => 'Retur Menunggu', 'value' => $q['returMenunggu'], 'description' => 'Pengajuan retur dari outlet', 'icon' => 'arrow-uturn-left', 'url' => $retur.'?filters[perlu_tindakan][isActive]=true', 'accent' => $q['returMenunggu'] > 0 ? 'warning' : 'gray'],
            ['label' => 'Pembatalan Menunggu', 'value' => $q['pembatalanMenunggu'], 'description' => 'Diproses di kasir outlet (hanya info)', 'icon' => 'x-circle', 'accent' => $q['pembatalanMenunggu'] > 0 ? 'warning' : 'gray'],
            ['label' => 'Setoran Menunggu Diambil', 'value' => $q['setoranMenunggu'], 'description' => 'Shift ditutup, kas diambil di outlet (hanya info)', 'icon' => 'banknotes', 'accent' => $q['setoranMenunggu'] > 0 ? 'warning' : 'gray'],
            ['label' => 'Penjualan Hari Ini', 'value' => Idr::format($q['penjualanHariIni']), 'description' => $q['transaksiHariIni'].' transaksi di '.$q['jumlahOutlet'].' outlet region Anda', 'icon' => 'currency-dollar', 'url' => \App\Filament\Pages\LaporanRegion::getUrl(), 'accent' => 'primary'],
        ];
    }
}
