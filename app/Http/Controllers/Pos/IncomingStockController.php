<?php

namespace App\Http\Controllers\Pos;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Pos\Concerns\ResolvesCurrentOutlet;
use App\Models\Ingredient;
use App\Models\IngredientStock;
use App\Models\StockMovement;
use App\Services\Pos\OutletLotService;
use App\Support\IngredientGroups;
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
            ->where('ref_type', 'pos_incoming')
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
    public function store(Request $request, OutletLotService $lots): RedirectResponse
    {
        $data = $request->validate([
            'note' => ['nullable', 'string', 'max:255'],
            'items' => ['required', 'array', 'min:1', 'max:60'],
            'items.*.ingredient_id' => ['required', 'integer', 'exists:ingredients,id'],
            'items.*.qty' => ['required', 'numeric', 'gt:0'],
            'items.*.expiry_date' => ['nullable', 'date'],
            'items.*.lot_no' => ['nullable', 'string', 'max:50'],
        ], [
            'items.required' => 'Isi jumlah masuk minimal untuk satu bahan.',
            'items.*.qty.gt' => 'Jumlah masuk harus lebih dari 0.',
            'items.*.expiry_date.date' => 'Tanggal kedaluwarsa tidak valid.',
        ]);

        try {
            $movements = $lots->recordIncoming(
                $this->currentOutlet(),
                $data['items'],
                $data['note'] ?? null,
                Auth::user(),
            );
        } catch (RuntimeException $e) {
            return back()->withErrors(['items' => $e->getMessage()]);
        }

        return back()->with('success', count($movements).' bahan stok masuk berhasil ditambahkan.');
    }
}
