<?php

namespace App\Http\Controllers\Pos;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Pos\Concerns\ComputesShiftSummary;
use App\Http\Controllers\Pos\Concerns\ResolvesCurrentOutlet;
use App\Models\ClosingStock;
use App\Models\Shift;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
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

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'kas_fisik' => ['required', 'numeric', 'min:0'],
            'modal_berikutnya' => ['nullable', 'numeric', 'min:0'],
        ]);

        $outlet = $this->currentOutlet();

        $closed = DB::transaction(function () use ($outlet, $data): string {
            $shift = Shift::where('outlet_id', $outlet->id)
                ->where('kasir_id', Auth::id())
                ->where('status', 'berjalan')
                ->lockForUpdate()
                ->first();

            if (! $shift) {
                return 'missing';
            }

            if (! ClosingStock::where('shift_id', $shift->id)->exists()) {
                return 'no_closing_stock';
            }

            $summary = $this->shiftSummary($shift);
            $modalBerikutnya = isset($data['modal_berikutnya'])
                ? (float) $data['modal_berikutnya']
                : (float) $shift->modal_awal;
            $selisih = $data['kas_fisik'] - $summary['kasSistem'];

            $shift->update([
                'kas_fisik' => $data['kas_fisik'],
                'modal_berikutnya' => $modalBerikutnya,
                'selisih' => $selisih,
                'closed_at' => now(),
                'status' => 'ditutup',
            ]);

            // Simpan modal untuk shift berikutnya pada outlet agar shift selanjutnya tidak perlu input modal lagi.
            $outlet->update(['modal_awal' => $modalBerikutnya]);

            return 'ok';
        });

        if ($closed === 'missing') {
            return redirect()->route('pos.home');
        }

        if ($closed === 'no_closing_stock') {
            return back()->withErrors(['kas_fisik' => 'Selesaikan Closing Stock terlebih dahulu.']);
        }

        return back()->with('success', 'Shift berhasil ditutup.');
    }
}
