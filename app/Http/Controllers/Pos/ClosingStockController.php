<?php

namespace App\Http\Controllers\Pos;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Pos\Concerns\ResolvesCurrentOutlet;
use App\Models\ClosingStock;
use App\Models\ClosingStockItem;
use App\Models\Ingredient;
use App\Models\IngredientStock;
use App\Models\Shift;
use App\Models\StockMovement;
use App\Models\UserOutletRole;
use App\Services\ActivityLogger;
use App\Services\IdempotencyConflictException;
use App\Services\IdempotencyService;
use App\Services\Pos\OrderCancellationService;
use App\Services\Pos\OutletLotService;
use App\Services\Stk\InventoryLedgerService;
use App\Support\IngredientGroups;
use App\Support\OutletStockScope;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use RuntimeException;

class ClosingStockController extends Controller
{
    use ResolvesCurrentOutlet;

    public function index()
    {
        $outlet = $this->currentOutlet();

        $shift = Shift::where('outlet_id', $outlet->id)
            ->where('kasir_id', Auth::id())
            ->where('status', 'berjalan')
            ->first();

        $existing = $shift
            ? ClosingStock::where('shift_id', $shift->id)->with('items.ingredient')->first()
            : null;

        $stockLevels = IngredientStock::where('outlet_id', $outlet->id)->pluck('current_stock', 'ingredient_id');
        $scopedIngredients = OutletStockScope::ingredients($outlet->id);
        $breakdown = $this->dailyBreakdown($outlet->id, $scopedIngredients->pluck('id'), $stockLevels);

        // Hanya bahan yang relevan bagi outlet ini (bukan seluruh master item).
        $ingredients = $scopedIngredients->map(function ($i) use ($stockLevels, $breakdown) {
            $row = $breakdown[$i->id] ?? [
                'yesterday_stock' => (float) ($stockLevels[$i->id] ?? 0),
                'added_today' => 0.0,
                'stok_awal' => (float) ($stockLevels[$i->id] ?? 0),
                'penjualan' => 0.0,
                'stok_akhir' => (float) ($stockLevels[$i->id] ?? 0),
            ];

            return [
                'id' => $i->id,
                'name' => $i->name,
                'unit' => $i->unit,
                'yesterdayStock' => $row['yesterday_stock'],
                'addedToday' => $row['added_today'],
                'stokAwal' => $row['stok_awal'],
                'penjualan' => $row['penjualan'],
                'stokAkhir' => $row['stok_akhir'],
                'stokSistem' => $row['stok_akhir'],
                'group' => IngredientGroups::for($i->code),
            ];
        })->sortBy(fn ($r) => [$r['group']['order'], $r['name']])->values();

        $kasirShift = UserOutletRole::shiftForOutletUser((int) Auth::id(), $outlet->id);

        return Inertia::render('Pos/ClosingStock', [
            'outlet' => ['id' => $outlet->id, 'name' => $outlet->name],
            'kasirShift' => $kasirShift,
            'requiresClosingStock' => $kasirShift !== 1,
            'hasOpenShift' => (bool) $shift,
            'ingredients' => $ingredients,
            'done' => (bool) $existing,
            'result' => $existing ? [
                'hasKerugian' => $existing->has_kerugian,
                'items' => $existing->items->map(fn ($it) => [
                    'name' => $it->ingredient->name,
                    'group' => IngredientGroups::for($it->ingredient->code),
                    'unit' => $it->ingredient->unit,
                    'stokAwal' => (float) $it->stok_awal,
                    'penjualan' => (float) $it->penjualan,
                    'stokAkhir' => (float) $it->stok_sistem,
                    'stokSistem' => (float) $it->stok_sistem,
                    'stokReal' => (float) $it->stok_real,
                    'selisih' => (float) $it->selisih,
                ])->sortBy(fn ($r) => [$r['group']['order'], $r['name']])->values(),
            ] : null,
        ]);
    }

    public function store(Request $request, IdempotencyService $idempotency)
    {
        $data = $request->validate([
            'idempotency_key' => ['nullable', 'string', 'max:100'],
            'items' => ['required', 'array'],
            'items.*.ingredient_id' => ['required', 'exists:ingredients,id'],
            'items.*.stok_real' => ['required', 'numeric', 'min:0'],
        ]);

        $outlet = $this->currentOutlet();

        $ingredientIds = OutletStockScope::ingredients($outlet->id)->pluck('id');
        $submittedIds = collect($data['items'])->pluck('ingredient_id');

        if ($ingredientIds->diff($submittedIds)->isNotEmpty()) {
            return back()->withErrors(['items' => 'Semua bahan baku harus diisi stok real-nya.']);
        }

        $shift = Shift::where('outlet_id', $outlet->id)
            ->where('kasir_id', Auth::id())
            ->where('status', 'berjalan')
            ->first();

        if (! $shift) {
            return back()->withErrors(['items' => 'Shift belum dibuka.']);
        }

        $idempotencyKey = $idempotency->extractKey($request);
        $scope = "pos.closing-stock.store:outlet:{$outlet->id}:shift:{$shift->id}";
        $payload = [
            'shift_id' => $shift->id,
            'items' => collect($data['items'])->map(fn (array $item): array => [
                'ingredient_id' => (int) $item['ingredient_id'],
                'stok_real' => (float) $item['stok_real'],
            ])->values()->all(),
        ];

        $costs = Ingredient::pluck('cost_per_unit', 'id');

        try {
            $outcome = $idempotency->run($scope, $idempotencyKey, $payload, function () use ($data, $outlet, $shift, $ingredientIds, $costs) {
                $lockedShift = Shift::whereKey($shift->id)
                    ->where('status', 'berjalan')
                    ->lockForUpdate()
                    ->first();

                if (! $lockedShift) {
                    throw new RuntimeException('Shift belum dibuka atau sudah ditutup.');
                }

                if (ClosingStock::where('shift_id', $lockedShift->id)->lockForUpdate()->exists()) {
                    throw new RuntimeException('Closing stock untuk shift ini sudah pernah disimpan.');
                }

                // Baca stok sistem setelah mengunci seluruh baris stok outlet agar tidak ada penjualan paralel di tengah closing.
                $stockLevels = IngredientStock::where('outlet_id', $outlet->id)
                    ->lockForUpdate()
                    ->pluck('current_stock', 'ingredient_id');
                $breakdown = $this->dailyBreakdown($outlet->id, $ingredientIds, $stockLevels);
                $hasKerugian = false;
                $kerugianNilai = 0.0;

                $closingStock = ClosingStock::create([
                    'outlet_id' => $outlet->id,
                    'shift_id' => $lockedShift->id,
                    'tanggal' => today(),
                    'has_kerugian' => false,
                    'created_at' => now(),
                ]);

                foreach ($data['items'] as $item) {
                    $ingredientId = (int) $item['ingredient_id'];
                    $stokSistem = (float) ($stockLevels[$ingredientId] ?? 0);
                    $stokReal = (float) $item['stok_real'];
                    $selisih = $stokReal - $stokSistem;
                    $row = $breakdown[$ingredientId] ?? ['stok_awal' => $stokSistem, 'penjualan' => 0.0];

                    if ($selisih < 0) {
                        $hasKerugian = true;
                        // Nilai kerugian = stok yang kurang x biaya produksi bahan (perkiraan, bukan harga jual).
                        $kerugianNilai += abs($selisih) * (float) ($costs[$ingredientId] ?? 0);
                    }

                    ClosingStockItem::create([
                        'closing_stock_id' => $closingStock->id,
                        'ingredient_id' => $ingredientId,
                        'stok_awal' => $row['stok_awal'],
                        'penjualan' => $row['penjualan'],
                        'stok_sistem' => $stokSistem,
                        'stok_real' => $stokReal,
                        'selisih' => $selisih,
                    ]);

                    if ($selisih != 0) {
                        // Total stok + lot (item berkedaluwarsa) disamakan dengan hitungan fisik.
                        app(OutletLotService::class)->setStock($outlet->id, $ingredientId, $stokReal);

                        app(InventoryLedgerService::class)->recordMovement([
                            'outlet_id' => $outlet->id,
                            'ingredient_id' => $ingredientId,
                            'type' => 'penyesuaian_closing',
                            'qty' => $selisih,
                            'ref_type' => 'closing_stocks',
                            'ref_id' => $closingStock->id,
                            'created_at' => now(),
                        ]);
                    }
                }

                $closingStock->update(['has_kerugian' => $hasKerugian, 'kerugian_nilai' => $kerugianNilai]);

                $autoApprovedCount = app(OrderCancellationService::class)->autoApprovePendingForShift($lockedShift, Auth::user());

                $message = $hasKerugian
                    ? 'Closing stock tersimpan. Stok yang kurang (perkiraan Rp'.number_format($kerugianNilai, 0, ',', '.').') tampil sebagai peringatan di Pusat dan SPV Regional.'
                    : 'Closing stock tersimpan.';

                if ($autoApprovedCount > 0) {
                    $message .= " {$autoApprovedCount} pengajuan pembatalan pesanan disetujui otomatis.";
                }

                return [
                    'result' => [
                        'hasKerugian' => $hasKerugian,
                        'kerugianNilai' => $kerugianNilai,
                    ],
                    'resource_type' => ClosingStock::class,
                    'resource_id' => $closingStock->id,
                    'response' => ['message' => $message],
                ];
            });
        } catch (IdempotencyConflictException|RuntimeException $e) {
            return back()->withErrors(['items' => $e->getMessage()]);
        }

        if (! $outcome['replayed'] && ($outcome['result']['hasKerugian'] ?? false)) {
            $kerugianNilai = (float) $outcome['result']['kerugianNilai'];
            ActivityLogger::log('closing.kerugian', "Closing stock {$outlet->name}: stok kurang senilai Rp".number_format($kerugianNilai, 0, ',', '.'), null, ['nilai' => $kerugianNilai]);
        }

        return back()->with('success', $outcome['response']['message']);
    }

    /**
     * Rincian stok harian outlet per bahan: stok kemarin, tambahan stok masuk hari ini,
     * stok awal (kemarin + masuk hari ini), penjualan item hari ini, dan stok akhir sistem.
     *
     * @param  Collection<int, int>  $ingredientIds
     * @param  Collection<int, mixed>  $stockLevels
     * @return array<int, array{yesterday_stock: float, added_today: float, stok_awal: float, penjualan: float, stok_akhir: float}>
     */
    private function dailyBreakdown(int $outletId, Collection $ingredientIds, Collection $stockLevels): array
    {
        $todayStart = now()->startOfDay();

        $todayMovements = StockMovement::where('outlet_id', $outletId)
            ->whereIn('ingredient_id', $ingredientIds)
            ->where('created_at', '>=', $todayStart)
            ->selectRaw('ingredient_id')
            ->selectRaw('SUM(qty) as net_today')
            ->selectRaw("SUM(CASE WHEN type IN ('masuk_invoice', 'koreksi_invoice', 'masuk_manual') OR (type = 'penyesuaian_admin' AND qty > 0) THEN qty ELSE 0 END) as added_today")
            ->selectRaw("SUM(CASE WHEN type = 'keluar_penjualan' THEN -qty ELSE 0 END) as sold_today")
            ->groupBy('ingredient_id')
            ->get()
            ->keyBy('ingredient_id');

        $result = [];

        foreach ($ingredientIds as $ingredientId) {
            $stokAkhir = round((float) ($stockLevels[$ingredientId] ?? 0), 4);
            $stat = $todayMovements->get($ingredientId);
            $netToday = (float) ($stat->net_today ?? 0);
            $addedToday = round((float) ($stat->added_today ?? 0), 4);
            $soldToday = round((float) ($stat->sold_today ?? 0), 4);
            $yesterdayStock = round($stokAkhir - $netToday, 4);

            $result[(int) $ingredientId] = [
                'yesterday_stock' => $yesterdayStock,
                'added_today' => $addedToday,
                'stok_awal' => round($yesterdayStock + $addedToday, 4),
                'penjualan' => $soldToday,
                'stok_akhir' => $stokAkhir,
            ];
        }

        return $result;
    }
}
