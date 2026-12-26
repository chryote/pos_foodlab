<?php

namespace App\Http\Controllers\Pos;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Pos\Concerns\ResolvesCurrentOutlet;
use App\Models\WeatherLog;
use App\Services\IdempotencyConflictException;
use App\Services\IdempotencyService;
use App\Services\Pos\RainCounterService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

class WeatherController extends Controller
{
    use ResolvesCurrentOutlet;

    public function index(RainCounterService $rainCounter): Response
    {
        $outlet = $this->currentOutlet();
        $current = $rainCounter->currentStatus($outlet->id);
        $dailySummaries = $rainCounter->dailySummaries($outlet->id);
        $todaySummary = $dailySummaries[0] ?? null;

        return Inertia::render('Pos/Cuaca', [
            'outlet' => ['id' => $outlet->id, 'name' => $outlet->name],
            'status' => $current['status'],
            'since' => $current['since'],
            'cutoffHour' => RainCounterService::CUTOFF_HOUR,
            'todaySummary' => $todaySummary,
            'dailySummaries' => $dailySummaries,
        ]);
    }

    public function toggle(Request $request, RainCounterService $rainCounter, IdempotencyService $idempotency): RedirectResponse
    {
        $data = $request->validate([
            'idempotency_key' => ['nullable', 'string', 'max:100'],
        ]);

        $outlet = $this->currentOutlet();
        $idempotencyKey = $idempotency->extractKey($request);
        $scope = "pos.cuaca.toggle:outlet:{$outlet->id}";

        try {
            $outcome = $idempotency->run($scope, $idempotencyKey, ['outlet_id' => $outlet->id], function () use ($rainCounter, $outlet) {
                $log = $rainCounter->toggle($outlet, Auth::user());

                return [
                    'result' => $log,
                    'resource_type' => WeatherLog::class,
                    'resource_id' => $log->id,
                    'response' => [
                        'message' => $log->status === 'hujan'
                            ? 'Hujan dimulai — waktu hujan sedang dihitung.'
                            : 'Periode hujan dicatat.',
                    ],
                ];
            });
        } catch (IdempotencyConflictException $e) {
            return redirect()->route('pos.cuaca')->withErrors(['cuaca' => $e->getMessage()]);
        }

        return redirect()->route('pos.cuaca')->with('success', $outcome['response']['message']);
    }
}
