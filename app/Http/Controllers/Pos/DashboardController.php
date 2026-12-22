<?php

namespace App\Http\Controllers\Pos;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Pos\Concerns\ComputesShiftSummary;
use App\Http\Controllers\Pos\Concerns\ResolvesCurrentOutlet;
use App\Models\DeliveryInvoice;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Ingredient;
use App\Models\IngredientStock;
use App\Models\OutletNeed;
use App\Models\OutletStockLot;
use App\Models\PurchaseOrder;
use App\Models\ReturnRequest;
use App\Models\Shift;
use App\Models\Shipment;
use App\Models\StockThreshold;
use App\Services\Pos\DeliveryInvoiceService;
use App\Services\Pos\OutletLotService;
use App\Services\Scm\ReturnRequestService;
use App\Support\IngredientGroups;
use App\Support\OutletStockScope;
use App\Support\PoStatus;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

class DashboardController extends Controller
{
    use ComputesShiftSummary;
    use ResolvesCurrentOutlet;

    public function index(Request $request)
    {
        $outlet = $this->currentOutlet();

        $shift = Shift::where('outlet_id', $outlet->id)
            ->where('kasir_id', Auth::id())
            ->where('status', 'berjalan')
            ->first();

        $categoryLabels = ExpenseCategory::labelMap();

        $expenses = Expense::where('outlet_id', $outlet->id)
            ->with(['items.ingredient:id,name,unit', 'outletNeeds.outletNeed:id,name,unit'])
            ->whereDate('created_at', today())
            ->orderByDesc('created_at')
            ->get()
            ->map(fn ($e) => [
                'id' => $e->id,
                'nominal' => (float) $e->nominal,
                'category' => $categoryLabels[$e->category] ?? null,
                'isPurchase' => $e->category === 'belanja_bahan',
                'items' => $e->items->map(fn ($it) => ['name' => $it->ingredient->name, 'qty' => (float) $it->qty, 'unit' => $it->ingredient->unit])->values(),
                'needs' => $e->outletNeeds->map(fn ($n) => ['name' => $n->outletNeed->name, 'qty' => (float) $n->qty, 'unit' => $n->outletNeed->unit])->values(),
                'note' => $e->note,
                'hasPhoto' => (bool) $e->photo_path,
                'hasGoodsPhoto' => (bool) $e->goods_photo_path,
                'flagged' => (bool) $e->review_flag,
                'createdAt' => $e->created_at->toIso8601String(),
            ]);

        $stockLevels = IngredientStock::where('outlet_id', $outlet->id)->pluck('current_stock', 'ingredient_id');

        $thresholds = StockThreshold::where('outlet_id', $outlet->id)->get()->keyBy('ingredient_id');
        $nearestExpiry = OutletStockLot::where('outlet_id', $outlet->id)->where('qty_remaining', '>', 0)->whereNotNull('expiry_date')
            ->selectRaw('ingredient_id, min(expiry_date) as nearest')->groupBy('ingredient_id')->pluck('nearest', 'ingredient_id');

        $stockList = OutletStockScope::ingredients($outlet->id)->map(function ($i) use ($stockLevels, $thresholds, $nearestExpiry) {
            $stock = (float) ($stockLevels[$i->id] ?? 0);
            $th = $thresholds->get($i->id);   // bahan tanpa batas minimum: tidak ada barisnya
            $min = $th?->min_qty;
            $status = $stock <= 0 ? 'habis' : ($min !== null && $stock < (float) $min ? 'menipis' : 'aman');

            return [
                'id' => $i->id,
                'name' => $i->name,
                'unit' => $i->unit,
                'stock' => $stock,
                'min' => $min !== null ? (float) $min : null,
                'par' => $th?->par_qty !== null ? (float) $th->par_qty : null,
                'status' => $status,
                'purchasable' => (bool) $i->outlet_purchasable,
                'nearestExpiry' => isset($nearestExpiry[$i->id]) ? Carbon::parse($nearestExpiry[$i->id])->toDateString() : null,
                'group' => IngredientGroups::for($i->code),
            ];
        })->sortBy(fn ($r) => [$r['group']['order'], $r['name']])->values();

        $ingredients = Ingredient::where('is_active', true)->orderBy('category')->orderBy('name')->get()->map(fn ($i) => [
            'id' => $i->id,
            'name' => $i->name,
            'unit' => $i->unit,
            'outletPurchasable' => (bool) $i->outlet_purchasable,
            'trackExpiry' => (bool) $i->track_expiry,
            'shelfLifeDays' => $i->shelf_life_days,
            'currentStock' => (float) ($stockLevels[$i->id] ?? 0),
            'group' => IngredientGroups::for($i->code),
        ]);

        $invoices = DeliveryInvoice::where('outlet_id', $outlet->id)
            ->with('items.ingredient')
            ->orderByDesc('tanggal')
            ->orderByDesc('id')
            ->get()
            ->map(fn ($inv) => [
                'id' => $inv->id,
                'invoiceNo' => $inv->invoice_no,
                'tanggal' => $inv->tanggal->toDateString(),
                'status' => $inv->status,
                'validation' => $inv->validation,
                'hasReference' => (bool) $inv->shipment_id,
                'recheckNote' => $inv->status === 'cek_ulang' ? $inv->recheck_note : null,
                'varianceNote' => $inv->variance_note,
                'responsible' => $inv->responsible ? (DeliveryInvoiceService::RESPONSIBLE[$inv->responsible] ?? $inv->responsible) : null,
                'photoCount' => count($inv->photo_paths ?? []),
                'items' => $inv->items->map(fn ($it) => [
                    'ingredientId' => $it->ingredient_id,
                    'ingredientName' => $it->ingredient->name,
                    'unit' => $it->ingredient->unit,
                    'qtyKirim' => (float) $it->qty_kirim,
                    'qtyReal' => (float) $it->qty_real,
                    'varianceReason' => $it->variance_reason,
                ]),
            ]);

        // Shipment SCM (Fase 5) yang sudah sampai outlet tapi belum dikonfirmasi
        // lewat invoice pengiriman — dipakai untuk isi-otomatis form invoice,
        // menggantikan input manual murni saat SCM sudah menghasilkan datanya.
        $incomingShipments = Shipment::where('outlet_id', $outlet->id)
            ->whereIn('status', ['terkirim', 'dalam_perjalanan'])   // yang masih di jalan pun boleh dikonfirmasi bila barangnya sudah di tangan kasir
            ->whereDoesntHave('deliveryInvoice')
            ->with(['packingOrder.items.ingredient', 'packingOrder.items.lots', 'packingOrder.productionBatch.purchaseOrder'])
            ->get()
            ->map(fn ($s) => [
                'id' => $s->id,
                'inTransit' => $s->status === 'dalam_perjalanan',
                'poNo' => $s->packingOrder->productionBatch->purchaseOrder?->po_no,
                'boxes' => $s->boxes_picked ?? $s->packingOrder->box_count,
                'items' => $s->packingOrder->items->map(fn ($item) => [
                    'ingredientId' => $item->ingredient_id,
                    'ingredientName' => $item->ingredient->name,
                    'unit' => $item->ingredient->unit,
                    'qty' => (float) $item->qty_dikemas,
                    'expiry' => $item->earliestExpiry()?->toDateString(),
                ]),
            ]);

        $returns = ReturnRequest::where('outlet_id', $outlet->id)
            ->with(['items.ingredient', 'replacementPo'])
            ->latest('id')->limit(10)->get()
            ->map(fn ($r) => [
                'id' => $r->id,
                'type' => $r->type,
                'status' => $r->status,
                'disposition' => $r->disposition,
                'dispositionNote' => $r->disposition_note,
                'replacementPo' => $r->replacementPo?->po_no,
                'summary' => $r->itemsSummary(),
                'createdAt' => $r->created_at->toDateString(),
            ]);

        $warn = (int) config('tasks.outlet_expiry_warning_days');
        $expiryLots = OutletStockLot::with('ingredient')
            ->where('outlet_id', $outlet->id)->where('qty_remaining', '>', 0)->whereNotNull('expiry_date')
            ->orderBy('expiry_date')->limit(150)->get()
            ->map(fn ($l) => [
                'id' => $l->id,
                'name' => $l->ingredient->name,
                'unit' => $l->ingredient->unit,
                'lotNo' => $l->lot_no,
                'qty' => (float) $l->qty_remaining,
                'expiry' => $l->expiry_date->toDateString(),
                'days' => $l->daysToExpiry(),
                'status' => $l->daysToExpiry() < 0 ? 'lewat' : ($l->daysToExpiry() <= $warn ? 'segera' : 'aman'),
            ]);

        return Inertia::render('Pos/Dashboard', [
            'outlet' => ['id' => $outlet->id, 'name' => $outlet->name],
            'hasOpenShift' => (bool) $shift,
            // Ringkasan shift berjalan (modal awal, jam mulai, jumlah transaksi, penjualan) — pindahan dari header kasir.
            'shiftInfo' => $shift ? collect($this->shiftSummary($shift))->only(['openedAt', 'modalAwal', 'jumlahTransaksi', 'totalPenjualan', 'kuponCount'])->all() : null,
            'expenses' => $expenses,
            'expenseRules' => [
                'categories' => ExpenseCategory::activeManual()
                    ->map(fn ($c) => ['key' => $c->key, 'label' => $c->name])->values(),
                'limitPerTransaction' => config('kas.expense_limit_per_transaction'),
                'limitPerShift' => config('kas.expense_limit_per_shift'),
                'spentThisShift' => $shift ? (float) Expense::where('shift_id', $shift->id)->sum('nominal') : 0,
            ],
            'outletNeeds' => OutletNeed::activeList()->map(fn ($n) => [
                'id' => $n->id,
                'name' => $n->name,
                'unit' => $n->unit,
                'defaultCategoryKey' => $n->expenseCategory?->is_active ? $n->expenseCategory->key : null,
            ])->values(),
            'ingredients' => $ingredients,
            'stockList' => $stockList,
            'invoices' => $invoices,
            'incomingShipments' => $incomingShipments,
            // Hasil keputusan SPV atas order bahan outlet ini (info saja): disetujui/ditolak beserta alasannya.
            'recentPurchaseOrders' => PurchaseOrder::where('outlet_id', $outlet->id)->latest('id')->limit(5)->get()->map(fn ($po) => [
                'id' => $po->id,
                'poNo' => $po->po_no,
                'status' => $po->status,
                'statusLabel' => PoStatus::label($po->status),
                'note' => $po->decision_note,
                'at' => ($po->approved_at ?? $po->created_at)->toIso8601String(),
            ])->values(),
            'receivingRules' => [
                'reasons' => collect(DeliveryInvoiceService::VARIANCE_REASONS)->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values(),
                'maxPhotos' => (int) config('penerimaan.max_photos'),
                'tolerance' => (float) config('penerimaan.tolerance'),
            ],
            'returnRules' => ['reasons' => ReturnRequestService::RUSAK_REASONS, 'maxPhotos' => ReturnRequestService::MAX_PHOTOS],
            'returns' => $returns,
            'expiryLots' => $expiryLots,
            'expiryReasons' => OutletLotService::DISCARD_REASONS,
        ]);
    }
}
