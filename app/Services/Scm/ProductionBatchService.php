<?php

namespace App\Services\Scm;

use App\Models\Company;
use App\Models\Ingredient;
use App\Models\ProductionBatch;
use App\Models\ProductionSetting;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Models\WarehouseStockMovement;
use App\Services\ActivityLogger;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Tiga jenis batch:
 *  - pesanan  : dari PO (start → finish → packing)
 *  - stok     : produksi di luar pesanan untuk mengisi stok gudang (tanpa PO, tanpa packing)
 *  - dari_stok: PO dipenuhi langsung dari stok gudang yang sudah ada (selesai seketika, tanpa stok masuk)
 */
class ProductionBatchService
{
    public const CANCEL_REASONS = [
        'salah_mulai' => 'Salah mulai / salah PO',
        'bahan_tidak_tersedia' => 'Bahan baku tidak tersedia',
        'kendala_alat' => 'Kendala peralatan',
        'permintaan_berubah' => 'Permintaan outlet berubah',
        'lainnya' => 'Lainnya',
    ];

    public const RELEASE_REASONS = [
        'stok_hilang' => 'Hasil produksi hilang / rusak sebelum dikemas',
        'po_dibatalkan' => 'PO dibatalkan / berubah',
        'salah_selesai' => 'Salah input hasil produksi',
        'lainnya' => 'Lainnya',
    ];

    public const SHORTFALL_REASONS = [
        'bahan_kurang' => 'Bahan baku kurang',
        'kendala_alat' => 'Kendala peralatan',
        'waktu_tidak_cukup' => 'Waktu produksi tidak cukup',
        'kualitas' => 'Sebagian tidak lolos kualitas',
        'lainnya' => 'Lainnya',
    ];

    public function __construct(private WarehouseLotService $lots) {}

    public function start(PurchaseOrder $purchaseOrder, User $producedBy): ProductionBatch
    {
        if ($purchaseOrder->status !== 'disetujui_spv') {
            throw new RuntimeException('PO belum disetujui SPV, belum bisa mulai produksi.');
        }

        if ($purchaseOrder->productionBatch()->exists()) {
            throw new RuntimeException('PO ini sudah punya batch produksi.');
        }

        $rework = $purchaseOrder->isRework();

        $batch = DB::transaction(function () use ($purchaseOrder, $producedBy) {
            $this->lockPurchaseOrderForStart($purchaseOrder);

            $batch = ProductionBatch::create([
                'purchase_order_id' => $purchaseOrder->id,
                'batch_no' => $this->generateBatchNo('BATCH'),
                'kind' => 'pesanan',
                'status' => 'diproses',
                'produced_by' => $producedBy->id,
                'started_at' => now(),
            ]);

            $purchaseOrder->update(['status' => 'diproses_produksi']);

            return $batch;
        });

        ActivityLogger::log('production.started', "Memulai produksi {$batch->batch_no} untuk {$purchaseOrder->po_no}".($rework ? ' (produksi ulang)' : ''), $batch, ['po_no' => $purchaseOrder->po_no, 'produksi_ulang' => $rework], $producedBy);

        return $batch;
    }

    /**
     * Produksi stok: mengisi gudang di luar pesanan outlet. Rencana disimpan di `plan_items`.
     *
     * @param  array<int, array{ingredient_id: int, qty: float|int|string}>  $plan
     */
    public function startStock(User $producedBy, array $plan): ProductionBatch
    {
        $merged = [];

        foreach ($plan as $row) {
            $id = (int) ($row['ingredient_id'] ?? 0);
            $qty = (float) ($row['qty'] ?? 0);

            if ($id > 0 && $qty > 0) {
                $merged[$id] = ($merged[$id] ?? 0) + $qty;
            }
        }

        if ($merged === []) {
            throw new RuntimeException('Pilih minimal satu bahan dengan jumlah lebih dari 0.');
        }

        $inactive = Ingredient::whereIn('id', array_keys($merged))->where('is_active', false)->pluck('name');

        if ($inactive->isNotEmpty()) {
            throw new RuntimeException('Item nonaktif tidak bisa diproduksi: '.$inactive->implode(', ').'.');
        }

        $batch = ProductionBatch::create([
            'purchase_order_id' => null,
            'batch_no' => $this->generateBatchNo('STOK'),
            'kind' => 'stok',
            'plan_items' => collect($merged)->map(fn ($qty, $id) => ['ingredient_id' => $id, 'qty' => $qty])->values()->all(),
            'status' => 'diproses',
            'produced_by' => $producedBy->id,
            'started_at' => now(),
        ]);

        ActivityLogger::log('production.started', "Memulai produksi stok {$batch->batch_no} (".count($merged).' bahan)', $batch, ['kind' => 'stok'], $producedBy);

        return $batch;
    }

    /**
     * Penuhi PO langsung dari stok gudang yang sudah ada (tanpa memproduksi ulang): batch `dari_stok`
     * langsung selesai, stok tidak berubah di sini — baru keluar saat dikemas (FEFO).
     */
    public function fulfillFromStock(PurchaseOrder $purchaseOrder, User $by): ProductionBatch
    {
        if ($purchaseOrder->status !== 'disetujui_spv') {
            throw new RuntimeException('PO belum disetujui SPV.');
        }

        if ($purchaseOrder->productionBatch()->exists()) {
            throw new RuntimeException('PO ini sudah punya batch produksi.');
        }

        $produksi = Company::firstForOperationalRole('produksi');

        if (! $produksi) {
            throw new RuntimeException('PT Produksi belum terdaftar di sistem.');
        }

        $purchaseOrder->loadMissing('items.ingredient');

        foreach ($purchaseOrder->items as $item) {
            $need = (float) ($item->qty_disetujui ?? $item->qty_diminta);
            $usable = $this->lots->usableQty($produksi->id, $item->ingredient_id);

            if ($usable + 1e-9 < $need) {
                throw new RuntimeException("Stok layak kemas {$item->ingredient->name} belum cukup (".$this->fmt($usable).' dari '.$this->fmt($need).' '.$item->ingredient->unit.').');
            }
        }

        $batch = DB::transaction(function () use ($purchaseOrder, $by) {
            $this->lockPurchaseOrderForStart($purchaseOrder);

            $batch = ProductionBatch::create([
                'purchase_order_id' => $purchaseOrder->id,
                'batch_no' => $this->generateBatchNo('BATCH'),
                'kind' => 'dari_stok',
                'status' => 'selesai',
                'produced_by' => $by->id,
                'started_at' => now(),
                'finished_at' => now(),
            ]);

            foreach ($purchaseOrder->items as $item) {
                $qty = (float) ($item->qty_disetujui ?? $item->qty_diminta);
                $batch->items()->create(['ingredient_id' => $item->ingredient_id, 'qty_dihasilkan' => $qty, 'qty_rencana' => $qty]);
            }

            $purchaseOrder->update(['status' => 'diproses_produksi']);
            app(PackingOrderService::class)->ensureFor($batch);   // batch dari stok langsung selesai → paket menunggu dikemas

            return $batch;
        });

        ActivityLogger::log('production.from_stock', "PO {$purchaseOrder->po_no} dipenuhi dari stok gudang ({$batch->batch_no})", $batch, ['po_no' => $purchaseOrder->po_no], $by);

        return $batch;
    }

    /**
     * @param  array<int, array{ingredient_id: int, qty_dihasilkan: float, expiry_date?: string|null}>  $itemsProduced
     *                                                                                                                  `expiry_date` kosong → default = hari selesai + masa simpan bahan (bila bahan mencatat kedaluwarsa).
     * @param  ?string  $shortfallReason  wajib bila ada bahan PO yang hasilnya di bawah rencana
     * @param  bool  $createBackorder  buat PO susulan otomatis untuk kekurangannya
     */
    public function finish(ProductionBatch $batch, array $itemsProduced, ?string $shortfallReason = null, bool $createBackorder = true, ?string $shortfallNote = null): ProductionBatch
    {
        if ($batch->status !== 'diproses') {
            throw new RuntimeException('Batch ini sudah selesai.');
        }

        if (empty($itemsProduced)) {
            throw new RuntimeException('Minimal 1 item hasil produksi harus diisi.');
        }

        $companyProduksi = Company::firstForOperationalRole('produksi');

        if (! $companyProduksi) {
            throw new RuntimeException('PT Produksi belum terdaftar di sistem (companies.type=produksi) — jalankan CompanyStructureSeeder dulu.');
        }

        $planned = $this->plannedQuantities($batch);

        foreach ($itemsProduced as $it) {
            $id = (int) ($it['ingredient_id'] ?? 0);
            $qty = $it['qty_dihasilkan'] ?? null;
            $name = Ingredient::whereKey($id)->value('name') ?? "#{$id}";

            if (! is_numeric($qty) || (float) $qty < 0) {
                throw new RuntimeException("Jumlah hasil {$name} harus berupa angka 0 atau lebih.");
            }

            if (! array_key_exists($id, $planned)) {
                throw new RuntimeException("{$name} tidak ada di rencana produksi {$batch->batch_no}.");
            }
        }

        // Kekurangan hanya dihitung untuk batch pesanan (stok tidak punya PO yang harus dipenuhi).
        $shortfalls = [];

        if ($batch->kind === 'pesanan') {
            $produced = [];

            foreach ($itemsProduced as $it) {
                $produced[(int) $it['ingredient_id']] = ($produced[(int) $it['ingredient_id']] ?? 0) + (float) $it['qty_dihasilkan'];
            }

            foreach ($planned as $ingredientId => $plan) {
                $short = round($plan - ($produced[$ingredientId] ?? 0), 4);

                if ($short > 0.0001) {
                    $shortfalls[$ingredientId] = $short;
                }
            }

            if ($shortfalls !== []) {
                if (! $shortfallReason || ! array_key_exists($shortfallReason, self::SHORTFALL_REASONS)) {
                    throw new RuntimeException('Hasil produksi di bawah rencana — pilih alasan kekurangan.');
                }

                if ($shortfallReason === 'lainnya' && trim((string) $shortfallNote) === '') {
                    throw new RuntimeException('Keterangan wajib diisi untuk alasan "Lainnya".');
                }
            }
        }

        $backorder = null;

        DB::transaction(function () use ($batch, $itemsProduced, $companyProduksi, $planned, $shortfalls, $shortfallReason, $shortfallNote, $createBackorder, &$backorder) {
            $this->lockRunning($batch, 'Batch ini sudah selesai atau dibatalkan.');

            foreach ($itemsProduced as $item) {
                $ingredient = Ingredient::findOrFail($item['ingredient_id']);
                $expiry = $this->resolveExpiry($ingredient, $item['expiry_date'] ?? null);

                $batch->items()->create([
                    'ingredient_id' => $item['ingredient_id'],
                    'qty_dihasilkan' => $item['qty_dihasilkan'],
                    'qty_rencana' => $planned[$item['ingredient_id']] ?? null,
                    'expiry_date' => $expiry?->toDateString(),
                ]);

                if ((float) $item['qty_dihasilkan'] > 0) {
                    $this->lots->receive($companyProduksi->id, $item['ingredient_id'], (float) $item['qty_dihasilkan'], $batch->batch_no, 'produksi', $expiry, $batch->id);
                }

                WarehouseStockMovement::create([
                    'company_id' => $companyProduksi->id,
                    'ingredient_id' => $item['ingredient_id'],
                    'type' => 'produksi_masuk',
                    'qty' => $item['qty_dihasilkan'],
                    'ref_type' => 'production_batches',
                    'ref_id' => $batch->id,
                    'created_at' => now(),
                ]);
            }

            $batch->update([
                'status' => 'selesai',
                'finished_at' => now(),
                'shortfall_reason' => $shortfalls ? $shortfallReason : null,
                'shortfall_note' => $shortfalls && trim((string) $shortfallNote) !== '' ? trim($shortfallNote) : null,
            ]);

            app(PackingOrderService::class)->ensureFor($batch);   // paket menunggu dikemas dibuat otomatis (batch stok dilewati)

            if ($shortfalls && $createBackorder && $batch->purchaseOrder) {
                $backorder = PurchaseOrder::create([
                    'outlet_id' => $batch->purchaseOrder->outlet_id,
                    'po_no' => PurchaseOrder::generatePoNo(),
                    'status' => 'disetujui_spv',   // kelanjutan PO yang sudah disetujui — tanpa approval Regional ulang
                    'source' => 'susulan',
                    'parent_po_id' => $batch->purchaseOrder->id,
                    'approved_by' => $batch->produced_by,
                    'approved_at' => now(),
                ]);

                foreach ($shortfalls as $ingredientId => $short) {
                    $backorder->items()->create([
                        'ingredient_id' => $ingredientId,
                        'qty_diminta' => $short,
                        'qty_disetujui' => $short,
                        'unit_price' => $batch->purchaseOrder->items->firstWhere('ingredient_id', $ingredientId)?->unit_price,   // harga PO asal
                    ]);
                }
            }
        });

        ActivityLogger::log('production.finished', "Menyelesaikan produksi {$batch->batch_no}", $batch, [
            'items' => count($itemsProduced),
            'kekurangan' => $shortfalls ? self::SHORTFALL_REASONS[$shortfallReason] : null,
        ]);

        if ($backorder) {
            ActivityLogger::log('production.backorder', "Membuat PO susulan {$backorder->po_no} untuk kekurangan {$batch->batch_no}", $backorder, ['po_asal' => $batch->purchaseOrder->po_no]);
        }

        return $batch->fresh('items.ingredient');
    }

    /**
     * Batalkan batch yang masih berjalan (belum ada stok masuk). PO (bila ada) kembali ke
     * Order Masuk supaya bisa dimulai ulang.
     */
    public function cancel(ProductionBatch $batch, User $by, string $reasonKey, ?string $note): ProductionBatch
    {
        if ($batch->status !== 'diproses') {
            throw new RuntimeException('Hanya batch yang masih diproses yang bisa dibatalkan.');
        }

        if (! array_key_exists($reasonKey, self::CANCEL_REASONS)) {
            throw new RuntimeException('Alasan pembatalan tidak valid.');
        }

        $note = trim((string) $note);

        if ($reasonKey === 'lainnya' && $note === '') {
            throw new RuntimeException('Keterangan wajib diisi untuk alasan "Lainnya".');
        }

        DB::transaction(function () use ($batch, $by, $reasonKey, $note) {
            $this->lockRunning($batch, 'Batch ini sudah selesai atau dibatalkan.');

            $batch->update([
                'status' => 'dibatalkan',
                'cancel_reason' => $reasonKey,
                'cancel_note' => $note !== '' ? $note : null,
                'cancelled_by' => $by->id,
                'cancelled_at' => now(),
            ]);

            $batch->purchaseOrder?->update(['status' => 'disetujui_spv']);
        });

        ActivityLogger::log('production.cancelled', "Membatalkan batch {$batch->batch_no}: ".self::CANCEL_REASONS[$reasonKey].($note !== '' ? " ({$note})" : ''), $batch, ['alasan' => $reasonKey], $by);

        return $batch->fresh();
    }

    /**
     * Lepas batch SELESAI yang belum dikemas (jalan keluar bila hasilnya hilang / PO berubah): batch ditandai
     * dibatalkan, PO kembali ke Order Masuk (tanpa approval ulang), cadangan stoknya dilepas. Sisa hasil di
     * gudang TIDAK diubah — menjadi stok bebas. Paket yang masih `menunggu` (belum ada barang dikemas) dihapus.
     */
    public function release(ProductionBatch $batch, User $by, string $reasonKey, ?string $note): ProductionBatch
    {
        if (! array_key_exists($reasonKey, self::RELEASE_REASONS)) {
            throw new RuntimeException('Alasan pelepasan tidak valid.');
        }

        $note = trim((string) $note);

        if ($reasonKey === 'lainnya' && $note === '') {
            throw new RuntimeException('Keterangan wajib diisi untuk alasan "Lainnya".');
        }

        $packingRemoved = false;

        DB::transaction(function () use ($batch, $by, $reasonKey, $note, &$packingRemoved) {
            $locked = ProductionBatch::whereKey($batch->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'selesai') {
                throw new RuntimeException('Hanya batch yang sudah selesai yang bisa dilepas.');
            }

            if ($locked->kind === 'stok') {
                throw new RuntimeException('Batch produksi stok tidak mencadangkan apa pun, tidak perlu dilepas.');
            }

            $packing = $locked->packingOrder;

            if ($packing && $packing->status !== 'menunggu') {
                throw new RuntimeException('Batch ini sudah dikemas — tidak bisa dilepas. Selesaikan lewat QC / pemusnahan.');
            }

            if ($packing) {
                $packing->items()->delete();
                $packing->delete();
                $packingRemoved = true;
            }

            $locked->update([
                'status' => 'dibatalkan',
                'cancel_reason' => 'dilepas_'.$reasonKey,
                'cancel_note' => $note !== '' ? $note : null,
                'cancelled_by' => $by->id,
                'cancelled_at' => now(),
            ]);

            $locked->purchaseOrder?->update(['status' => 'disetujui_spv']);
        });

        ActivityLogger::log(
            'production.released',
            "Melepas batch selesai {$batch->batch_no}: ".self::RELEASE_REASONS[$reasonKey].($note !== '' ? " ({$note})" : ''),
            $batch,
            ['alasan' => $reasonKey, 'po_no' => $batch->purchaseOrder?->po_no, 'paket_menunggu_dihapus' => $packingRemoved],
            $by
        );

        return $batch->fresh();
    }

    /** Kunci baris batch dan pastikan masih `diproses` (cegah dobel klik / halaman basi menggandakan stok). */
    private function lockRunning(ProductionBatch $batch, string $message): void
    {
        $status = ProductionBatch::whereKey($batch->id)->lockForUpdate()->value('status');

        if ($status !== 'diproses') {
            throw new RuntimeException($message);
        }
    }

    /** Kunci PO dan pastikan masih menunggu produksi tanpa batch aktif (cegah dua batch untuk satu PO). */
    private function lockPurchaseOrderForStart(PurchaseOrder $purchaseOrder): void
    {
        $po = PurchaseOrder::whereKey($purchaseOrder->id)->lockForUpdate()->firstOrFail();

        if ($po->status !== 'disetujui_spv' || $po->productionBatch()->exists()) {
            throw new RuntimeException('PO ini sudah punya batch produksi.');
        }
    }

    /**
     * Saran produksi stok: bahan yang stok layak kemasnya di bawah minimum, sebanyak
     * (target harian × hari) − stok layak. Kosong bila tidak ada target/minimum.
     *
     * @return list<array{ingredient_id:int, name:string, unit:string, usable:float, min:float, qty:float}>
     */
    public function stockSuggestions(): array
    {
        $produksi = Company::firstForOperationalRole('produksi');

        if (! $produksi) {
            return [];
        }

        $days = max(1, (int) config('production.stock_days'));

        return ProductionSetting::with('ingredient')
            ->where('target_daily_qty', '>', 0)
            ->get()
            ->filter(fn ($s) => $s->ingredient->is_active)
            ->map(function ($s) use ($produksi, $days) {
                $usable = $this->lots->usableQty($produksi->id, $s->ingredient_id);
                $want = (float) $s->target_daily_qty * $days;

                return [
                    'ingredient_id' => $s->ingredient_id,
                    'name' => $s->ingredient->name,
                    'unit' => $s->ingredient->unit,
                    'usable' => $usable,
                    'min' => (float) $s->min_stock_qty,
                    'qty' => max(0.0, ceil($want - $usable)),
                ];
            })
            ->filter(fn ($r) => $r['usable'] < $r['min'] && $r['qty'] > 0)
            ->sortBy('usable')
            ->values()
            ->all();
    }

    /** @return array<int, float> [ingredient_id => jumlah rencana] dari PO, atau dari rencana produksi stok. */
    public function plannedQuantities(ProductionBatch $batch): array
    {
        if ($batch->purchase_order_id) {
            return $batch->purchaseOrder->items
                ->mapWithKeys(fn ($i) => [$i->ingredient_id => (float) ($i->qty_disetujui ?? $i->qty_diminta)])->all();
        }

        return collect($batch->plan_items ?? [])->mapWithKeys(fn ($p) => [(int) $p['ingredient_id'] => (float) $p['qty']])->all();
    }

    /** Tanggal kedaluwarsa: input petugas, atau default dari masa simpan bahan; null bila bahan tidak kedaluwarsa. */
    private function resolveExpiry(Ingredient $ingredient, ?string $given): ?Carbon
    {
        if ($given) {
            $date = Carbon::parse($given)->startOfDay();

            if ($date->lt(now()->startOfDay())) {
                throw new RuntimeException("Tanggal kedaluwarsa {$ingredient->name} tidak boleh di masa lalu.");
            }

            return $date;
        }

        return $ingredient->track_expiry && $ingredient->shelf_life_days
            ? now()->startOfDay()->addDays($ingredient->shelf_life_days)
            : null;
    }

    protected function generateBatchNo(string $prefix): string
    {
        $date = now()->format('Ymd');

        do {
            $batchNo = $prefix.'-'.$date.'-'.Str::upper(Str::random(4));
        } while (ProductionBatch::where('batch_no', $batchNo)->exists());

        return $batchNo;
    }

    private function fmt(float $v): string
    {
        return rtrim(rtrim(number_format($v, 4, ',', '.'), '0'), ',');
    }
}
