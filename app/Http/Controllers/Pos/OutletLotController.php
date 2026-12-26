<?php

namespace App\Http\Controllers\Pos;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Pos\Concerns\ResolvesCurrentOutlet;
use App\Models\OutletStockLot;
use App\Models\StockMovement;
use App\Services\IdempotencyConflictException;
use App\Services\IdempotencyService;
use App\Services\Pos\OutletLotService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use RuntimeException;

class OutletLotController extends Controller
{
    use ResolvesCurrentOutlet;

    /** Kasir membuang sebagian/seluruh lot kedaluwarsa (atau rusak) di outletnya sendiri — tercatat sebagai susut. */
    public function discard(Request $request, OutletStockLot $outletStockLot, OutletLotService $lots, IdempotencyService $idempotency)
    {
        abort_unless($outletStockLot->outlet_id === $this->currentOutlet()->id, 403);

        $data = $request->validate([
            'idempotency_key' => ['nullable', 'string', 'max:100'],
            'qty' => ['required', 'numeric', 'gt:0'],
            'reason' => ['required', Rule::in(array_keys(OutletLotService::DISCARD_REASONS))],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $idempotencyKey = $idempotency->extractKey($request);
        $scope = "pos.outlet-lots.discard:lot:{$outletStockLot->id}";
        $payload = [
            'lot_id' => $outletStockLot->id,
            'qty' => (float) $data['qty'],
            'reason' => $data['reason'],
            'note' => $data['note'] ?? null,
        ];

        try {
            $outcome = $idempotency->run($scope, $idempotencyKey, $payload, function () use ($lots, $outletStockLot, $data) {
                $movement = $lots->discard($outletStockLot, (float) $data['qty'], $data['reason'], $data['note'] ?? null, Auth::user());

                return [
                    'result' => $movement,
                    'resource_type' => StockMovement::class,
                    'resource_id' => $movement->id,
                    'response' => ['message' => 'Lot dibuang dan dicatat sebagai susut.'],
                ];
            });
        } catch (IdempotencyConflictException|RuntimeException $e) {
            return back()->withErrors(['lot' => $e->getMessage()]);
        }

        return back()->with('success', $outcome['response']['message'] ?? 'Lot dibuang dan dicatat sebagai susut.');
    }
}
