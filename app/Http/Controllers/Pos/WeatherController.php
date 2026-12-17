<?php

namespace App\Http\Controllers\Pos;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Pos\Concerns\ResolvesCurrentOutlet;
use App\Models\WeatherLog;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

class WeatherController extends Controller
{
    use ResolvesCurrentOutlet;

    public function index()
    {
        $outlet = $this->currentOutlet();
        $latest = WeatherLog::where('outlet_id', $outlet->id)->latest('changed_at')->first();

        return Inertia::render('Pos/Cuaca', [
            'outlet' => ['id' => $outlet->id, 'name' => $outlet->name],
            'status' => $latest->status ?? 'normal',
            'since' => $latest?->changed_at->toIso8601String(),
        ]);
    }

    /**
     * Riwayat perubahan cuaca sengaja tidak ditampilkan di outlet (hanya
     * dashboard Pusat) — di sini cuma toggle status terbaru.
     */
    public function toggle()
    {
        $outlet = $this->currentOutlet();
        $latest = WeatherLog::where('outlet_id', $outlet->id)->latest('changed_at')->first();
        $newStatus = ($latest?->status ?? 'normal') === 'normal' ? 'hujan' : 'normal';

        WeatherLog::create([
            'outlet_id' => $outlet->id,
            'status' => $newStatus,
            'changed_by' => Auth::id(),
            'changed_at' => now(),
        ]);

        return redirect()->route('pos.cuaca');
    }
}
