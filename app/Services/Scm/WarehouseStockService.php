<?php

namespace App\Services\Scm;

use App\Models\Company;
use App\Models\Ingredient;
use App\Models\User;
use App\Models\WarehouseStock;
use App\Models\WarehouseStockLot;
use App\Models\WarehouseStockMovement;
use App\Services\ActivityLogger;
use App\Services\IdempotencyService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Koreksi stok gudang PT Produksi (stock opname) dan pembuangan lot. Pola koreksi:
 * petugas memasukkan STOK FISIK hasil hitung, sistem menghitung selisihnya terhadap
 * stok sistem dan mencatatnya sebagai gerakan `penyesuaian` — alasan wajib dan pelaku
 * tercatat. Pembuangan lot (kedaluwarsa/rusak) dicatat sebagai gerakan `buang` per lot.
 */
class WarehouseStockService
{
    public const REASONS = [
        'stock_opname' => 'Stock opname (hasil hitung fisik)',
        'rusak_susut' => 'Barang rusak / susut',
        'salah_catat' => 'Koreksi salah catat',
        'lainnya' => 'Lainnya',
    ];

    public const DISCARD_REASONS = [
        'kedaluwarsa' => 'Kedaluwarsa',
        'rusak' => 'Rusak / tercemar',
        'lainnya' => 'Lainnya',
    ];

    /**
     * @param  ?Carbon  $expiry  kedaluwarsa lot koreksi bila stok BERTAMBAH dan bahan mencatat kedaluwarsa
     *                           (kosong → masa simpan bahan dari hari ini; tanpa masa simpan → ditolak).
     * @param  bool  $confirmReserved  setujui koreksi yang membuat stok layak kemas lebih kecil dari cadangan batch
     *                                 selesai-belum-dikemas (batch itu jadi tak bisa dikemas sampai dilepas).
     */
    public function adjust(Ingredient $ingredient, float $countedQty, string $reasonKey, ?string $note, User $by, ?Carbon $expiry = null, bool $confirmReserved = false, ?float $expectedCurrentStock = null, ?string $idempotencyKey = null): WarehouseStockMovement
    {
        if ($countedQty < 0) {
            throw new RuntimeException('Stok fisik tidak boleh negatif.');
        }

        if (! array_key_exists($reasonKey, self::REASONS)) {
            throw new RuntimeException('Alasan koreksi tidak valid.');
        }

        $note = trim((string) $note);

        if ($reasonKey === 'lainnya' && $note === '') {
            throw new RuntimeException('Keterangan wajib diisi untuk alasan "Lainnya".');
        }

        $produksi = Company::firstForOperationalRole('produksi');

        if (! $produksi) {
            throw new RuntimeException('PT Produksi belum terdaftar di sistem.');
        }

        $conflict = null;
        $scope = "admin.warehouse-stock:company:{$produksi->id}:ingredient:{$ingredient->id}";
        $payload = [
            'company_id' => $produksi->id,
            'ingredient_id' => $ingredient->id,
            'counted_qty' => $countedQty,
            'reason' => $reasonKey,
            'note' => $note,
            'expiry' => $expiry?->toDateString(),
            'confirm_reserved' => $confirmReserved,
        ];

        $outcome = app(IdempotencyService::class)->run($scope, $idempotencyKey, $payload, function () use ($ingredient, $countedQty, $reasonKey, $note, $by, $produksi, $expiry, $confirmReserved, $expectedCurrentStock, &$conflict) {
            WarehouseStock::insertOrIgnore([
                'company_id' => $produksi->id,
                'ingredient_id' => $ingredient->id,
                'current_stock' => 0,
            ]);
            $stock = WarehouseStock::where('company_id', $produksi->id)
                ->where('ingredient_id', $ingredient->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($expectedCurrentStock !== null && abs((float) $stock->current_stock - $expectedCurrentStock) > 1e-6) {
                throw new RuntimeException('Stok gudang sudah berubah sejak form dibuka — muat ulang halaman lalu ulangi koreksi.');
            }

            if (round($countedQty - (float) $stock->current_stock, 4) == 0.0) {
                throw new RuntimeException('Stok fisik sama dengan stok sistem — tidak ada yang perlu dikoreksi.');
            }

            $lots = app(WarehouseLotService::class);
            $delta = round($countedQty - (float) $stock->current_stock, 4);

            $lotExpiry = null;

            if ($delta > 0 && $ingredient->track_expiry) {
                $lotExpiry = $expiry?->copy()->startOfDay()
                    ?? ($ingredient->shelf_life_days ? now()->startOfDay()->addDays($ingredient->shelf_life_days) : null);

                if (! $lotExpiry) {
                    throw new RuntimeException("Tanggal kedaluwarsa {$ingredient->name} wajib diisi untuk stok yang ditambahkan.");
                }

                if ($lotExpiry->lt(now()->startOfDay())) {
                    throw new RuntimeException("Tanggal kedaluwarsa {$ingredient->name} tidak boleh di masa lalu.");
                }
            }

            $conflict = $this->adjustConflict($ingredient, $countedQty);

            if ($conflict && ! $confirmReserved) {
                throw new RuntimeException($this->conflictMessage($conflict, 'koreksi'));
            }

            // Lot ikut dikoreksi: selisih lebih = lot koreksi baru, selisih kurang = keluar FEFO.
            $delta = $lots->adjustTo($produksi->id, $ingredient->id, $countedQty, now(), $lotExpiry);

            $movement = WarehouseStockMovement::create([
                'company_id' => $produksi->id,
                'ingredient_id' => $ingredient->id,
                'type' => 'penyesuaian',
                'qty' => $delta,
                'ref_type' => 'manual_adjustment',
                'ref_id' => 0,
                'note' => self::REASONS[$reasonKey].($note !== '' ? ': '.$note : ''),
                'created_by' => $by->id,
                'created_at' => now(),
            ]);

            return [
                'result' => $movement,
                'resource_type' => WarehouseStockMovement::class,
                'resource_id' => $movement->id,
                'response' => ['movement_id' => $movement->id],
            ];
        });

        if ($outcome['replayed']) {
            return WarehouseStockMovement::findOrFail($outcome['response']['movement_id']);
        }

        /** @var WarehouseStockMovement $movement */
        $movement = $outcome['result'];

        $delta = (float) $movement->qty;
        ActivityLogger::log(
            'stock.adjusted',
            "Koreksi stok gudang {$ingredient->name}: ".($delta > 0 ? '+' : '').rtrim(rtrim(number_format($delta, 4, ',', '.'), '0'), ',')." {$ingredient->unit} ({$movement->note})",
            $movement,
            ['bahan' => $ingredient->name, 'selisih' => $delta, 'stok_fisik' => $countedQty, 'melanggar_cadangan' => $conflict ? collect($conflict['batches'])->pluck('batch_no')->all() : null],
            $by
        );

        return $movement;
    }

    /**
     * Buang sebagian/seluruh sisa satu lot (susut kedaluwarsa, rusak, dll). Alasan "kedaluwarsa"
     * hanya sah untuk lot yang memang sudah lewat tanggal.
     */
    public function discardLot(WarehouseStockLot $lot, float $qty, string $reasonKey, ?string $note, User $by, bool $confirmReserved = false): WarehouseStockMovement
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

        $conflict = null;

        $movement = DB::transaction(function () use ($lot, $qty, $reasonKey, $note, $by, $confirmReserved, &$conflict) {
            $lockedLot = WarehouseStockLot::whereKey($lot->id)->lockForUpdate()->firstOrFail();

            if ($reasonKey === 'kedaluwarsa' && ! ($lockedLot->expiry_date && $lockedLot->expiry_date->lt(now()->startOfDay()))) {
                throw new RuntimeException('Lot ini belum kedaluwarsa — pilih alasan lain.');
            }

            $conflict = $this->discardConflict($lockedLot, $qty);

            if ($conflict && ! $confirmReserved) {
                throw new RuntimeException($this->conflictMessage($conflict, 'pembuangan'));
            }

            app(WarehouseLotService::class)->takeFromLot($lockedLot, $qty);

            return WarehouseStockMovement::create([
                'company_id' => $lockedLot->company_id,
                'ingredient_id' => $lockedLot->ingredient_id,
                'type' => 'buang',
                'qty' => -$qty,
                'ref_type' => 'warehouse_stock_lots',
                'ref_id' => $lockedLot->id,
                'note' => 'Dibuang ('.self::DISCARD_REASONS[$reasonKey].") — lot {$lockedLot->lot_no}".($note !== '' ? ": {$note}" : ''),
                'created_by' => $by->id,
                'created_at' => now(),
            ]);
        });

        $lot->loadMissing('ingredient');
        ActivityLogger::log(
            'stock.discarded',
            "Membuang {$lot->ingredient->name} lot {$lot->lot_no}: ".rtrim(rtrim(number_format($qty, 4, ',', '.'), '0'), ',')." {$lot->ingredient->unit} (".self::DISCARD_REASONS[$reasonKey].')',
            $movement,
            ['lot' => $lot->lot_no, 'jumlah' => $qty, 'alasan' => $reasonKey, 'melanggar_cadangan' => $conflict ? collect($conflict['batches'])->pluck('batch_no')->all() : null],
            $by
        );

        return $movement;
    }

    /**
     * Konflik cadangan bila stok dikoreksi ke `$countedQty`: stok layak kemas turun di bawah yang dicadangkan
     * batch selesai-belum-dikemas. Null bila aman (atau koreksi tidak mengurangi stok layak kemas).
     *
     * @return array{reserved: float, after: float, batches: list<array{batch_no: string, qty: float}>}|null
     */
    public function adjustConflict(Ingredient $ingredient, float $countedQty): ?array
    {
        $produksi = Company::firstForOperationalRole('produksi');

        if (! $produksi) {
            return null;
        }

        $lots = app(WarehouseLotService::class);
        $before = $lots->unexpiredQty($produksi->id, $ingredient->id);
        $after = $lots->unexpiredAfterAdjust($produksi->id, $ingredient->id, $countedQty);

        return $after + 1e-9 < $before ? $lots->reservationConflict($ingredient->id, $after) : null;
    }

    /** Konflik cadangan bila `$qty` dibuang dari `$lot` (lot yang sudah kedaluwarsa tidak pernah mengurangi stok layak kemas). */
    public function discardConflict(WarehouseStockLot $lot, float $qty): ?array
    {
        if ($lot->expiry_date && $lot->expiry_date->lt(now()->startOfDay())) {
            return null;
        }

        $lots = app(WarehouseLotService::class);
        $after = $lots->unexpiredQty($lot->company_id, $lot->ingredient_id) - $qty;

        return $lots->reservationConflict($lot->ingredient_id, max(0.0, $after));
    }

    /** @param  array{reserved: float, after: float, batches: list<array{batch_no: string, qty: float}>}  $conflict */
    public function conflictMessage(array $conflict, string $what): string
    {
        $fmt = fn (float $v) => rtrim(rtrim(number_format($v, 4, ',', '.'), '0'), ',');
        $batches = collect($conflict['batches'])->map(fn ($b) => $b['batch_no'].' ('.$fmt($b['qty']).')')->implode(', ');

        return 'Stok layak kemas setelah '.$what.' ('.$fmt($conflict['after']).') lebih kecil dari yang dicadangkan untuk batch yang belum dikemas ('
            .$fmt($conflict['reserved']).': '.$batches.'). Batch itu tidak akan bisa dikemas — lepas batch dulu atau konfirmasi '.$what.' ini.';
    }

    /** Buang semua sisa lot yang sudah kedaluwarsa untuk satu bahan. Kembali: jumlah lot yang dibuang. */
    public function discardExpired(Ingredient $ingredient, User $by): int
    {
        $produksi = Company::firstForOperationalRole('produksi') ?? throw new RuntimeException('PT Produksi belum terdaftar di sistem.');
        $lots = WarehouseStockLot::where('company_id', $produksi->id)->where('ingredient_id', $ingredient->id)
            ->where('qty_remaining', '>', 0)->whereNotNull('expiry_date')->where('expiry_date', '<', now()->toDateString())->get();

        foreach ($lots as $lot) {
            $this->discardLot($lot, (float) $lot->qty_remaining, 'kedaluwarsa', null, $by);
        }

        return $lots->count();
    }
}
