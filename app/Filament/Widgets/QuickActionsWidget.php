<?php

namespace App\Filament\Widgets;

use App\Filament\Pages\LaporanKeuangan;
use App\Filament\Pages\LaporanRegion;
use App\Filament\Pages\PantauScm;
use App\Filament\Resources\CancellationRequests\CancellationRequestResource;
use App\Filament\Resources\CashHandovers\CashHandoverResource;
use App\Filament\Resources\DeliveryInvoices\DeliveryInvoiceResource;
use App\Filament\Resources\Feedbacks\FeedbackResource;
use App\Filament\Resources\PackingOrders\PackingOrderResource;
use App\Filament\Resources\ProductionBatches\ProductionBatchResource;
use App\Filament\Resources\ProductionOrders\ProductionOrderResource;
use App\Filament\Resources\PurchaseOrders\PurchaseOrderResource;
use App\Filament\Resources\ReturnRequests\ReturnRequestResource;
use App\Filament\Resources\Shipments\ShipmentResource;
use App\Filament\Resources\StockCorrectionRequests\StockCorrectionRequestResource;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Resources\WarehouseStocks\WarehouseStockResource;
use App\Filament\Support\CompanyRoleAccess;
use Filament\Widgets\Widget;
use Illuminate\Support\Facades\Auth;

/** Pintasan ke pekerjaan yang paling sering dilakukan, sesuai role — di paling atas dasbor. */
class QuickActionsWidget extends Widget
{
    protected string $view = 'filament.widgets.quick-actions-widget';

    protected int|string|array $columnSpan = 'full';

    protected static ?int $sort = -10;

    public static function canView(): bool
    {
        return CompanyRoleAccess::check(['admin_pusat', 'manajer_holding', 'owner', 'spv_produksi', 'spv_packing', 'spv_pengiriman']);
    }

    /** @return list<array{label:string, hint:string, icon:string, url:string}> */
    public function getActions(): array
    {
        $roles = Auth::user()->companyRoles()->where('is_active', true)->pluck('role')->all();
        $actions = [];

        $add = function (string $label, string $hint, string $icon, string $url) use (&$actions) {
            $actions[$url] = compact('label', 'hint', 'icon', 'url');
        };

        foreach ($roles as $role) {
            match ($role) {
                'admin_pusat' => [
                    $add('Akun Pengguna', 'Buat akun, ubah peran, reset password', 'key', UserResource::getUrl('index')),
                    $add('Setoran Kas', 'Konfirmasi setoran lunas', 'banknotes', CashHandoverResource::getUrl('index')),
                    $add('Order Bahan', 'Setujui atau tolak order outlet', 'clipboard-document-check', PurchaseOrderResource::getUrl('index')),
                    $add('Retur', 'Tinjau pengajuan retur outlet', 'arrow-uturn-left', ReturnRequestResource::getUrl('index')),
                    $add('Invoice Pengiriman', 'Validasi penerimaan yang ada selisih', 'document-text', DeliveryInvoiceResource::getUrl('index')),
                    $add('Pembatalan Pesanan', 'Setujui atau tolak pembatalan pesanan POS', 'x-circle', CancellationRequestResource::getUrl('index')),
                    $add('Masukan Pengguna', 'Tinjau temuan dan ide dari pengguna', 'chat-bubble-left-ellipsis', FeedbackResource::getUrl('index')),
                ],
                'manajer_holding' => [
                    $add('Persetujuan Koreksi Stok', 'Setujui atau tolak koreksi stok admin', 'adjustments-horizontal', StockCorrectionRequestResource::getUrl('index')),
                    $add('Akun Pengguna', 'Buat akun, ubah peran, reset password', 'key', UserResource::getUrl('index')),
                    $add('Setoran Kas', 'Konfirmasi setoran lunas', 'banknotes', CashHandoverResource::getUrl('index')),
                    $add('Order Bahan', 'Setujui atau tolak order outlet', 'clipboard-document-check', PurchaseOrderResource::getUrl('index')),
                    $add('Retur', 'Tinjau pengajuan retur outlet', 'arrow-uturn-left', ReturnRequestResource::getUrl('index')),
                    $add('Invoice Pengiriman', 'Validasi penerimaan yang ada selisih', 'document-text', DeliveryInvoiceResource::getUrl('index')),
                    $add('Pembatalan Pesanan', 'Setujui atau tolak pembatalan pesanan POS', 'x-circle', CancellationRequestResource::getUrl('index')),
                    $add('Masukan Pengguna', 'Tinjau temuan dan ide dari pengguna', 'chat-bubble-left-ellipsis', FeedbackResource::getUrl('index')),
                ],
                'owner' => [
                    $add('Laporan Keuangan', 'Konsolidasi seluruh PT', 'document-chart-bar', LaporanKeuangan::getUrl()),
                    $add('Ringkasan Rantai Pasok', 'Antrean tiap tahap dan umur tertua', 'eye', PantauScm::getUrl()),
                    $add('Laporan Region', 'Penjualan, kas, dan antrean per outlet', 'chart-bar', LaporanRegion::getUrl()),
                ],
                'spv_produksi' => [
                    $add('Order Masuk', 'Mulai produksi dari PO yang disetujui', 'inbox-arrow-down', ProductionOrderResource::getUrl('index')),
                    $add('Batch Produksi', 'Selesaikan atau batalkan batch berjalan', 'building-office-2', ProductionBatchResource::getUrl('index')),
                    $add('Stok Gudang', 'Cek stok dan lakukan koreksi', 'cube', WarehouseStockResource::getUrl('index')),
                ],
                'spv_packing' => [
                    $add('Packing & QC', 'Kemas batch dan periksa kualitas', 'archive-box', PackingOrderResource::getUrl('index')),
                ],
                'spv_pengiriman' => [
                    $add('Pengiriman', 'Kirim paket dan konfirmasi tiba', 'truck', ShipmentResource::getUrl('index')),
                    $add('Retur', 'Ambil retur kelebihan stok', 'arrow-uturn-left', ReturnRequestResource::getUrl('index')),
                ],
                default => null,
            };
        }

        return array_values($actions);
    }
}
