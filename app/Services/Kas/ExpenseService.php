<?php

namespace App\Services\Kas;

use App\Models\Expense;
use App\Models\Ingredient;
use App\Models\Outlet;
use App\Models\OutletNeed;
use App\Models\Shift;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\Keu\LedgerPostingService;
use App\Services\Pos\OutletLotService;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Pengeluaran yang dibayar dari laci kasir (konsep kas disetujui 2026-10-02): batas per transaksi dan per shift.
 *
 *  - record()         : pengeluaran biasa (gas, kebersihan, transport, lain-lain) — foto nota wajib.
 *  - recordPurchase() : BELANJA BAHAN (2026-10-04) — satu nota, satu nominal total, beberapa bahan; foto nota + foto barang
 *                       wajib. Dalam satu transaksi database: mencatat pengeluaran, menambah stok outlet (lot bila bahan
 *                       mencatat kedaluwarsa), dan menautkan keduanya agar bisa ditelusuri.
 */
class ExpenseService
{
    public function __construct(private readonly LedgerPostingService $ledger) {}

    /**
     * @param  array<int, array{outlet_need_id:int|string, qty:int|float|string}>  $outletNeeds
     */
    public function record(Outlet $outlet, User $user, Shift $shift, string $category, float $nominal, ?string $note, string $photoPath, array $outletNeeds = []): Expense
    {
        $needsById = $this->validateOutletNeeds($outletNeeds);

        return DB::transaction(function () use ($outlet, $user, $shift, $category, $nominal, $note, $photoPath, $outletNeeds, $needsById) {
            $this->assertWithinLimits($shift, $nominal);

            $expense = Expense::create([
                'outlet_id' => $outlet->id, 'shift_id' => $shift->id, 'category' => $category, 'nominal' => $nominal,
                'note' => $note, 'photo_path' => $photoPath, 'created_by' => $user->id, 'created_at' => now(),
            ]);

            foreach ($outletNeeds as $row) {
                $need = $needsById[(int) $row['outlet_need_id']];
                $expense->outletNeeds()->create([
                    'outlet_need_id' => $need->id,
                    'qty' => (float) $row['qty'],
                ]);
            }

            $context = $outletNeeds !== []
                ? ['kebutuhan' => collect($outletNeeds)->map(fn ($r) => $needsById[(int) $r['outlet_need_id']]->name.' x'.$r['qty'])->all()]
                : [];

            ActivityLogger::log('expense.recorded', 'Pengeluaran Rp'.number_format($nominal, 0, ',', '.')." ({$category}) di {$outlet->name}", $expense, $context, $user);
            $this->ledger->postExpense($expense);

            return $expense;
        });
    }

    /**
     * @param  array<int, array{outlet_need_id:int|string, qty:int|float|string}>  $outletNeeds
     * @return Collection<int, OutletNeed>
     */
    private function validateOutletNeeds(array $outletNeeds)
    {
        if ($outletNeeds === []) {
            return collect();
        }

        $needs = OutletNeed::whereIn('id', collect($outletNeeds)->pluck('outlet_need_id'))->get()->keyBy('id');
        $seen = [];

        foreach ($outletNeeds as $row) {
            $need = $needs[(int) $row['outlet_need_id']] ?? null;

            if (! $need || ! $need->is_active) {
                throw new RuntimeException('Kebutuhan outlet tidak tersedia atau sudah dinonaktifkan.');
            }

            if (isset($seen[$need->id])) {
                throw new RuntimeException("{$need->name} diisi lebih dari satu kali. Gabungkan jumlahnya dalam satu baris.");
            }
            $seen[$need->id] = true;

            if ((float) $row['qty'] <= 0) {
                throw new RuntimeException("Jumlah {$need->name} harus lebih dari 0.");
            }
        }

        return $needs;
    }

    /**
     * @param  array<int, array{ingredient_id:int|string, qty:int|float|string, unit_cost:int|float|string, expiry_date?:?string}>  $items
     */
    public function recordPurchase(Outlet $outlet, User $user, Shift $shift, float $nominal, array $items, ?string $note, string $photoPath, string $goodsPhotoPath): Expense
    {
        if ($items === []) {
            throw new RuntimeException('Pilih minimal satu bahan yang dibeli.');
        }

        $ingredients = Ingredient::whereIn('id', collect($items)->pluck('ingredient_id'))->get()->keyBy('id');
        $seen = [];

        foreach ($items as $row) {
            $ingredient = $ingredients[$row['ingredient_id']] ?? null;

            if (! $ingredient || ! $ingredient->is_active || ! $ingredient->outlet_purchasable) {
                throw new RuntimeException('Bahan tersebut tidak boleh dibeli oleh outlet. Pesan lewat order bahan ke Pusat.');
            }

            if (isset($seen[$ingredient->id])) {
                throw new RuntimeException("{$ingredient->name} diisi lebih dari satu kali. Gabungkan jumlahnya dalam satu baris.");
            }
            $seen[$ingredient->id] = true;

            if ((float) $row['qty'] <= 0) {
                throw new RuntimeException("Jumlah {$ingredient->name} harus lebih dari 0.");
            }

            if ((float) ($row['unit_cost'] ?? 0) <= 0) {
                throw new RuntimeException("Harga per unit {$ingredient->name} wajib lebih dari 0.");
            }

            if ($ingredient->track_expiry) {
                if (empty($row['expiry_date'])) {
                    throw new RuntimeException("Tanggal kedaluwarsa {$ingredient->name} wajib diisi.");
                }

                if (Carbon::parse($row['expiry_date'])->startOfDay()->lt(today())) {
                    throw new RuntimeException("Tanggal kedaluwarsa {$ingredient->name} tidak boleh di masa lalu.");
                }
            }
        }

        $itemTotal = round(collect($items)->sum(fn (array $row): float => (float) $row['qty'] * (float) $row['unit_cost']), 2);
        if (abs($itemTotal - $nominal) > 0.01) {
            throw new RuntimeException('Jumlah harga bahan harus sama dengan total nota (selisih maksimal Rp0,01).');
        }

        return DB::transaction(function () use ($outlet, $user, $shift, $nominal, $items, $note, $photoPath, $goodsPhotoPath, $ingredients) {
            $this->assertWithinLimits($shift, $nominal);

            $expense = Expense::create([
                'outlet_id' => $outlet->id, 'shift_id' => $shift->id, 'category' => 'belanja_bahan', 'nominal' => $nominal,
                'note' => $note, 'photo_path' => $photoPath, 'goods_photo_path' => $goodsPhotoPath,
                'review_flag' => $this->priceFlag($nominal, $items, $ingredients),
                'created_by' => $user->id, 'created_at' => now(),
            ]);

            $lots = app(OutletLotService::class);

            foreach ($items as $row) {
                $ingredient = $ingredients[$row['ingredient_id']];
                $qty = (float) $row['qty'];
                $expiry = $ingredient->track_expiry ? Carbon::parse($row['expiry_date'])->startOfDay() : null;

                $expense->items()->create([
                    'ingredient_id' => $ingredient->id,
                    'qty' => $qty,
                    'unit_cost' => (float) $row['unit_cost'],
                    'expiry_date' => $expiry?->toDateString(),
                ]);

                $lots->increase($outlet->id, $ingredient->id, $qty, 'BELI-'.now()->format('Ymd'), 'manual', $expiry);

                StockMovement::create([
                    'outlet_id' => $outlet->id, 'ingredient_id' => $ingredient->id, 'type' => 'masuk_manual', 'qty' => $qty,
                    'ref_type' => 'expenses', 'ref_id' => $expense->id, 'created_at' => now(),
                ]);
            }

            ActivityLogger::log('expense.purchase', 'Belanja bahan Rp'.number_format($nominal, 0, ',', '.')." di {$outlet->name} (".count($items).' bahan)', $expense, [
                'bahan' => collect($items)->map(fn ($r) => ($ingredients[$r['ingredient_id']]->name).' x'.$r['qty'])->all(),
                'perlu_ditinjau' => $expense->review_flag,
            ], $user);
            $this->ledger->postExpense($expense->load('items.ingredient'));

            return $expense;
        });
    }

    /** Batas per transaksi dan per shift. Baris shift dikunci agar dua pengeluaran serentak tidak sama-sama lolos. */
    private function assertWithinLimits(Shift $shift, float $nominal): void
    {
        if ($nominal <= 0) {
            throw new RuntimeException('Nominal harus lebih dari 0.');
        }

        $perTransaction = (int) config('kas.expense_limit_per_transaction');
        $perShift = (int) config('kas.expense_limit_per_shift');

        if ($nominal > $perTransaction) {
            throw new RuntimeException('Melebihi batas Rp'.number_format($perTransaction, 0, ',', '.').' per pengeluaran. Pembelian sebesar ini diajukan ke pusat, tidak diambil dari laci.');
        }

        $lockedShift = Shift::whereKey($shift->id)->lockForUpdate()->first();

        if (! $lockedShift || $lockedShift->status !== 'berjalan') {
            throw new RuntimeException('Shift sudah ditutup.');
        }

        $spent = (float) Expense::where('shift_id', $lockedShift->id)->sum('nominal');

        if ($spent + $nominal > $perShift) {
            $sisa = max(0, $perShift - $spent);

            throw new RuntimeException('Melebihi batas pengeluaran per shift (Rp'.number_format($perShift, 0, ',', '.').'). Sisa batas shift ini Rp'.number_format($sisa, 0, ',', '.').'.');
        }
    }

    /**
     * Belanja satu bahan: bandingkan harga per unit dengan harga master. Hanya penanda untuk ditinjau (tidak memblokir);
     * belanja beberapa bahan dengan satu total tidak bisa dipecah, jadi tidak ditandai.
     */
    private function priceFlag(float $nominal, array $items, $ingredients): ?string
    {
        if (count($items) !== 1) {
            return null;
        }

        $row = $items[0];
        $ingredient = $ingredients[$row['ingredient_id']];
        $benchmark = (float) $ingredient->transfer_price > 0 ? (float) $ingredient->transfer_price : (float) $ingredient->cost_per_unit;
        $unit = (float) $row['unit_cost'];
        $ratio = (float) config('kas.purchase_price_flag_ratio');

        if ($benchmark > 0 && $unit > $benchmark * $ratio) {
            return sprintf('Harga per %s Rp%s, %s kali harga master (Rp%s)', $ingredient->unit, number_format($unit, 2, ',', '.'), number_format($unit / $benchmark, 1, ',', '.'), number_format($benchmark, 2, ',', '.'));
        }

        return null;
    }
}
