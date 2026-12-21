<?php

namespace App\Filament\Pages;

use App\Filament\Support\CompanyRoleAccess;
use App\Models\DeliveryInvoice;
use App\Models\Ingredient;
use App\Models\OutletStockLot;
use App\Models\PackingOrder;
use App\Models\ProductionBatch;
use App\Models\PurchaseOrder;
use App\Models\ReceivingClaim;
use App\Models\ReturnRequest;
use App\Models\Shipment;
use App\Models\WarehouseStockLot;
use App\Services\Dsh\ProductionReportService;
use App\Services\Dsh\ScmInsightsService;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;

/** Pantau SCM (Fase 3E): ringkasan rantai pasok untuk Admin Pusat / Manajer / Owner. Read-only, tanpa aksi. */
class PantauScm extends Page
{
    protected string $view = 'filament.pages.pantau-scm';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedEye;

    protected static ?string $navigationLabel = 'Ringkasan Rantai Pasok';

    protected static ?string $title = 'Ringkasan Rantai Pasok';

    protected static ?string $slug = 'pantau-scm';

    protected static ?int $navigationSort = -2;

    public static function getNavigationGroup(): ?string
    {
        return 'Pantau SCM';
    }

    public static function canAccess(): bool
    {
        return CompanyRoleAccess::management();
    }

    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    /** @return list<array{label:string, count:int, oldest:?int, slaDays:?int, late:bool}> */
    public function getPipeline(): array
    {
        $row = function (string $label, $query, string $col, ?int $sla = null) {
            $count = (clone $query)->count();
            $oldest = (clone $query)->min($col);
            $age = $oldest ? (int) Carbon::parse($oldest)->diffInDays(now()) : null;

            return ['label' => $label, 'count' => $count, 'oldest' => $count ? $age : null, 'slaDays' => $sla, 'late' => $sla !== null && $age !== null && $count > 0 && $age > $sla];
        };

        return [
            $row('PO menunggu persetujuan SPV Regional', PurchaseOrder::where('status', 'menunggu_approval_spv'), 'created_at', 1),
            $row('PO disetujui, belum diproduksi', PurchaseOrder::where('status', 'disetujui_spv'), 'approved_at', 1),
            $row('Sedang diproduksi', ProductionBatch::where('status', 'diproses'), 'started_at', 2),
            $row('Menunggu / sedang dikemas', PackingOrder::whereIn('status', ['menunggu', 'dikemas']), 'created_at', 1),
            $row('QC gagal (menunggu keputusan)', PackingOrder::whereIn('status', ['qc_gagal']), 'qc_failed_at', 1),
            $row('Lolos QC, menunggu dikirim', PackingOrder::where('status', 'qc_lolos')->whereDoesntHave('shipment'), 'qc_passed_at', 1),
            $row('Dalam perjalanan', Shipment::where('status', 'dalam_perjalanan'), 'shipped_at', 4),
            $row('Tiba di outlet, menunggu konfirmasi kasir', Shipment::where('status', 'terkirim')->whereDoesntHave('deliveryInvoice'), 'delivered_at', 1),
            $row('Diterima outlet, menunggu validasi Pusat (ada selisih)', DeliveryInvoice::where('status', 'menunggu_approval'), 'created_at', 1),
            $row('Penerimaan dengan kelebihan barang, 7 hari terakhir (info, sudah diterima)', DeliveryInvoice::whereNotNull('shipment_id')->where('created_at', '>=', now()->subDays(7))->whereHas('items', fn ($q) => $q->whereColumn('qty_real', '>', 'qty_kirim')), 'created_at'),
            $row('Tagihan selisih belum diselesaikan', ReceivingClaim::where('status', 'ditagihkan'), 'created_at', 7),
            $row('Menunggu cek ulang kasir', DeliveryInvoice::where('status', 'cek_ulang'), 'recheck_at', 1),
            $row('Retur belum selesai', ReturnRequest::whereIn('status', ['diajukan', 'disetujui_spv', 'diambil_pengiriman']), 'created_at', 3),
        ];
    }

    /** @return array<string, mixed> */
    public function getStock(): array
    {
        $gudang = app(ScmInsightsService::class)->warehouseStock();
        $soon = now()->addDays((int) config('tasks.expiry_warning_days'))->toDateString();
        $outletSoon = now()->addDays((int) config('tasks.outlet_expiry_warning_days'))->toDateString();

        $wh = WarehouseStockLot::where('qty_remaining', '>', 0)->whereNotNull('expiry_date');
        $ou = OutletStockLot::where('qty_remaining', '>', 0)->whereNotNull('expiry_date');

        return [
            'kosong' => collect($gudang)->where('status', 'kosong')->count(),
            'menipis' => collect($gudang)->where('status', 'menipis')->count(),
            'gudangLewat' => (clone $wh)->where('expiry_date', '<', now()->toDateString())->count(),
            'gudangSegera' => (clone $wh)->whereBetween('expiry_date', [now()->toDateString(), $soon])->count(),
            'outletLewat' => (clone $ou)->where('expiry_date', '<', now()->toDateString())->count(),
            'outletSegera' => (clone $ou)->whereBetween('expiry_date', [now()->toDateString(), $outletSoon])->count(),
            'bermasalah' => collect($gudang)->whereIn('status', ['kosong', 'menipis'])->values()->all(),
            'outletLots' => OutletStockLot::with(['outlet', 'ingredient'])->where('qty_remaining', '>', 0)->whereNotNull('expiry_date')
                ->where('expiry_date', '<=', $outletSoon)->orderBy('expiry_date')->limit(15)->get(),
        ];
    }

    /** @return array<string, mixed> */
    public function getQuality(): array
    {
        return app(ProductionReportService::class)->build(now()->subDays(29)->startOfDay(), now()->endOfDay())['kpi'];
    }

    public function formatRupiah(float $v): string
    {
        return 'Rp'.number_format($v, 0, ',', '.');
    }

    public function ingredientCount(): int
    {
        return Ingredient::count();
    }
}
