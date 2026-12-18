<?php

namespace App\Http\Controllers\Pos;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Pos\Concerns\ComputesShiftSummary;
use App\Http\Controllers\Pos\Concerns\ResolvesCurrentOutlet;
use App\Models\ClosingStock;
use App\Models\Shift;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

class TutupShiftController extends Controller
{
    use ComputesShiftSummary;
    use ResolvesCurrentOutlet;

    public function index()
    {
        $outlet = $this->currentOutlet();

        // Diambil shift terbaru milik kasir ini (bukan cuma yang 'berjalan'),
        // supaya begitu shift baru saja ditutup, halaman ini masih bisa
        // menampilkan konfirmasi "Shift Ditutup" alih-alih langsung terlempar
        // balik ke Transaksi (yang sudah tidak punya shift aktif lagi).
        $shift = Shift::where('outlet_id', $outlet->id)
            ->where('kasir_id', Auth::id())
            ->latest('id')
            ->first();

        if (! $shift) {
            return redirect()->route('pos.home');
        }

        $closingStockDone = ClosingStock::where('shift_id', $shift->id)->exists();

        return Inertia::render('Pos/TutupShift', [
            'outlet' => ['id' => $outlet->id, 'name' => $outlet->name],
            'closingStockDone' => $closingStockDone,
            'shift' => $this->shiftSummary($shift),
            'printerDefault' => in_array(config('pos.printer_default'), ['preview', 'bluetooth', 'usb', 'browser'], true) ? config('pos.printer_default') : 'preview',
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'kas_fisik' => ['required', 'numeric', 'min:0'],
        ]);

        $outlet = $this->currentOutlet();
        $shift = $this->openShift($outlet->id);

        if (! $shift) {
            return redirect()->route('pos.home');
        }

        if (! ClosingStock::where('shift_id', $shift->id)->exists()) {
            return back()->withErrors(['kas_fisik' => 'Selesaikan Closing Stock terlebih dahulu.']);
        }

        $summary = $this->shiftSummary($shift);

        // Permintaan pembatalan yang belum diputuskan SPV bisa mengubah total tunai SETELAH kas diserahkan; selesaikan dulu.
        if ($summary['pendingCancellations'] > 0) {
            return back()->withErrors(['kas_fisik' => "Masih ada {$summary['pendingCancellations']} permintaan pembatalan yang menunggu keputusan SPV. Selesaikan dulu sebelum menutup shift."]);
        }

        $selisih = $data['kas_fisik'] - $summary['kasSistem'];

        $shift->update([
            'kas_fisik' => $data['kas_fisik'],
            'selisih' => $selisih,
            'closed_at' => now(),
            'status' => 'ditutup',
        ]);

        return back()->with('success', 'Shift berhasil ditutup.');
    }

    protected function openShift(int $outletId): ?Shift
    {
        return Shift::where('outlet_id', $outletId)
            ->where('kasir_id', Auth::id())
            ->where('status', 'berjalan')
            ->first();
    }
}
