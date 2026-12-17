<?php

namespace App\Http\Controllers\Pos;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Pos\Concerns\ResolvesCurrentOutlet;
use App\Models\OutletStockLot;
use App\Services\Pos\OutletLotService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use RuntimeException;

class OutletLotController extends Controller
{
    use ResolvesCurrentOutlet;

    /** Kasir membuang sebagian/seluruh lot kedaluwarsa (atau rusak) di outletnya sendiri — tercatat sebagai susut. */
    public function discard(Request $request, OutletStockLot $outletStockLot, OutletLotService $lots)
    {
        abort_unless($outletStockLot->outlet_id === $this->currentOutlet()->id, 403);

        $data = $request->validate([
            'qty' => ['required', 'numeric', 'gt:0'],
            'reason' => ['required', Rule::in(array_keys(OutletLotService::DISCARD_REASONS))],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $lots->discard($outletStockLot, (float) $data['qty'], $data['reason'], $data['note'] ?? null, Auth::user());
        } catch (RuntimeException $e) {
            return back()->withErrors(['lot' => $e->getMessage()]);
        }

        return back()->with('success', 'Lot dibuang dan dicatat sebagai susut.');
    }
}
