<?php

namespace App\Http\Controllers\Pos;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Pos\Concerns\ResolvesCurrentOutlet;
use App\Services\Pos\RainCounterService;
use Illuminate\Http\RedirectResponse;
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

    public function toggle(RainCounterService $rainCounter): RedirectResponse
    {
        $outlet = $this->currentOutlet();
        $log = $rainCounter->toggle($outlet, Auth::user());

        return redirect()->route('pos.cuaca')->with(
            'success',
            $log->status === 'hujan'
                ? 'Hujan dimulai — waktu hujan sedang dihitung.'
                : 'Periode hujan dicatat.'
        );
    }
}
