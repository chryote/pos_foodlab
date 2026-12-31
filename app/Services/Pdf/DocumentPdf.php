<?php

namespace App\Services\Pdf;

use App\Models\DeliveryInvoice;
use App\Models\Ingredient;
use App\Models\Outlet;
use App\Models\OutletRestockOrder;
use App\Models\PackingOrder;
use App\Models\Payslip;
use App\Models\ProductionBatch;
use App\Models\ReturnRequest;
use App\Models\Shipment;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\WarehouseStockLot;
use App\Models\WarehouseStockMovement;
use App\Services\ActivityLogger;
use App\Services\Dsh\ProductionReportService;
use App\Services\Keu\KeuReportService;
use App\Services\Scm\PackingOrderService;
use App\Services\Scm\ProductionBatchService;
use App\Support\Qr;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Dokumen PDF yang dicetak dari panel: slip gaji, invoice pengiriman (surat
 * jalan), dan laporan keuangan. Tiap unduhan dicatat di log aktivitas.
 * Hak akses MENGIKUTI tempat tombolnya berada (resource/halaman yang sudah
 * dibatasi per role) — class ini tidak memeriksa ulang.
 */
class DocumentPdf
{
    /** true = dibuka di browser (tab baru, untuk dicetak); false = diunduh sebagai file. */
    private bool $inline = false;

    public function inline(): static
    {
        $clone = clone $this;
        $clone->inline = true;

        return $clone;
    }

    public function payslip(Payslip $payslip): StreamedResponse
    {
        $payslip->loadMissing('employee.user', 'employee.company', 'payrollPeriod');
        $period = Carbon::parse($payslip->payrollPeriod->period_month);

        ActivityLogger::log('export.pdf', 'Mengunduh slip gaji '.$payslip->employee->user->name.' ('.$period->translatedFormat('F Y').')', $payslip);

        return $this->stream('pdf.payslip', [
            'payslip' => $payslip,
            'employee' => $payslip->employee,
            'period' => $period,
            'status' => $payslip->payrollPeriod->isLocked() ? 'final' : 'draft',
        ], 'slip-gaji-'.Str::slug($payslip->employee->user->name).'-'.$period->format('Y-m').'.pdf');
    }

    public function deliveryInvoice(DeliveryInvoice $invoice): StreamedResponse
    {
        $invoice->loadMissing('outlet', 'items.ingredient', 'shipment.packingOrder.productionBatch.purchaseOrder', 'shipment.packingOrder.items.lots');

        ActivityLogger::log('export.pdf', "Mengunduh invoice pengiriman {$invoice->invoice_no}", $invoice);

        return $this->stream('pdf.delivery-invoice', [
            'invoice' => $invoice,
            'approver' => $invoice->approved_by ? User::find($invoice->approved_by) : null,
            'poNo' => $invoice->shipment?->packingOrder?->productionBatch?->purchaseOrder?->po_no,
            // Kedaluwarsa terdekat per bahan dari lot yang dikemas (FEFO) — kosong bila invoice tanpa pengiriman SCM.
            'expiry' => $invoice->shipment?->packingOrder?->items
                ->mapWithKeys(fn ($i) => [$i->ingredient_id => $i->earliestExpiry()])->filter()->all() ?? [],
        ], 'invoice-pengiriman-'.Str::slug($invoice->invoice_no).'.pdf');
    }

    public function outletRestockOrder(?OutletRestockOrder $order, int $outletId = 0, string $invoiceCode = ''): StreamedResponse
    {
        if ($order) {
            $order->loadMissing('outlet.company', 'items');
            $outlet = $order->outlet;
            $invoiceCode = $order->invoice_code;
            $issuedAt = $order->created_at;
            $items = $order->items->map(fn ($item): array => [
                'ingredient_code' => $item->ingredient_code,
                'ingredient_name' => $item->ingredient_name,
                'unit' => $item->unit,
                'qty' => (float) $item->qty,
                'unit_price' => (float) $item->unit_price,
                'total' => (float) $item->subtotal,
            ]);
        } else {
            abort_unless(preg_match('/^[A-Za-z0-9]{1,64}$/', $invoiceCode) === 1, 422, 'Kode invoice re-stok tidak valid.');

            $outlet = Outlet::query()->with('company')->findOrFail($outletId);
            $movements = StockMovement::query()
                ->where('outlet_id', $outlet->id)
                ->where('invoice_code', $invoiceCode)
                ->where('type', 'masuk_manual')
                ->with('ingredient')
                ->orderBy('id')
                ->get();

            abort_if($movements->isEmpty(), 404, 'Dokumen re-stok tidak ditemukan.');

            $issuedAt = $movements->first()->created_at;
            $items = $movements->map(fn (StockMovement $movement): array => [
                'ingredient_code' => $movement->ingredient?->code,
                'ingredient_name' => $movement->ingredient?->name ?? 'Bahan tidak ditemukan',
                'unit' => $movement->ingredient?->unit ?? '',
                'qty' => (float) $movement->qty,
                'unit_price' => (float) ($movement->unit_cost ?? 0),
                'total' => (float) ($movement->total_cost ?? 0),
            ]);
        }
        $total = (float) $items->sum('total');

        ActivityLogger::log('export.pdf', "Mencetak order dan invoice re-stok {$invoiceCode}", null, [
            'outlet' => $outlet->name,
            'invoice_code' => $invoiceCode,
        ]);

        return $this->stream('pdf.outlet-restock', [
            'outlet' => $outlet,
            'companyName' => $outlet->company?->name ?: config('app.name'),
            'invoiceCode' => $invoiceCode,
            'issuedAt' => $issuedAt,
            'items' => $items,
            'total' => $total,
        ], 'order-invoice-restok-'.Str::slug($outlet->name).'-'.Str::lower($invoiceCode).'.pdf');
    }

    public function financialReport(string $periodMonth): StreamedResponse
    {
        $report = app(KeuReportService::class)->buildConsolidated($periodMonth);
        $period = Carbon::parse($periodMonth)->startOfMonth();

        ActivityLogger::log('export.pdf', 'Mengunduh laporan keuangan '.$period->translatedFormat('F Y'), null, ['periode' => $period->format('Y-m')]);

        return $this->stream('pdf.financial-report', [
            'report' => $report,
            'period' => $period,
        ], 'laporan-keuangan-'.$period->format('Y-m').'.pdf', 'landscape');
    }

    /** Surat Perintah Produksi (lembar kerja) per batch. */
    public function productionOrder(ProductionBatch $batch): StreamedResponse
    {
        $batch->loadMissing('purchaseOrder.outlet', 'purchaseOrder.items.ingredient', 'producedBy');
        $planned = app(ProductionBatchService::class)->plannedQuantities($batch);
        $ingredients = Ingredient::whereIn('id', array_keys($planned))->get()->keyBy('id');

        ActivityLogger::log('export.pdf', "Mencetak Surat Perintah Produksi {$batch->batch_no}", $batch);

        return $this->stream('pdf.production-order', [
            'batch' => $batch,
            'rows' => collect($planned)->map(fn ($qty, $id) => ['ingredient' => $ingredients[$id], 'qty' => $qty])->values(),
        ], 'spp-'.Str::slug($batch->batch_no).'.pdf');
    }

    /** Label lot A4 (2 kolom): satu jenis label per bahan hasil batch, dicetak sebanyak `$copies` lembar per bahan. */
    public function lotLabels(ProductionBatch $batch, int $copies): StreamedResponse
    {
        $batch->loadMissing('items.ingredient');
        $copies = max(1, min(48, $copies));
        $labels = [];

        foreach ($batch->items as $item) {
            $qr = Qr::dataUri(implode('|', ['CBMS', 'LOT', $batch->batch_no, $item->ingredient->code ?? $item->ingredient_id, $item->expiry_date?->format('Y-m-d') ?? '-']));

            for ($i = 0; $i < $copies; $i++) {
                $labels[] = ['item' => $item, 'qr' => $qr];
            }
        }

        ActivityLogger::log('export.pdf', "Mencetak label lot {$batch->batch_no} ({$copies} per bahan)", $batch, ['salinan' => $copies]);

        return $this->stream('pdf.lot-labels', ['batch' => $batch, 'labels' => $labels], 'label-lot-'.Str::slug($batch->batch_no).'.pdf');
    }

    /** Packing list: isi paket per bahan dengan lot dan kedaluwarsa (FEFO). */
    public function packingList(PackingOrder $packing): StreamedResponse
    {
        $packing->loadMissing('productionBatch.purchaseOrder.outlet', 'productionBatch.purchaseOrder.items', 'productionBatch.items.ingredient', 'packedBy', 'qcBy', 'items.ingredient', 'items.lots.lot');

        ActivityLogger::log('export.pdf', 'Mencetak packing list '.$packing->productionBatch->batch_no, $packing);

        return $this->stream('pdf.packing-list', ['packing' => $packing], 'packing-list-'.Str::slug($packing->productionBatch->batch_no).'.pdf');
    }

    /** Daftar ambil: lot yang harus diambil (FEFO) sebelum paket dikemas. */
    public function pickList(PackingOrder $packing): StreamedResponse
    {
        $packing->loadMissing('productionBatch.purchaseOrder.outlet');

        ActivityLogger::log('export.pdf', 'Mencetak daftar ambil '.$packing->productionBatch->batch_no, $packing);

        return $this->stream('pdf.pick-list', [
            'packing' => $packing,
            'rows' => app(PackingOrderService::class)->pickList($packing),
        ], 'daftar-ambil-'.Str::slug($packing->productionBatch->batch_no).'.pdf');
    }

    /** Label kotak luar paket (satu per dus): outlet tujuan, PO, batch, nomor dus, catatan serah terima, QR. */
    public function packageLabels(PackingOrder $packing, int $boxes): StreamedResponse
    {
        $packing->loadMissing('productionBatch.purchaseOrder.outlet', 'items');
        $boxes = max(1, min(30, $boxes));
        $batch = $packing->productionBatch;
        $po = $batch->purchaseOrder;
        $qr = Qr::dataUri(implode('|', ['CBMS', 'PAKET', $packing->id, $batch->batch_no, $po?->po_no ?? '-']));
        $labels = [];

        for ($i = 1; $i <= $boxes; $i++) {
            $labels[] = ['no' => $i, 'qr' => $qr];
        }

        ActivityLogger::log('export.pdf', "Mencetak label paket {$batch->batch_no} ({$boxes} dus)", $packing, ['dus' => $boxes]);

        return $this->stream('pdf.package-labels', [
            'batch' => $batch, 'po' => $po, 'outlet' => $po?->outlet, 'labels' => $labels, 'boxes' => $boxes,
            'itemCount' => $packing->items->count(), 'note' => $packing->handover_note,
            'packedAt' => ($packing->packed_at ?? now())->translatedFormat('d M Y'),
        ], 'label-paket-'.Str::slug($batch->batch_no).'.pdf');
    }

    /** Surat jalan: bukti serah terima paket (Packing → kurir → outlet), dengan tanda tangan tiga pihak. */
    public function deliveryNote(Shipment $shipment): StreamedResponse
    {
        $shipment->loadMissing('outlet', 'shippedBy', 'packingOrder.productionBatch.purchaseOrder', 'packingOrder.packedBy', 'packingOrder.qcBy', 'packingOrder.items.ingredient', 'packingOrder.items.lots');
        $batch = $shipment->packingOrder->productionBatch;
        $qr = Qr::dataUri(implode('|', ['CBMS', 'KIRIM', $shipment->id, $batch->batch_no, $batch->purchaseOrder?->po_no ?? '-']));

        ActivityLogger::log('export.pdf', "Mencetak surat jalan {$batch->batch_no}", $shipment);

        return $this->stream('pdf.delivery-note', ['shipment' => $shipment, 'qr' => $qr], 'surat-jalan-'.Str::slug($batch->batch_no).'.pdf');
    }

    /** Berita acara pemusnahan paket QC gagal. */
    public function packingDestruction(PackingOrder $packing): StreamedResponse
    {
        $packing->loadMissing('productionBatch.purchaseOrder.outlet', 'items.ingredient', 'dispositionBy', 'qcBy');

        ActivityLogger::log('export.pdf', 'Mencetak berita acara pemusnahan '.$packing->productionBatch->batch_no, $packing);

        return $this->stream('pdf.destruction-report', [
            'kind' => 'paket',
            'packing' => $packing,
        ], 'ba-pemusnahan-'.Str::slug($packing->productionBatch->batch_no).'.pdf');
    }

    /** Berita acara pembuangan lot gudang (kedaluwarsa/rusak) — dari satu gerakan stok `buang`. */
    public function lotDiscard(WarehouseStockMovement $movement): StreamedResponse
    {
        $movement->loadMissing('ingredient', 'createdBy');
        $lot = WarehouseStockLot::find($movement->ref_id);

        ActivityLogger::log('export.pdf', 'Mencetak berita acara pembuangan lot '.($lot?->lot_no ?? '#'.$movement->ref_id), $movement);

        return $this->stream('pdf.destruction-report', [
            'kind' => 'lot',
            'movement' => $movement,
            'lot' => $lot,
        ], 'ba-pembuangan-lot-'.$movement->id.'.pdf');
    }

    /** Laporan Produksi periode pilihan. */
    public function productionReport(Carbon $from, Carbon $to): StreamedResponse
    {
        $report = app(ProductionReportService::class)->build($from, $to);

        ActivityLogger::log('export.pdf', 'Mengunduh Laporan Produksi '.$from->format('d/m/Y').' - '.$to->format('d/m/Y'), null, ['format' => 'pdf']);

        return $this->stream('pdf.production-report', ['report' => $report, 'from' => $from, 'to' => $to], 'laporan-produksi-'.$from->format('Ymd').'-'.$to->format('Ymd').'.pdf');
    }

    /** Nota retur (dan nota kredit bila keputusan kredit) per pengajuan retur. */
    public function returnNote(ReturnRequest $return): StreamedResponse
    {
        $return->loadMissing('outlet', 'requestedBy', 'approvedBy', 'dispositionBy', 'items.ingredient', 'deliveryInvoice', 'replacementPo');

        ActivityLogger::log('export.pdf', "Mencetak nota retur #{$return->id}", $return);

        return $this->stream('pdf.return-note', ['return' => $return], 'nota-retur-'.str_pad((string) $return->id, 5, '0', STR_PAD_LEFT).'.pdf');
    }

    private function stream(string $view, array $data, string $filename, string $orientation = 'portrait'): StreamedResponse
    {
        $pdf = Pdf::loadView($view, $data)
            ->setPaper('a4', $orientation)
            // Subset font: hanya huruf yang terpakai yang tertanam (tanpa ini ±880 KB per dokumen).
            ->setOption(['defaultFont' => 'DejaVu Sans', 'isRemoteEnabled' => false, 'isFontSubsettingEnabled' => true]);

        if ($this->inline) {
            return response()->stream(fn () => print $pdf->output(), 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'inline; filename="'.$filename.'"',
            ]);
        }

        return response()->streamDownload(fn () => print $pdf->output(), $filename, ['Content-Type' => 'application/pdf']);
    }
}
