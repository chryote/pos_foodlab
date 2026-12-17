<?php

namespace App\Services\Scm;

use App\Models\Company;
use App\Models\Ingredient;
use App\Models\IngredientStock;
use App\Models\Outlet;
use App\Models\PurchaseOrder;
use App\Models\ReturnRequest;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\WarehouseStockMovement;
use App\Services\ActivityLogger;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Retur outlet → PT Produksi, per bahan (qty + alasan) dengan foto bukti.
 *
 *  barang_rusak  : kasir ajukan (foto wajib) → SPV Regional setujui (stok outlet dikurangi/dihapusbukukan)
 *                  → SPV Produksi putuskan: ganti baru (PO prioritas otomatis) / kredit (dicatat susut) / tolak klaim.
 *  kelebihan_stok: kasir ajukan → SPV Regional setujui → PT Pengiriman ambil (stok outlet dikurangi)
 *                  → SPV Produksi periksa: yang layak masuk kembali ke gudang sebagai lot, sisanya tidak layak.
 */
class ReturnRequestService
{
    public const TYPE_LABEL = ['barang_rusak' => 'Barang rusak', 'kelebihan_stok' => 'Kelebihan stok'];

    public const RUSAK_REASONS = [
        'rusak' => 'Rusak / pecah',
        'kemasan_bocor' => 'Kemasan bocor / sobek',
        'kedaluwarsa' => 'Kedaluwarsa / hampir kedaluwarsa',
        'tidak_sesuai' => 'Tidak sesuai pesanan',
    ];

    public const DISPOSITIONS = [
        'ganti_baru' => 'Ganti baru',
        'kredit' => 'Kredit (dicatat susut)',
        'tolak_klaim' => 'Tolak klaim',
        'diterima_kembali' => 'Diterima kembali ke gudang',
    ];

    public const MAX_PHOTOS = 3;

    /**
     * @param  array<int, array{ingredient_id:int, qty:float|int|string, reason?:?string}>  $items
     * @param  array<int, string>  $photoPaths  path file di disk `public`
     */
    public function submit(Outlet $outlet, User $requestedBy, string $type, ?int $deliveryInvoiceId, ?string $note, array $items, array $photoPaths = []): ReturnRequest
    {
        if (! isset(self::TYPE_LABEL[$type])) {
            throw new RuntimeException('Jenis retur tidak valid.');
        }

        $items = $this->mergeItems($items);

        if ($items === []) {
            throw new RuntimeException('Pilih minimal satu bahan yang diretur.');
        }

        if ($type === 'barang_rusak' && $photoPaths === []) {
            throw new RuntimeException('Foto bukti wajib dilampirkan untuk retur barang rusak.');
        }

        if (count($photoPaths) > self::MAX_PHOTOS) {
            throw new RuntimeException('Foto bukti maksimal '.self::MAX_PHOTOS.' lembar.');
        }

        $invoiceQty = $deliveryInvoiceId
            ? \App\Models\DeliveryInvoiceItem::where('delivery_invoice_id', $deliveryInvoiceId)->pluck('qty_posted', 'ingredient_id')
            : collect();

        foreach ($items as $it) {
            $ingredient = Ingredient::findOrFail($it['ingredient_id']);
            $stock = (float) IngredientStock::where('outlet_id', $outlet->id)->where('ingredient_id', $ingredient->id)->value('current_stock');

            if ($type === 'barang_rusak') {
                if (! array_key_exists((string) ($it['reason'] ?? ''), self::RUSAK_REASONS)) {
                    throw new RuntimeException("Pilih alasan untuk {$ingredient->name}.");
                }

                if ($deliveryInvoiceId) {
                    if (! $invoiceQty->has($ingredient->id)) {
                        throw new RuntimeException("{$ingredient->name} tidak ada di invoice yang dipilih.");
                    }
                    $claimed = (float) ($this->claimedOnInvoice($deliveryInvoiceId)[$ingredient->id] ?? 0);

                    if ($it['qty'] + $claimed > (float) $invoiceQty[$ingredient->id] + 1e-9) {
                        throw new RuntimeException("Jumlah {$ingredient->name} melebihi yang diterima di invoice (".$this->fmt($invoiceQty[$ingredient->id]).' '.$ingredient->unit.')'
                            .($claimed > 0 ? ', dan '.$this->fmt($claimed).' '.$ingredient->unit.' sudah diklaim di retur lain.' : '.'));
                    }

                    continue;
                }
            }

            if ($it['qty'] > $stock + 1e-9) {
                throw new RuntimeException("Stok {$ingredient->name} di outlet hanya ".$this->fmt($stock).' '.$ingredient->unit.'.');
            }
        }

        $return = DB::transaction(function () use ($outlet, $requestedBy, $type, $deliveryInvoiceId, $note, $items, $photoPaths, $invoiceQty) {
            if ($type === 'barang_rusak' && $deliveryInvoiceId) {
                // Kunci invoice lalu hitung ulang klaim — dua pengajuan bersamaan tidak boleh sama-sama lolos.
                \App\Models\DeliveryInvoice::whereKey($deliveryInvoiceId)->lockForUpdate()->first();
                $claimedNow = $this->claimedOnInvoice($deliveryInvoiceId);

                foreach ($items as $it) {
                    if ($it['qty'] + (float) ($claimedNow[$it['ingredient_id']] ?? 0) > (float) ($invoiceQty[$it['ingredient_id']] ?? 0) + 1e-9) {
                        throw new RuntimeException('Jumlah retur melebihi yang diterima di invoice (sudah diklaim di retur lain).');
                    }
                }
            }

            $return = ReturnRequest::create([
                'outlet_id' => $outlet->id,
                'delivery_invoice_id' => $deliveryInvoiceId,
                'type' => $type,
                'note' => $note,
                'photo_paths' => $photoPaths ?: null,
                'status' => 'diajukan',
                'requested_by' => $requestedBy->id,
            ]);

            foreach ($items as $it) {
                $return->items()->create([
                    'ingredient_id' => $it['ingredient_id'],
                    'qty' => $it['qty'],
                    'reason' => $type === 'barang_rusak' ? $it['reason'] : null,
                ]);
            }

            return $return;
        });

        ActivityLogger::log('return.submitted', 'Mengajukan retur '.strtolower(self::TYPE_LABEL[$type])." dari {$outlet->name}: ".$return->itemsSummary(), $return, ['catatan' => $note], $requestedBy);

        return $return;
    }

    /**
     * Jumlah per bahan yang sudah diklaim retur barang rusak lain atas invoice yang sama
     * (retur yang ditolak tidak dihitung).
     *
     * @return \Illuminate\Support\Collection<int, float>
     */
    private function claimedOnInvoice(int $deliveryInvoiceId): \Illuminate\Support\Collection
    {
        return \App\Models\ReturnRequestItem::query()
            ->join('return_requests as r', 'r.id', '=', 'return_request_items.return_request_id')
            ->where('r.delivery_invoice_id', $deliveryInvoiceId)
            ->where('r.type', 'barang_rusak')
            ->where('r.status', '!=', 'ditolak')
            ->groupBy('return_request_items.ingredient_id')
            ->selectRaw('return_request_items.ingredient_id, sum(return_request_items.qty) as total')
            ->pluck('total', 'ingredient_id')
            ->map(fn ($v) => (float) $v);
    }

    /** SPV Regional menyetujui. Barang rusak: stok outlet langsung dihapusbukukan. */
    public function approve(ReturnRequest $returnRequest, User $approvedBy): ReturnRequest
    {
        if ($returnRequest->status !== 'diajukan') {
            throw new RuntimeException('Retur ini sudah diproses sebelumnya.');
        }

        DB::transaction(function () use ($returnRequest, $approvedBy) {
            $returnRequest->update(['status' => 'disetujui_spv', 'approved_by' => $approvedBy->id]);

            if ($returnRequest->type === 'barang_rusak') {
                $this->takeOutOfOutletStock($returnRequest, 'keluar_retur_rusak');
            }
        });

        ActivityLogger::log('return.approved', "Menyetujui retur #{$returnRequest->id}", $returnRequest, [], $approvedBy);

        return $returnRequest;
    }

    /** Tolak retur — alasan WAJIB (tersimpan di `decision_note`). */
    public function reject(ReturnRequest $returnRequest, User $approvedBy, ?string $note = null): ReturnRequest
    {
        if ($returnRequest->status !== 'diajukan') {
            throw new RuntimeException('Retur ini sudah diproses sebelumnya.');
        }

        if ($note === null || trim($note) === '') {
            throw new RuntimeException('Alasan penolakan wajib diisi.');
        }

        $returnRequest->update(['status' => 'ditolak', 'approved_by' => $approvedBy->id, 'decision_note' => trim($note)]);

        ActivityLogger::log('return.rejected', "Menolak retur #{$returnRequest->id}: ".trim($note), $returnRequest, ['alasan' => trim($note)], $approvedBy);

        return $returnRequest;
    }

    /** PT Pengiriman mengambil barang kelebihan dari outlet — stok outlet dikurangi saat ini. */
    public function markPickedUp(ReturnRequest $returnRequest): ReturnRequest
    {
        if ($returnRequest->type !== 'kelebihan_stok') {
            throw new RuntimeException('Hanya retur kelebihan_stok yang melalui tahap pengambilan PT Pengiriman.');
        }

        if ($returnRequest->status !== 'disetujui_spv') {
            throw new RuntimeException('Retur ini belum disetujui SPV.');
        }

        DB::transaction(function () use ($returnRequest) {
            $returnRequest->update(['status' => 'diambil_pengiriman']);
            $this->takeOutOfOutletStock($returnRequest, 'keluar_retur_kelebihan');
        });

        ActivityLogger::log('return.picked_up', "Retur #{$returnRequest->id} diambil PT Pengiriman", $returnRequest);

        return $returnRequest;
    }

    /**
     * Keputusan SPV Produksi atas retur barang rusak yang sudah disetujui Regional.
     *
     * @param  array<int, float|int|string>  $accepted  [item id => qty yang diakui]; kosong = semua diakui
     */
    public function decideDamaged(ReturnRequest $returnRequest, User $by, string $disposition, array $accepted = [], ?string $note = null): ReturnRequest
    {
        if ($returnRequest->type !== 'barang_rusak') {
            throw new RuntimeException('Keputusan ini hanya untuk retur barang rusak.');
        }

        if ($returnRequest->status !== 'disetujui_spv') {
            throw new RuntimeException('Retur ini belum disetujui SPV Regional atau sudah diputuskan.');
        }

        if (! in_array($disposition, ['ganti_baru', 'kredit', 'tolak_klaim'], true)) {
            throw new RuntimeException('Keputusan tidak valid.');
        }

        $note = trim((string) $note);

        if ($disposition === 'tolak_klaim' && $note === '') {
            throw new RuntimeException('Alasan penolakan klaim wajib diisi.');
        }

        $returnRequest->loadMissing('items.ingredient');
        $total = 0.0;
        $qtyById = [];

        foreach ($returnRequest->items as $item) {
            $qty = $disposition === 'tolak_klaim' ? 0.0 : (float) ($accepted[$item->id] ?? $item->qty);

            if ($qty < 0 || $qty > (float) $item->qty + 1e-9) {
                throw new RuntimeException("Jumlah diakui {$item->ingredient->name} harus antara 0 dan ".$this->fmt($item->qty).'.');
            }

            $qtyById[$item->id] = $qty;
            $total += $qty;
        }

        if ($disposition !== 'tolak_klaim' && $total <= 0) {
            throw new RuntimeException('Minimal satu bahan harus diakui. Pilih "Tolak klaim" bila semuanya ditolak.');
        }

        DB::transaction(function () use ($returnRequest, $by, $disposition, $qtyById, $note) {
            // Harga kredit dikunci: harga di invoice terkait bila ada, jika tidak harga serah saat ini.
            $invoicePrices = $returnRequest->delivery_invoice_id
                ? \App\Models\DeliveryInvoiceItem::where('delivery_invoice_id', $returnRequest->delivery_invoice_id)->pluck('unit_price', 'ingredient_id')
                : collect();

            foreach ($returnRequest->items as $item) {
                $item->update([
                    'qty_diterima' => $qtyById[$item->id],
                    'unit_price' => $disposition === 'kredit'
                        ? ($invoicePrices[$item->ingredient_id] ?? $item->ingredient->transfer_price)
                        : null,
                ]);
            }

            $replacement = null;

            if ($disposition === 'ganti_baru') {
                $replacement = PurchaseOrder::create([
                    'outlet_id' => $returnRequest->outlet_id,
                    'po_no' => PurchaseOrder::generatePoNo(),
                    'status' => 'disetujui_spv',   // keputusan SPV Produksi = persetujuan; tanpa approval Regional ulang
                    'source' => 'retur',
                    'approved_by' => $by->id,
                    'approved_at' => now(),
                ]);

                foreach ($returnRequest->items as $item) {
                    if ($qtyById[$item->id] > 0) {
                        $replacement->items()->create([
                            'ingredient_id' => $item->ingredient_id,
                            'qty_diminta' => $qtyById[$item->id],
                            'qty_disetujui' => $qtyById[$item->id],
                            'unit_price' => 0,   // penggantian barang rusak tidak ditagihkan
                        ]);
                    }
                }
            }

            $returnRequest->update([
                'status' => $disposition === 'tolak_klaim' ? 'ditolak' : 'selesai',
                'disposition' => $disposition,
                'disposition_by' => $by->id,
                'disposition_at' => now(),
                'disposition_note' => $note !== '' ? $note : null,
                'replacement_po_id' => $replacement?->id,
            ]);
        });

        ActivityLogger::log('return.decided', "Retur barang rusak #{$returnRequest->id}: ".self::DISPOSITIONS[$disposition].($note !== '' ? " ({$note})" : ''), $returnRequest, [
            'keputusan' => $disposition, 'po_pengganti' => $returnRequest->fresh()->replacementPo?->po_no,
        ], $by);

        return $returnRequest->fresh();
    }

    /**
     * Periksa retur kelebihan stok yang sudah diambil PT Pengiriman: bagian yang layak masuk kembali ke
     * gudang sebagai lot baru (kedaluwarsa wajib bila bahan mencatat kedaluwarsa), sisanya tidak layak.
     *
     * @param  array<int, array{qty_layak: float|int|string, expiry_date?: ?string}>  $inspection  [item id => hasil]
     */
    public function inspectSurplus(ReturnRequest $returnRequest, User $by, array $inspection, ?string $note = null): ReturnRequest
    {
        if ($returnRequest->type !== 'kelebihan_stok') {
            throw new RuntimeException('Pemeriksaan ini hanya untuk retur kelebihan stok.');
        }

        if ($returnRequest->status !== 'diambil_pengiriman') {
            throw new RuntimeException('Retur ini belum diambil PT Pengiriman atau sudah diperiksa.');
        }

        $produksi = Company::where('type', 'produksi')->first();

        if (! $produksi) {
            throw new RuntimeException('PT Produksi belum terdaftar di sistem.');
        }

        $returnRequest->loadMissing('items.ingredient');
        $plan = [];

        foreach ($returnRequest->items as $item) {
            $layak = (float) ($inspection[$item->id]['qty_layak'] ?? 0);

            if ($layak < 0 || $layak > (float) $item->qty + 1e-9) {
                throw new RuntimeException("Jumlah layak {$item->ingredient->name} harus antara 0 dan ".$this->fmt($item->qty).'.');
            }

            $expiry = null;

            if ($layak > 0 && $item->ingredient->track_expiry) {
                $given = $inspection[$item->id]['expiry_date'] ?? null;

                if (! $given) {
                    throw new RuntimeException("Tanggal kedaluwarsa {$item->ingredient->name} wajib diisi.");
                }

                $expiry = Carbon::parse($given)->startOfDay();

                if ($expiry->lt(now()->startOfDay())) {
                    throw new RuntimeException("{$item->ingredient->name} sudah kedaluwarsa, tidak boleh masuk kembali ke gudang.");
                }
            }

            $plan[$item->id] = [$layak, $expiry];
        }

        DB::transaction(function () use ($returnRequest, $by, $note, $produksi, $plan) {
            foreach ($returnRequest->items as $item) {
                [$layak, $expiry] = $plan[$item->id];
                $item->update(['qty_diterima' => $layak, 'expiry_date' => $expiry?->toDateString()]);

                if ($layak > 0) {
                    app(WarehouseLotService::class)->receive($produksi->id, $item->ingredient_id, $layak, 'RETUR-'.$returnRequest->id, 'retur', $expiry, null);

                    WarehouseStockMovement::create([
                        'company_id' => $produksi->id,
                        'ingredient_id' => $item->ingredient_id,
                        'type' => 'retur_masuk',
                        'qty' => $layak,
                        'ref_type' => 'return_requests',
                        'ref_id' => $returnRequest->id,
                        'note' => 'Retur kelebihan stok '.$returnRequest->outlet->name,
                        'created_by' => $by->id,
                        'created_at' => now(),
                    ]);
                }
            }

            $returnRequest->update([
                'status' => 'selesai',
                'disposition' => 'diterima_kembali',
                'disposition_by' => $by->id,
                'disposition_at' => now(),
                'disposition_note' => $note ?: null,
            ]);
        });

        $layakTotal = collect($plan)->sum(fn ($p) => $p[0]);
        $totalQty = (float) $returnRequest->items->sum('qty');
        ActivityLogger::log('return.inspected', "Memeriksa retur kelebihan stok #{$returnRequest->id}: layak ".$this->fmt($layakTotal).' dari '.$this->fmt($totalQty), $returnRequest, [
            'layak' => $layakTotal, 'tidak_layak' => $totalQty - $layakTotal,
        ], $by);

        return $returnRequest->fresh();
    }

    /** Kurangi stok outlet sebesar qty retur (dibatasi stok yang ada) dan catat gerakannya — sekali saja per retur. */
    private function takeOutOfOutletStock(ReturnRequest $returnRequest, string $movementType): void
    {
        if ($returnRequest->outlet_stock_out_at) {
            return;
        }

        foreach ($returnRequest->items as $item) {
            $stock = IngredientStock::where('outlet_id', $returnRequest->outlet_id)
                ->where('ingredient_id', $item->ingredient_id)->lockForUpdate()->first();

            $take = min((float) $item->qty, (float) ($stock->current_stock ?? 0));

            if (! $stock || $take <= 0) {
                continue;
            }

            app(\App\Services\Pos\OutletLotService::class)->decrease($returnRequest->outlet_id, $item->ingredient_id, $take, $item->reason === 'kedaluwarsa');

            StockMovement::create([
                'outlet_id' => $returnRequest->outlet_id,
                'ingredient_id' => $item->ingredient_id,
                'type' => $movementType,
                'qty' => -$take,
                'ref_type' => 'return_requests',
                'ref_id' => $returnRequest->id,
                'created_at' => now(),
            ]);
        }

        $returnRequest->update(['outlet_stock_out_at' => now()]);
    }

    /** Gabungkan baris bahan yang sama (qty dijumlah); buang baris qty ≤ 0. */
    private function mergeItems(array $items): array
    {
        $merged = [];

        foreach ($items as $it) {
            $id = (int) ($it['ingredient_id'] ?? 0);
            $qty = (float) ($it['qty'] ?? 0);

            if ($id <= 0 || $qty <= 0) {
                continue;
            }

            $key = $id.'|'.($it['reason'] ?? '');
            $merged[$key] ??= ['ingredient_id' => $id, 'qty' => 0.0, 'reason' => $it['reason'] ?? null];
            $merged[$key]['qty'] += $qty;
        }

        return array_values($merged);
    }

    private function fmt(float|string $v): string
    {
        return rtrim(rtrim(number_format((float) $v, 4, ',', '.'), '0'), ',');
    }
}
