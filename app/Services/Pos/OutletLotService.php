<?php

namespace App\Services\Pos;

use App\Models\DeliveryInvoice;
use App\Models\Ingredient;
use App\Models\IngredientStock;
use App\Models\Outlet;
use App\Models\OutletStockLot;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\IdempotencyService;
use App\Services\Stk\InventoryLedgerService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Stok outlet. Semua perubahan stok bahan outlet lewat sini (increase / decrease / setStock / discard)
 * supaya `ingredient_stocks.current_stock` dan lot (hanya untuk item yang mencatat kedaluwarsa) selalu
 * sinkron. Item tanpa kedaluwarsa (cup, tisu, dll.) hanya mengubah total stok, tanpa lot.
 *
 * Penjualan memakai FEFO: lot yang belum kedaluwarsa dulu (terdekat kedaluwarsa lebih awal); lot yang SUDAH
 * kedaluwarsa tidak dipakai kecuali stok layak habis — supaya terlihat dan dibuang, bukan "tersamar".
 */
class OutletLotService
{
    public const DISCARD_REASONS = [
        'kedaluwarsa' => 'Kedaluwarsa',
        'rusak' => 'Rusak / tercemar',
        'lainnya' => 'Lainnya',
    ];

    public const ADMIN_REASONS = [
        'stok_awal' => 'Stok awal outlet',
        'stock_opname' => 'Stock opname / hitung fisik',
        'koreksi_selisih' => 'Koreksi salah catat',
        'tambahan_pusat' => 'Tambahan / transfer manual dari Pusat',
        'rusak_susut' => 'Barang rusak / susut',
        'lainnya' => 'Lainnya',
    ];

    /** @var array<int, bool> */
    private array $trackedCache = [];

    public function isTracked(int $ingredientId): bool
    {
        return $this->trackedCache[$ingredientId] ??= (bool) Ingredient::whereKey($ingredientId)->value('track_expiry');
    }

    /** Tambah stok outlet; untuk item berkedaluwarsa sekaligus membuat lot. */
    public function increase(
        int $outletId,
        int $ingredientId,
        float $qty,
        string $lotNo = 'MANUAL',
        string $source = 'manual',
        ?Carbon $expiry = null,
        ?int $warehouseLotId = null,
        ?int $invoiceId = null,
        ?Carbon $at = null,
    ): ?OutletStockLot {
        $tracked = $this->isTracked($ingredientId);
        $stock = $this->lockedStock($outletId, $ingredientId);

        if ($tracked) {
            $this->reconcile($stock);
        }

        $stock->increment('current_stock', $qty);

        if (! $tracked) {
            return null;
        }

        return OutletStockLot::create([
            'outlet_id' => $outletId,
            'ingredient_id' => $ingredientId,
            'lot_no' => $lotNo,
            'source' => $source,
            'expiry_date' => $expiry?->toDateString(),
            'qty_received' => $qty,
            'qty_remaining' => $qty,
            'warehouse_stock_lot_id' => $warehouseLotId,
            'delivery_invoice_id' => $invoiceId,
            'received_at' => $at ?? now(),
        ]);
    }

    /**
     * Kurangi stok outlet (penjualan, retur). Stok boleh menjadi negatif seperti sebelumnya; lot hanya
     * berkurang sebanyak yang ada. `$expiredFirst` dipakai retur "kedaluwarsa" untuk mengeluarkan lot lewat tanggal dulu.
     */
    public function decrease(int $outletId, int $ingredientId, float $qty, bool $expiredFirst = false): void
    {
        $tracked = $this->isTracked($ingredientId);
        $stock = $this->lockedStock($outletId, $ingredientId);

        if ($tracked) {
            $this->reconcile($stock);
            $this->takeFromLots($outletId, $ingredientId, $qty, $expiredFirst);
        }

        $stock->decrement('current_stock', $qty);
    }

    /** Samakan stok dengan hitungan fisik (closing stock / koreksi admin). Kembali: selisih yang diterapkan. */
    public function setStock(int $outletId, int $ingredientId, float $counted, ?Carbon $expiry = null, string $lotNoPrefix = 'KOREKSI'): float
    {
        $stock = $this->lockedStock($outletId, $ingredientId);
        $delta = round($counted - (float) $stock->current_stock, 4);

        if ($delta == 0.0) {
            return 0.0;
        }

        if (! $this->isTracked($ingredientId)) {
            $stock->update(['current_stock' => $counted]);

            return $delta;
        }

        $this->reconcile($stock);

        if ($delta > 0) {
            $stock->increment('current_stock', $delta);
            OutletStockLot::create([
                'outlet_id' => $outletId, 'ingredient_id' => $ingredientId, 'lot_no' => $lotNoPrefix.'-'.now()->format('Ymd'),
                'source' => 'rekonsiliasi', 'expiry_date' => $expiry?->toDateString(),
                'qty_received' => $delta, 'qty_remaining' => $delta, 'received_at' => now(),
            ]);
        } else {
            // Hitungan fisik mencakup barang kedaluwarsa juga: yang kurang diambil dari lot terlama dulu.
            $this->takeFromLots($outletId, $ingredientId, -$delta, true);
            $stock->decrement('current_stock', -$delta);
        }

        return $delta;
    }

    /**
     * Input stok awal/tambahan (`mode = add`) atau set stok fisik (`mode = set`) langsung oleh Admin Pusat.
     */
    public function adminUpdateStock(
        Outlet $outlet,
        Ingredient $ingredient,
        string $mode,
        float $qty,
        string $reasonKey,
        ?string $note,
        User $by,
        ?Carbon $expiry = null,
        ?string $lotNo = null,
        ?float $expectedCurrentStock = null,
        ?string $idempotencyKey = null,
        ?float $totalPrice = null,
        ?string $invoiceCode = null,
    ): StockMovement {
        if (! in_array($mode, ['add', 'set'], true)) {
            throw new RuntimeException('Mode pembaruan stok tidak valid.');
        }

        if (! array_key_exists($reasonKey, self::ADMIN_REASONS)) {
            throw new RuntimeException('Alasan perubahan stok tidak valid.');
        }

        $note = trim((string) $note);
        $cleanInvoiceCode = trim((string) $invoiceCode);
        $cleanInvoiceCode = $cleanInvoiceCode === '' ? null : $cleanInvoiceCode;

        if ($cleanInvoiceCode !== null && preg_match('/^[A-Za-z0-9]+$/', $cleanInvoiceCode) !== 1) {
            throw new RuntimeException('Kode invoice harus berupa karakter alfanumerik (huruf dan angka).');
        }

        if ($reasonKey === 'lainnya' && $note === '') {
            throw new RuntimeException('Keterangan wajib diisi untuk alasan "Lainnya".');
        }

        if ($mode === 'add' && $qty <= 0) {
            throw new RuntimeException('Jumlah stok yang ditambahkan harus lebih dari 0.');
        }

        if ($mode === 'set' && $qty < 0) {
            throw new RuntimeException('Stok fisik tidak boleh negatif.');
        }

        if ($mode === 'add' && ($totalPrice === null || $totalPrice < 0)) {
            throw new RuntimeException('Harga total wajib diisi dan tidak boleh negatif untuk stok yang ditambahkan.');
        }

        $totalPrice = $totalPrice === null ? null : round($totalPrice, 2);

        $scope = "admin.outlet-stock:outlet:{$outlet->id}:ingredient:{$ingredient->id}";
        $payload = [
            'outlet_id' => $outlet->id,
            'ingredient_id' => $ingredient->id,
            'mode' => $mode,
            'qty' => $qty,
            'reason' => $reasonKey,
            'note' => $note,
            'invoice_code' => $cleanInvoiceCode,
            'expiry' => $expiry?->toDateString(),
            'lot_no' => $lotNo,
            'total_price' => $mode === 'add' ? $totalPrice : null,
        ];

        $outcome = app(IdempotencyService::class)->run($scope, $idempotencyKey, $payload, function () use ($outlet, $ingredient, $mode, $qty, $reasonKey, $note, $cleanInvoiceCode, $by, $expiry, $lotNo, $expectedCurrentStock, $totalPrice) {
            $stock = $this->lockedStock($outlet->id, $ingredient->id);

            if ($expectedCurrentStock !== null && abs((float) $stock->current_stock - $expectedCurrentStock) > 1e-6) {
                throw new RuntimeException('Stok sistem sudah berubah sejak form dibuka — muat ulang halaman lalu ulangi pembaruan.');
            }

            $willIncrease = $mode === 'add' || $qty > (float) $stock->current_stock + 1e-9;
            $lotExpiry = $willIncrease ? $this->resolveIncomingExpiry($ingredient, $expiry) : null;

            if ($mode === 'add') {
                $cleanLot = trim((string) $lotNo);
                $finalLot = $cleanLot !== '' ? $cleanLot : ($reasonKey === 'stok_awal' ? 'STOK-AWAL' : 'ADMIN-'.now()->format('Ymd'));
                $source = $reasonKey === 'stok_awal' ? 'stok_awal' : 'manual';

                $this->increase($outlet->id, $ingredient->id, $qty, $finalLot, $source, $lotExpiry);
                $delta = $qty;
                $type = 'masuk_manual';
            } else {
                $delta = $this->setStock($outlet->id, $ingredient->id, $qty, $lotExpiry, 'KOREKSI-ADM');

                if ($delta == 0.0) {
                    throw new RuntimeException('Stok fisik sama dengan stok sistem (tidak ada perubahan).');
                }

                $type = 'penyesuaian_admin';
            }

            $movement = app(InventoryLedgerService::class)->recordMovement([
                'outlet_id' => $outlet->id,
                'ingredient_id' => $ingredient->id,
                'type' => $type,
                'qty' => $delta,
                'unit_cost' => $mode === 'add' ? round($totalPrice / $delta, 4) : null,
                'total_cost' => $mode === 'add' ? round($totalPrice, 2) : null,
                'ref_type' => 'admin_adjustment',
                'ref_id' => $by->id,
                'invoice_code' => $cleanInvoiceCode,
                'note' => self::ADMIN_REASONS[$reasonKey].($note !== '' ? ': '.$note : ''),
                'created_at' => now(),
            ]);

            return [
                'result' => $movement,
                'resource_type' => StockMovement::class,
                'resource_id' => $movement->id,
                'response' => ['movement_id' => $movement->id],
            ];
        });

        if ($outcome['replayed']) {
            return StockMovement::findOrFail($outcome['response']['movement_id']);
        }

        /** @var StockMovement $movement */
        $movement = $outcome['result'];

        $delta = (float) $movement->qty;
        $fmtDelta = ($delta > 0 ? '+' : '').rtrim(rtrim(number_format($delta, 4, ',', '.'), '0'), ',');
        ActivityLogger::log(
            'outlet.stock_adjusted',
            "Memperbarui stok {$ingredient->name} di {$outlet->name}: {$fmtDelta} {$ingredient->unit} ({$movement->note})",
            $movement,
            [
                'outlet' => $outlet->name,
                'bahan' => $ingredient->name,
                'mode' => $mode,
                'selisih' => $delta,
                'invoice_code' => $movement->invoice_code,
            ],
            $by
        );

        return $movement;
    }

    /**
     * Input stok masuk langsung dari aplikasi kasir POS (menambah stok outlet segera beserta lot kedaluwarsa bila perlu).
     *
     * @param  array<int, array{ingredient_id: int|string, qty: int|float|string, total_price: int|float|string, expiry_date?: ?string, lot_no?: ?string}>  $items
     * @return list<StockMovement>
     */
    public function recordIncoming(Outlet $outlet, array $items, ?string $note, User $by): array
    {
        if ($items === []) {
            throw new RuntimeException('Isi jumlah masuk minimal untuk satu bahan.');
        }

        $ingredients = Ingredient::whereIn('id', collect($items)->pluck('ingredient_id'))
            ->where('is_active', true)
            ->get()
            ->keyBy('id');

        $seen = [];
        $prepared = [];
        $cleanNote = trim((string) $note);

        foreach ($items as $row) {
            $ingredient = $ingredients[$row['ingredient_id']] ?? null;

            if (! $ingredient) {
                throw new RuntimeException('Ada bahan yang tidak ditemukan atau sudah nonaktif.');
            }

            if (isset($seen[$ingredient->id])) {
                throw new RuntimeException("{$ingredient->name} diisi lebih dari satu kali.");
            }
            $seen[$ingredient->id] = true;

            $qty = (float) $row['qty'];
            $totalPrice = is_numeric($row['total_price'] ?? null) ? (float) $row['total_price'] : -1;

            if ($qty <= 0) {
                throw new RuntimeException("Jumlah {$ingredient->name} harus lebih dari 0.");
            }

            if ($totalPrice < 0) {
                throw new RuntimeException("Harga total {$ingredient->name} wajib diisi dan tidak boleh negatif.");
            }

            $expiry = ! empty($row['expiry_date']) ? Carbon::parse($row['expiry_date']) : null;
            $lotExpiry = $this->resolveIncomingExpiry($ingredient, $expiry);
            $cleanLot = trim((string) ($row['lot_no'] ?? ''));

            $prepared[] = [
                'ingredient' => $ingredient,
                'qty' => $qty,
                'total_price' => round($totalPrice, 2),
                'expiry' => $lotExpiry,
                'lot_no' => $cleanLot !== '' ? $cleanLot : 'MASUK-'.now()->format('Ymd'),
            ];
        }

        $movements = DB::transaction(function () use ($outlet, $prepared, $cleanNote, $by) {
            $created = [];

            foreach ($prepared as $entry) {
                /** @var Ingredient $ingredient */
                $ingredient = $entry['ingredient'];

                $this->increase(
                    $outlet->id,
                    $ingredient->id,
                    $entry['qty'],
                    $entry['lot_no'],
                    'stok_masuk',
                    $entry['expiry'],
                );

                $created[] = app(InventoryLedgerService::class)->recordMovement([
                    'outlet_id' => $outlet->id,
                    'ingredient_id' => $ingredient->id,
                    'type' => 'masuk_manual',
                    'qty' => $entry['qty'],
                    'unit_cost' => round($entry['total_price'] / $entry['qty'], 4),
                    'total_cost' => $entry['total_price'],
                    'ref_type' => 'pos_incoming',
                    'ref_id' => $by->id,
                    'note' => $cleanNote !== '' ? $cleanNote : 'Stok masuk dari POS',
                    'created_at' => now(),
                ]);
            }

            return $created;
        });

        $summary = collect($prepared)
            ->map(fn (array $e): string => $e['ingredient']->name.' +'.rtrim(rtrim(number_format($e['qty'], 4, ',', '.'), '0'), ',').' '.$e['ingredient']->unit)
            ->all();

        ActivityLogger::log(
            'outlet.incoming_stock',
            "Input stok masuk di {$outlet->name} (".count($movements).' bahan)'.($cleanNote !== '' ? ": {$cleanNote}" : ''),
            $movements[0],
            ['outlet' => $outlet->name, 'bahan' => $summary, 'catatan' => $cleanNote ?: null],
            $by
        );

        return $movements;
    }

    private function resolveIncomingExpiry(Ingredient $ingredient, ?Carbon $expiry): ?Carbon
    {
        if (! $ingredient->track_expiry) {
            return null;
        }

        $lotExpiry = $expiry?->copy()->startOfDay()
            ?? ($ingredient->shelf_life_days ? now()->startOfDay()->addDays($ingredient->shelf_life_days) : null);

        if (! $lotExpiry) {
            throw new RuntimeException("Tanggal kedaluwarsa {$ingredient->name} wajib diisi untuk stok yang ditambahkan.");
        }

        if ($lotExpiry->lt(now()->startOfDay())) {
            throw new RuntimeException("Tanggal kedaluwarsa {$ingredient->name} tidak boleh di masa lalu.");
        }

        return $lotExpiry;
    }

    /** Buang sebagian/seluruh sisa satu lot outlet (susut kedaluwarsa/rusak). */
    public function discard(OutletStockLot $lot, float $qty, string $reasonKey, ?string $note, User $by): StockMovement
    {
        if (! array_key_exists($reasonKey, self::DISCARD_REASONS)) {
            throw new RuntimeException('Alasan pembuangan tidak valid.');
        }

        $note = trim((string) $note);

        if ($reasonKey === 'lainnya' && $note === '') {
            throw new RuntimeException('Keterangan wajib diisi untuk alasan "Lainnya".');
        }

        if ($qty <= 0) {
            throw new RuntimeException('Jumlah yang dibuang harus lebih dari 0.');
        }

        if ($reasonKey === 'kedaluwarsa' && ! ($lot->expiry_date && $lot->expiry_date->lt(now()->startOfDay()))) {
            throw new RuntimeException('Lot ini belum kedaluwarsa — pilih alasan lain.');
        }

        $movement = DB::transaction(function () use ($lot, $qty, $reasonKey, $note) {
            $fresh = OutletStockLot::whereKey($lot->id)->lockForUpdate()->firstOrFail();

            if ($qty > (float) $fresh->qty_remaining + 1e-9) {
                throw new RuntimeException('Jumlah melebihi sisa lot.');
            }

            $stock = $this->lockedStock($fresh->outlet_id, $fresh->ingredient_id);
            $fresh->decrement('qty_remaining', $qty);
            $stock->decrement('current_stock', $qty);

            return app(InventoryLedgerService::class)->recordMovement([
                'outlet_id' => $fresh->outlet_id,
                'ingredient_id' => $fresh->ingredient_id,
                'type' => 'buang',
                'qty' => -$qty,
                'ref_type' => 'outlet_stock_lots',
                'ref_id' => $fresh->id,
                'note' => 'Dibuang ('.self::DISCARD_REASONS[$reasonKey].") — lot {$fresh->lot_no}".($note !== '' ? ": {$note}" : ''),
                'created_at' => now(),
            ]);
        });

        $lot->loadMissing('ingredient', 'outlet');
        ActivityLogger::log(
            'outlet.discarded',
            "Membuang {$lot->ingredient->name} lot {$lot->lot_no} di {$lot->outlet->name}: ".rtrim(rtrim(number_format($qty, 4, ',', '.'), '0'), ',')." {$lot->ingredient->unit} (".self::DISCARD_REASONS[$reasonKey].')',
            $movement,
            ['lot' => $lot->lot_no, 'jumlah' => $qty, 'alasan' => $reasonKey],
            $by
        );

        return $movement;
    }

    /** Stok layak (belum kedaluwarsa) per bahan di satu outlet — untuk tampilan. */
    public function expiredQty(int $outletId, int $ingredientId): float
    {
        return (float) OutletStockLot::where('outlet_id', $outletId)->where('ingredient_id', $ingredientId)
            ->where('qty_remaining', '>', 0)->whereNotNull('expiry_date')->where('expiry_date', '<', now()->toDateString())->sum('qty_remaining');
    }

    /**
     * Bangun ulang seluruh lot outlet dari riwayat (invoice disetujui + lot gudang yang dikirim) dan stok
     * saat ini: yang tersisa dianggap lot TERBARU (FEFO ≈ yang tertua habis duluan); sisa tanpa riwayat
     * menjadi lot "stok awal" tanpa kedaluwarsa. Dipakai migrasi data lama dan data dummy.
     */
    public function rebuildAll(): int
    {
        OutletStockLot::query()->delete();
        $this->trackedCache = [];
        $created = 0;
        $tracked = Ingredient::where('track_expiry', true)->pluck('id');

        foreach (IngredientStock::whereIn('ingredient_id', $tracked)->where('current_stock', '>', 0)->get() as $stock) {
            $remaining = (float) $stock->current_stock;

            foreach (array_reverse($this->receiptChunks($stock->outlet_id, $stock->ingredient_id)) as $chunk) {
                if ($remaining <= 0.0001) {
                    break;
                }

                $take = min($chunk['qty'], $remaining);
                OutletStockLot::create([
                    'outlet_id' => $stock->outlet_id,
                    'ingredient_id' => $stock->ingredient_id,
                    'lot_no' => $chunk['lot_no'],
                    'source' => 'pengiriman',
                    'expiry_date' => $chunk['expiry'],
                    'qty_received' => $chunk['qty'],
                    'qty_remaining' => $take,
                    'warehouse_stock_lot_id' => $chunk['warehouse_lot_id'],
                    'delivery_invoice_id' => $chunk['invoice_id'],
                    'received_at' => $chunk['at'],
                ]);
                $remaining = round($remaining - $take, 4);
                $created++;
            }

            if ($remaining > 0.0001) {
                OutletStockLot::create([
                    'outlet_id' => $stock->outlet_id, 'ingredient_id' => $stock->ingredient_id, 'lot_no' => 'STOK-AWAL', 'source' => 'stok_awal',
                    'qty_received' => $remaining, 'qty_remaining' => $remaining, 'received_at' => now(),
                ]);
                $created++;
            }
        }

        return $created;
    }

    /**
     * Penerimaan bahan di outlet berurutan waktu, dipecah per lot gudang asal bila invoice tertaut pengiriman.
     *
     * @return list<array{qty: float, lot_no: string, expiry: ?string, warehouse_lot_id: ?int, invoice_id: int, at: mixed}>
     */
    public function receiptChunks(int $outletId, int $ingredientId): array
    {
        $invoices = DeliveryInvoice::where('outlet_id', $outletId)->whereNotNull('stock_posted_at')
            ->whereHas('items', fn ($q) => $q->where('ingredient_id', $ingredientId)->where('qty_posted', '>', 0))
            ->with(['items' => fn ($q) => $q->where('ingredient_id', $ingredientId), 'shipment.packingOrder.items' => fn ($q) => $q->where('ingredient_id', $ingredientId), 'shipment.packingOrder.items.lots.lot'])
            ->orderBy('stock_posted_at')->orderBy('id')->get();

        $chunks = [];

        foreach ($invoices as $invoice) {
            array_push($chunks, ...$this->invoiceChunks($invoice, $ingredientId));
        }

        return $chunks;
    }

    /**
     * Pecahan lot dari satu invoice untuk satu bahan: jumlah yang MASUK STOK outlet (`$qty`, bawaan = `qty_posted`)
     * dibagi proporsional ke lot gudang yang dikemas (kedaluwarsa ikut); tanpa pengiriman SCM → satu lot "MANUAL"
     * tanpa kedaluwarsa. Total pecahan = `$qty`.
     *
     * @return list<array{qty: float, lot_no: string, expiry: ?string, warehouse_lot_id: ?int, invoice_id: int, at: mixed}>
     */
    public function invoiceChunks(DeliveryInvoice $invoice, int $ingredientId, ?float $qty = null): array
    {
        $invoice->loadMissing('items', 'shipment.packingOrder.items.lots.lot');
        $qtyReal = $qty ?? (float) $invoice->items->where('ingredient_id', $ingredientId)->sum('qty_posted');

        if ($qtyReal <= 0) {
            return [];
        }

        $at = $invoice->stock_posted_at ?? $invoice->approved_at ?? $invoice->created_at;
        $allocations = $invoice->shipment?->packingOrder?->items->where('ingredient_id', $ingredientId)->flatMap(fn ($i) => $i->lots)->values() ?? collect();
        $allocated = (float) $allocations->sum('qty');

        if ($allocated <= 0) {
            return [['qty' => $qtyReal, 'lot_no' => 'MANUAL-'.$invoice->invoice_no, 'expiry' => null, 'warehouse_lot_id' => null, 'invoice_id' => $invoice->id, 'at' => $at]];
        }

        $chunks = [];
        $assigned = 0.0;

        foreach ($allocations->values() as $i => $alloc) {
            $isLast = $i === $allocations->count() - 1;
            $qty = $isLast ? round($qtyReal - $assigned, 4) : round((float) $alloc->qty / $allocated * $qtyReal, 4);
            $assigned += $qty;

            if ($qty <= 0) {
                continue;
            }

            $chunks[] = [
                'qty' => $qty,
                'lot_no' => $alloc->lot?->lot_no ?? 'SJ-'.$invoice->invoice_no,
                'expiry' => $alloc->expiry_date?->toDateString(),
                'warehouse_lot_id' => $alloc->warehouse_stock_lot_id,
                'invoice_id' => $invoice->id,
                'at' => $at,
            ];
        }

        return $chunks;
    }

    /** Ambil dari lot: belum-kedaluwarsa FEFO dulu, lalu yang kedaluwarsa (atau terbalik bila `$expiredFirst`). */
    private function takeFromLots(int $outletId, int $ingredientId, float $qty, bool $expiredFirst): void
    {
        $today = now()->toDateString();
        $lots = OutletStockLot::where('outlet_id', $outletId)->where('ingredient_id', $ingredientId)->where('qty_remaining', '>', 0)
            ->orderByRaw('(expiry_date is not null and expiry_date < ?) '.($expiredFirst ? 'desc' : 'asc'), [$today])
            ->orderByRaw('expiry_date is null')
            ->orderBy('expiry_date')->orderBy('received_at')->orderBy('id')
            ->lockForUpdate()->get();

        $left = $qty;

        foreach ($lots as $lot) {
            if ($left <= 1e-9) {
                break;
            }

            $take = round(min((float) $lot->qty_remaining, $left), 4);
            $lot->decrement('qty_remaining', $take);
            $left = round($left - $take, 4);
        }
    }

    /** Jaga invarian: lot menutup stok yang ada (kurang → lot rekonsiliasi; lebih → kurangi lot). */
    private function reconcile(IngredientStock $stock): void
    {
        $lotSum = (float) OutletStockLot::where('outlet_id', $stock->outlet_id)->where('ingredient_id', $stock->ingredient_id)->sum('qty_remaining');
        $stockQty = max(0.0, (float) $stock->current_stock);
        $gap = round($stockQty - $lotSum, 4);

        if ($gap > 0.0001) {
            OutletStockLot::create([
                'outlet_id' => $stock->outlet_id, 'ingredient_id' => $stock->ingredient_id, 'lot_no' => 'REKONSILIASI', 'source' => 'rekonsiliasi',
                'qty_received' => $gap, 'qty_remaining' => $gap, 'received_at' => now(),
            ]);
        } elseif ($gap < -0.0001) {
            $this->takeFromLots($stock->outlet_id, $stock->ingredient_id, -$gap, true);
        }
    }

    private function lockedStock(int $outletId, int $ingredientId): IngredientStock
    {
        IngredientStock::insertOrIgnore([
            'outlet_id' => $outletId,
            'ingredient_id' => $ingredientId,
            'current_stock' => 0,
        ]);

        return IngredientStock::where('outlet_id', $outletId)
            ->where('ingredient_id', $ingredientId)
            ->lockForUpdate()
            ->firstOrFail();
    }
}
