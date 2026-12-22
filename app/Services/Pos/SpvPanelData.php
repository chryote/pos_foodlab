<?php

namespace App\Services\Pos;

use App\Http\Controllers\Pos\Concerns\ComputesShiftSummary;
use App\Models\CancellationRequest;
use App\Models\CashHandover;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Outlet;
use App\Models\PurchaseOrder;
use App\Models\ReturnRequest;
use App\Models\Shift;
use App\Services\DocumentService;
use App\Services\Scm\PurchaseOrderContext;
use App\Services\Scm\ReturnRequestService;

class SpvPanelData
{
    use ComputesShiftSummary;

    public function build(Outlet $outlet): array
    {
        $shift = Shift::where('outlet_id', $outlet->id)
            ->where('status', 'berjalan')
            ->latest('id')
            ->first();

        $pendingCancellations = CancellationRequest::where('status', 'menunggu')
            ->whereHas('order', fn ($q) => $q->where('outlet_id', $outlet->id))
            ->with(['order', 'requestedBy'])
            ->get()
            ->map(fn ($cr) => [
                'id' => $cr->id,
                'queueNo' => $cr->order->queue_no,
                'total' => (float) $cr->order->total,
                'requestedBy' => $cr->requestedBy->name,
                'requestedAt' => $cr->requested_at->toIso8601String(),
            ]);

        $pendingPurchaseOrders = PurchaseOrder::where('outlet_id', $outlet->id)
            ->where('status', 'menunggu_approval_spv')
            ->with('items.ingredient')
            ->latest('id')
            ->get()
            ->map(function ($po) {
                $ctx = collect(PurchaseOrderContext::for($po)['items'])->keyBy('id');

                return [
                    'id' => $po->id,
                    'poNo' => $po->po_no,
                    'source' => $po->source,
                    'createdAt' => $po->created_at->toIso8601String(),
                    'total' => (float) collect($ctx)->sum('value'),
                    'items' => $po->items->map(fn ($item) => [
                        'id' => $item->id,
                        'ingredientName' => $item->ingredient->name,
                        'unit' => $item->ingredient->unit,
                        'qtyDiminta' => (float) $item->qty_diminta,
                        'stock' => $ctx[$item->id]['stock'],
                        'min' => $ctx[$item->id]['min'],
                        'par' => $ctx[$item->id]['par'],
                        'value' => $ctx[$item->id]['value'],
                    ]),
                ];
            });

        $pendingReturnRequests = ReturnRequest::where('outlet_id', $outlet->id)
            ->where('status', 'diajukan')
            ->with(['requestedBy', 'deliveryInvoice', 'items.ingredient'])
            ->latest('id')
            ->get()
            ->map(fn ($rr) => [
                'id' => $rr->id,
                'type' => $rr->type,
                'note' => $rr->note,
                'items' => $rr->items->map(fn ($i) => [
                    'name' => $i->ingredient->name,
                    'unit' => $i->ingredient->unit,
                    'qty' => (float) $i->qty,
                    'reason' => ReturnRequestService::RUSAK_REASONS[$i->reason] ?? null,
                ]),
                'photos' => $rr->photoUrls(),
                'deliveryInvoiceNo' => $rr->deliveryInvoice?->invoice_no,
                'requestedBy' => $rr->requestedBy->name,
                'requestedAt' => $rr->created_at->toIso8601String(),
            ]);

        $categoryLabels = ExpenseCategory::labelMap();

        $closedShiftsAwaitingHandover = Shift::where('outlet_id', $outlet->id)
            ->where('status', 'ditutup')
            ->whereDoesntHave('cashHandover')
            ->orderBy('closed_at')
            ->get()
            ->map(function ($s) use ($categoryLabels) {
                $summary = $this->shiftSummary($s);

                return [
                    'id' => $s->id,
                    'closedAt' => $summary['closedAt'],
                    'kasSistem' => $summary['kasSistem'],
                    'kasFisik' => $summary['kasFisik'],
                    'selisih' => $summary['selisih'],
                    'pengeluaran' => $summary['pengeluaran'],
                    'setoran' => $summary['setoran'],
                    'expenses' => Expense::where('shift_id', $s->id)
                        ->with('outletNeeds.outletNeed:id,name,unit')
                        ->orderBy('created_at')
                        ->get()
                        ->map(fn ($e) => [
                            'id' => $e->id,
                            'nominal' => (float) $e->nominal,
                            'category' => $categoryLabels[$e->category] ?? null,
                            'note' => $e->note,
                            'needs' => $e->outletNeeds->map(fn ($n) => $n->outletNeed->name.' '.rtrim(rtrim(number_format((float) $n->qty, 2, ',', '.'), '0'), ',').' '.$n->outletNeed->unit)->implode(', ') ?: null,
                            'photoUrl' => app(DocumentService::class)->url($e->photo_path),
                        ]),
                ];
            });

        $myHandovers = CashHandover::where('outlet_id', $outlet->id)
            ->whereIn('status', ['diambil', 'disetor'])
            ->with('shifts')
            ->latest('id')
            ->get()
            ->map(fn ($h) => [
                'id' => $h->id,
                'status' => $h->status,
                // Kolom DB masih bernama total_kas_fisik, tapi sejak konsep kas
                // 2026-10-02 isinya total SETORAN (kas fisik − modal awal).
                'totalKasFisik' => (float) $h->total_kas_fisik,
                'takenAt' => $h->taken_at->toIso8601String(),
                'shiftCount' => $h->shifts->count(),
            ]);

        return [
            'shift' => $shift ? $this->shiftSummary($shift) : null,
            'pendingCancellations' => $pendingCancellations,
            'pendingPurchaseOrders' => $pendingPurchaseOrders,
            'pendingReturnRequests' => $pendingReturnRequests,
            'closedShiftsAwaitingHandover' => $closedShiftsAwaitingHandover,
            'myHandovers' => $myHandovers,
        ];
    }
}
