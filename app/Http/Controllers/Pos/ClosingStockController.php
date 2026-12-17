<?php

namespace App\Http\Controllers\Pos;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Pos\Concerns\ResolvesCurrentOutlet;
use App\Models\ClosingStock;
use App\Models\ClosingStockItem;
use App\Models\Ingredient;
use App\Models\IngredientStock;
use App\Models\Shift;
use App\Services\Pos\OutletLotService;
use App\Support\OutletStockScope;
use App\Models\StockMovement;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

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

        // Hanya bahan yang relevan bagi outlet ini (bukan seluruh master item).
        $ingredients = OutletStockScope::ingredients($outlet->id)->map(fn ($i) => [
            'id' => $i->id,
            'name' => $i->name,
            'unit' => $i->unit,
            'stokSistem' => (float) ($stockLevels[$i->id] ?? 0),
            'group' => \App\Support\IngredientGroups::for($i->code),
        ])->sortBy(fn ($r) => [$r['group']['order'], $r['name']])->values();

        return Inertia::render('Pos/ClosingStock', [
            'outlet' => ['id' => $outlet->id, 'name' => $outlet->name],
            'hasOpenShift' => (bool) $shift,
            'ingredients' => $ingredients,
            'done' => (bool) $existing,
            'result' => $existing ? [
                'hasKerugian' => $existing->has_kerugian,
                'items' => $existing->items->map(fn ($it) => [
                    'name' => $it->ingredient->name,
                    'group' => \App\Support\IngredientGroups::for($it->ingredient->code),
                    'unit' => $it->ingredient->unit,
                    'stokSistem' => (float) $it->stok_sistem,
                    'stokReal' => (float) $it->stok_real,
                    'selisih' => (float) $it->selisih,
                ]),
            ] : null,
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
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

        if (ClosingStock::where('shift_id', $shift->id)->exists()) {
            return back()->withErrors(['items' => 'Closing stock untuk shift ini sudah pernah disimpan.']);
        }

        $stockLevels = IngredientStock::where('outlet_id', $outlet->id)->pluck('current_stock', 'ingredient_id');
        $costs = Ingredient::pluck('cost_per_unit', 'id');
        $hasKerugian = false;
        $kerugianNilai = 0.0;

        DB::transaction(function () use ($data, $outlet, $shift, $stockLevels, $costs, &$hasKerugian, &$kerugianNilai) {
            $closingStock = ClosingStock::create([
                'outlet_id' => $outlet->id,
                'shift_id' => $shift->id,
                'tanggal' => today(),
                'has_kerugian' => false,
                'created_at' => now(),
            ]);

            foreach ($data['items'] as $item) {
                $stokSistem = (float) ($stockLevels[$item['ingredient_id']] ?? 0);
                $stokReal = (float) $item['stok_real'];
                $selisih = $stokReal - $stokSistem;

                if ($selisih < 0) {
                    $hasKerugian = true;
                    // Nilai kerugian = stok yang kurang x biaya produksi bahan (perkiraan, bukan harga jual).
                    $kerugianNilai += abs($selisih) * (float) ($costs[$item['ingredient_id']] ?? 0);
                }

                ClosingStockItem::create([
                    'closing_stock_id' => $closingStock->id,
                    'ingredient_id' => $item['ingredient_id'],
                    'stok_sistem' => $stokSistem,
                    'stok_real' => $stokReal,
                    'selisih' => $selisih,
                ]);

                if ($selisih != 0) {
                    // Total stok + lot (item berkedaluwarsa) disamakan dengan hitungan fisik.
                    app(OutletLotService::class)->setStock($outlet->id, (int) $item['ingredient_id'], $stokReal);

                    StockMovement::create([
                        'outlet_id' => $outlet->id,
                        'ingredient_id' => $item['ingredient_id'],
                        'type' => 'penyesuaian_closing',
                        'qty' => $selisih,
                        'ref_type' => 'closing_stocks',
                        'ref_id' => $closingStock->id,
                        'created_at' => now(),
                    ]);
                }
            }

            $closingStock->update(['has_kerugian' => $hasKerugian, 'kerugian_nilai' => $kerugianNilai]);
        });

        if ($hasKerugian) {
            \App\Services\ActivityLogger::log('closing.kerugian', "Closing stock {$outlet->name}: stok kurang senilai Rp".number_format($kerugianNilai, 0, ',', '.'), null, ['nilai' => $kerugianNilai]);
        }

        return back()->with(
            'success',
            $hasKerugian
                ? 'Closing stock tersimpan. Stok yang kurang (perkiraan Rp'.number_format($kerugianNilai, 0, ',', '.').') tampil sebagai peringatan di Pusat dan SPV Regional.'
                : 'Closing stock tersimpan.'
        );
    }
}
