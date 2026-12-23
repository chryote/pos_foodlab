<?php

namespace App\Http\Controllers\Pos;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Pos\Concerns\ResolvesCurrentOutlet;
use App\Models\Shift;
use App\Services\Pos\ShiftService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class ShiftController extends Controller
{
    use ResolvesCurrentOutlet;

    public function store(Request $request, ShiftService $shiftService): RedirectResponse
    {
        $outlet = $this->currentOutlet();

        $existing = Shift::where('outlet_id', $outlet->id)
            ->where('kasir_id', Auth::id())
            ->where('status', 'berjalan')
            ->first();

        if ($existing) {
            return redirect()->route('pos.home');
        }

        $crew = $request->session()->pull('pos_pending_shift_crew', []);

        if ($outlet->modal_awal !== null) {
            $shift = $shiftService->open($outlet, Auth::id(), null, $crew);
        } else {
            $data = $request->validate([
                'modal_awal' => ['required', 'numeric', 'min:1'],
            ]);

            $shift = $shiftService->open($outlet, Auth::id(), (float) $data['modal_awal'], $crew);
        }

        return redirect()->route('pos.home')->with(
            'success',
            'Shift dibuka, modal awal Rp'.number_format($shift->modal_awal, 0, ',', '.').' tersimpan.'
        );
    }
}
