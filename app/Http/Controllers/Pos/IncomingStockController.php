<?php

namespace App\Http\Controllers\Pos;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Pos\Concerns\ResolvesCurrentOutlet;
use App\Models\Ingredient;
use App\Models\IngredientStock;
use App\Models\StockMovement;
use App\Services\IdempotencyConflictException;
use App\Services\IdempotencyService;
use App\Services\Pos\OutletLotService;
use App\Support\IngredientGroups;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

class IncomingStockController extends Controller
{
    use ResolvesCurrentOutlet;

    /**
     * Halaman kasir untuk mencatat stok baru yang masuk ke outlet.
     */
    public function index(): Response
    {
        $outlet = $this->currentOutlet();

        $stockLevels = IngredientStock::where('outlet_id', $outlet->id)->pluck('current_stock', 'ingredient_id');

        $ingredients = Ingredient::where('is_active', true)
            ->orderBy('category')
            ->orderBy('name')
            ->get()
            ->map(fn (Ingredient $i): array => [
                'id' => $i->id,
                'name' => $i->name,
                'unit' => $i->unit,
                'trackExpiry' => (bool) $i->track_expiry,
                'shelfLifeDays' => $i->shelf_life_days,
                'currentStock' => (float) ($stockLevels[$i->id] ?? 0),
                'group' => IngredientGroups::for($i->code),
            ])
            ->sortBy(fn (array $r): array => [$r['group']['order'], $r['name']])
            ->values();

        $recentEntries = StockMovement::where('outlet_id', $outlet->id)
            ->where(function (Builder $query): void {
                $query->where('ref_type', 'pos_incoming')
                    ->orWhere(function (Builder $query): void {
                        $query->where('ref_type', 'admin_adjustment')
                            ->where('type', 'masuk_manual');
                    });
            })
            ->with('ingredient:id,name,unit')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(20)
            ->get()
            ->map(fn (StockMovement $m): array => [
                'id' => $m->id,
                'ingredientName' => $m->ingredient?->name ?? '—',
                'unit' => $m->ingredient?->unit ?? '',
                'qty' => (float) $m->qty,
                'unitPrice' => $m->unit_cost !== null ? (float) $m->unit_cost : null,
                'totalPrice' => $m->total_cost !== null ? (float) $m->total_cost : null,
                'note' => $m->note,
                'createdAt' => $m->created_at?->toIso8601String(),
            ]);

        return Inertia::render('Pos/StokMasuk', [
            'outlet' => ['id' => $outlet->id, 'name' => $outlet->name],
            'ingredients' => $ingredients,
            'recentEntries' => $recentEntries,
        ]);
    }

    /**
     * Simpan stok masuk dari POS dan langsung tambah saldo stok outlet.
     */
    public function store(Request $request, OutletLotService $lots, IdempotencyService $idempotency): RedirectResponse
    {
        $data = $request->validate([
            'idempotency_key' => ['nullable', 'string', 'max:100'],
            'note' => ['nullable', 'string', 'max:255'],
            'items' => ['required', 'array', 'min:1', 'max:60'],
            'items.*.ingredient_id' => ['required', 'integer', 'exists:ingredients,id'],
            'items.*.qty' => ['required', 'numeric', 'gt:0'],
            'items.*.total_price' => ['required', 'numeric', 'min:0', 'max:999999999999.99'],
            'items.*.expiry_date' => ['nullable', 'date'],
            'items.*.lot_no' => ['nullable', 'string', 'max:50'],
        ], [
            'items.required' => 'Isi jumlah masuk minimal untuk satu bahan.',
            'items.*.qty.gt' => 'Jumlah masuk harus lebih dari 0.',
            'items.*.expiry_date.date' => 'Tanggal kedaluwarsa tidak valid.',
        ]);

        $outlet = $this->currentOutlet();
        $idempotencyKey = $idempotency->extractKey($request);
        $scope = "pos.stok-masuk.store:outlet:{$outlet->id}";
        $payload = [
            'note' => $data['note'] ?? null,
            'items' => collect($data['items'])->map(fn (array $row): array => [
                'ingredient_id' => (int) $row['ingredient_id'],
                'qty' => (float) $row['qty'],
                'total_price' => round((float) $row['total_price'], 2),
                'expiry_date' => $row['expiry_date'] ?? null,
                'lot_no' => $row['lot_no'] ?? null,
            ])->values()->all(),
        ];

        try {
            $outcome = $idempotency->run($scope, $idempotencyKey, $payload, function () use ($lots, $outlet, $data) {
                $movements = $lots->recordIncoming(
                    $outlet,
                    $data['items'],
                    $data['note'] ?? null,
                    Auth::user(),
                );

                return [
                    'result' => $movements,
                    'resource_type' => StockMovement::class,
                    'resource_id' => $movements[0]->id ?? null,
                    'response' => [
                        'message' => count($movements).' bahan stok masuk berhasil ditambahkan.',
                    ],
                ];
            });
        } catch (IdempotencyConflictException|RuntimeException $e) {
            return back()->withErrors(['items' => $e->getMessage()]);
        }

        return back()->with('success', $outcome['response']['message']);
    }
}
