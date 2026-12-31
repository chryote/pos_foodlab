<?php

namespace App\Support;

use App\Filament\Pages\LaporanKeuangan;
use App\Filament\Pages\LaporanProduksi;
use App\Filament\Resources\DeliveryInvoices\DeliveryInvoiceResource;
use App\Filament\Resources\PackingOrders\PackingOrderResource;
use App\Filament\Resources\ProductionBatches\ProductionBatchResource;
use App\Filament\Resources\ReturnRequests\ReturnRequestResource;
use App\Filament\Resources\Shipments\ShipmentResource;
use App\Filament\Resources\WarehouseStocks\WarehouseStockResource;
use App\Filament\Support\AdminPusatAccess;
use App\Filament\Support\CompanyRoleAccess;
use App\Models\DeliveryInvoice;
use App\Models\OutletRestockOrder;
use App\Models\PackingOrder;
use App\Models\Payslip;
use App\Models\ProductionBatch;
use App\Models\ReturnRequest;
use App\Models\Shipment;
use App\Models\WarehouseStockMovement;
use App\Services\Pdf\DocumentPdf;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Satu-satunya pintu dokumen PDF: daftar dokumen, aturan akses, dan cara membuatnya. Dipakai dua jalur:
 *  - Unduh : aksi Livewire (`render($doc, ..., inline: false)`) → file tersimpan.
 *  - Cetak : rute bertanda tangan `filament.admin.dokumen` (di dalam panel, jadi login & middleware panel berlaku)
 *            → PDF dibuka di tab baru (`inline: true`), viewer browser punya tombol cetak.
 * Hak akses tiap dokumen mengikuti Resource/Halaman asalnya (`canView` / `canAccess`) dan DIPERIKSA ULANG di rute cetak.
 */
class Documents
{
    /** @var array<string, array{model: ?class-string<Model>, label: string}> */
    private const DOCS = [
        'payslip' => ['model' => Payslip::class, 'label' => 'Slip gaji'],
        'delivery_invoice' => ['model' => DeliveryInvoice::class, 'label' => 'Invoice pengiriman'],
        'financial_report' => ['model' => null, 'label' => 'Laporan keuangan'],
        'production_report' => ['model' => null, 'label' => 'Laporan produksi'],
        'production_order' => ['model' => ProductionBatch::class, 'label' => 'Surat perintah produksi'],
        'lot_labels' => ['model' => ProductionBatch::class, 'label' => 'Label lot'],
        'packing_list' => ['model' => PackingOrder::class, 'label' => 'Packing list'],
        'pick_list' => ['model' => PackingOrder::class, 'label' => 'Daftar ambil'],
        'package_labels' => ['model' => PackingOrder::class, 'label' => 'Label paket'],
        'packing_destruction' => ['model' => PackingOrder::class, 'label' => 'BA pemusnahan paket'],
        'lot_discard' => ['model' => WarehouseStockMovement::class, 'label' => 'BA pembuangan lot'],
        'delivery_note' => ['model' => Shipment::class, 'label' => 'Surat jalan'],
        'return_note' => ['model' => ReturnRequest::class, 'label' => 'Nota retur'],
        'outlet_restock' => ['model' => OutletRestockOrder::class, 'label' => 'Order dan invoice re-stok outlet'],
    ];

    public static function exists(string $doc): bool
    {
        return isset(self::DOCS[$doc]);
    }

    /** Alamat rute cetak bertanda tangan (tidak kedaluwarsa; tetap butuh login + hak akses saat dibuka). */
    public static function printUrl(string $doc, ?Model $record = null, array $params = []): string
    {
        return URL::signedRoute('filament.admin.dokumen', array_filter(['doc' => $doc, 'id' => $record?->getKey()] + $params, fn ($v) => $v !== null));
    }

    public static function find(string $doc, mixed $id): ?Model
    {
        $model = self::DOCS[$doc]['model'] ?? null;

        return $model && $id ? $model::find($id) : null;
    }

    public static function authorize(string $doc, ?Model $record): bool
    {
        return match ($doc) {
            'payslip' => $record !== null && AdminPusatAccess::check(),
            'delivery_invoice' => $record && DeliveryInvoiceResource::canView($record),
            'financial_report' => LaporanKeuangan::canAccess(),
            'production_report' => LaporanProduksi::canAccess(),
            'production_order', 'lot_labels' => $record && ProductionBatchResource::canView($record),
            'packing_list', 'pick_list', 'package_labels', 'packing_destruction' => $record && PackingOrderResource::canView($record),
            'lot_discard' => $record !== null && WarehouseStockResource::canViewAny(),
            'delivery_note' => $record && ShipmentResource::canView($record),
            'return_note' => $record && ReturnRequestResource::canView($record),
            'outlet_restock' => CompanyRoleAccess::management(),
            default => false,
        };
    }

    public static function render(string $doc, ?Model $record, array $params = [], bool $inline = false): StreamedResponse
    {
        $pdf = app(DocumentPdf::class);
        $pdf = $inline ? $pdf->inline() : $pdf;

        return match ($doc) {
            'payslip' => $pdf->payslip($record),
            'delivery_invoice' => $pdf->deliveryInvoice($record),
            'financial_report' => $pdf->financialReport(self::period($params['period'] ?? null)),
            'production_report' => $pdf->productionReport(self::date($params['from'] ?? null), self::date($params['to'] ?? null)),
            'production_order' => $pdf->productionOrder($record),
            'lot_labels' => $pdf->lotLabels($record, (int) ($params['copies'] ?? 6)),
            'packing_list' => $pdf->packingList($record),
            'pick_list' => $pdf->pickList($record),
            'package_labels' => $pdf->packageLabels($record, (int) ($params['boxes'] ?? 1)),
            'packing_destruction' => $pdf->packingDestruction($record),
            'lot_discard' => $pdf->lotDiscard($record),
            'delivery_note' => $pdf->deliveryNote($record),
            'return_note' => $pdf->returnNote($record),
            'outlet_restock' => $pdf->outletRestockOrder(
                $record instanceof OutletRestockOrder ? $record : null,
                (int) ($params['outlet_id'] ?? 0),
                (string) ($params['invoice_code'] ?? ''),
            ),
        };
    }

    private static function period(?string $value): string
    {
        abort_unless($value && preg_match('/^\d{4}-\d{2}$/', $value), 422, 'Periode tidak valid.');

        return $value;
    }

    private static function date(?string $value): Carbon
    {
        abort_unless($value && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value), 422, 'Tanggal tidak valid.');

        return Carbon::parse($value);
    }
}
