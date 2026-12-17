<?php

namespace App\Http\Controllers\Pos;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Pos\Concerns\ResolvesCurrentOutlet;
use App\Models\Shift;
use App\Models\ShiftChecklist;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class ShiftController extends Controller
{
    use ResolvesCurrentOutlet;

    protected const CHECKLIST_ITEMS = ['meja', 'tv', 'mesin', 'alat'];

    public function store(Request $request)
    {
        $data = $request->validate([
            'modal_awal' => ['required', 'numeric', 'min:1'],
        ]);

        $outlet = $this->currentOutlet();

        $existing = Shift::where('outlet_id', $outlet->id)
            ->where('kasir_id', Auth::id())
            ->where('status', 'berjalan')
            ->first();

        if ($existing) {
            return redirect()->route('pos.home');
        }

        $shift = Shift::create([
            'outlet_id' => $outlet->id,
            'kasir_id' => Auth::id(),
            'modal_awal' => $data['modal_awal'],
            'opened_at' => now(),
            'status' => 'berjalan',
        ]);

        // Checklist buka booth sudah divalidasi lengkap saat login (Fase 3) —
        // dicatat di sini sebagai audit trail begitu shift_id tersedia.
        foreach (self::CHECKLIST_ITEMS as $item) {
            ShiftChecklist::create([
                'shift_id' => $shift->id,
                'item_key' => $item,
                'checked_at' => $shift->opened_at,
            ]);
        }

        return redirect()->route('pos.home')->with(
            'success',
            'Shift dibuka, modal awal Rp'.number_format($shift->modal_awal, 0, ',', '.').' tersimpan.'
        );
    }
}
