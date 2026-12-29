<?php

namespace App\Http\Controllers\Pos;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Pos\Concerns\ComputesShiftSummary;
use App\Http\Controllers\Pos\Concerns\ResolvesCurrentOutlet;
use App\Models\CashHandover;
use App\Models\ClosingStock;
use App\Models\Outlet;
use App\Models\ReceiptFormat;
use App\Models\Shift;
use App\Models\UserOutletRole;
use App\Services\ActivityLogger;
use App\Services\Pos\AttendanceService;
use App\Services\Pos\OrderCancellationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class TutupShiftController extends Controller
{
    use ComputesShiftSummary;
    use ResolvesCurrentOutlet;

    public function index(AttendanceService $attendanceService)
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
        $kasirShift = UserOutletRole::shiftForOutletUser((int) $shift->kasir_id, $outlet->id);
        $requiresClosingStock = $kasirShift !== 1;

        return Inertia::render('Pos/TutupShift', [
            'outlet' => [
                'id' => $outlet->id,
                'name' => $outlet->name,
                'address' => $outlet->address,
                'modalAwal' => $outlet->modal_awal !== null ? (float) $outlet->modal_awal : null,
            ],
            'cashierName' => Auth::user()->name,
            'kasirShift' => $kasirShift,
            'requiresClosingStock' => $requiresClosingStock,
            'closingStockDone' => $closingStockDone,
            'shift' => $this->shiftSummary($shift),
            'shiftCrew' => $attendanceService->formatShiftCrew($outlet, $shift),
            'selfAttendance' => $attendanceService->formatAttendanceStatus(
                Auth::user(),
                $attendanceService->todayLog(Auth::user(), $outlet, $shift),
                'kasir',
                $kasirShift,
            ),
            'printerDefault' => in_array(config('pos.printer_default'), ['preview', 'bluetooth', 'usb', 'browser'], true) ? config('pos.printer_default') : 'preview',
            'receiptFormat' => ReceiptFormat::forOutlet($outlet->id),
        ]);
    }

    public function store(Request $request, AttendanceService $attendanceService): RedirectResponse
    {
        $data = $request->validate([
            'kas_fisik' => ['required', 'numeric', 'min:0'],
        ]);

        $outlet = $this->currentOutlet();

        $closed = DB::transaction(function () use ($outlet, $data, $attendanceService): string {
            $lockedOutlet = Outlet::whereKey($outlet->id)->lockForUpdate()->firstOrFail();
            $shift = Shift::where('outlet_id', $outlet->id)
                ->where('kasir_id', Auth::id())
                ->where('status', 'berjalan')
                ->lockForUpdate()
                ->first();

            if (! $shift) {
                return 'missing';
            }

            $kasirShift = UserOutletRole::shiftForOutletUser((int) $shift->kasir_id, $outlet->id);
            $requiresClosingStock = $kasirShift !== 1;

            if ($requiresClosingStock && ! ClosingStock::where('shift_id', $shift->id)->exists()) {
                return 'no_closing_stock';
            }

            app(OrderCancellationService::class)->autoApprovePendingForShift($shift, Auth::user());

            $summary = $this->shiftSummary($shift);
            $modalBerikutnya = $lockedOutlet->modal_awal !== null
                ? (float) $lockedOutlet->modal_awal
                : (float) $shift->modal_awal;
            $selisih = $data['kas_fisik'] - $summary['kasSistem'];

            $shift->update([
                'kas_fisik' => $data['kas_fisik'],
                'modal_berikutnya' => $modalBerikutnya,
                'selisih' => $selisih,
                'closed_at' => now(),
                'status' => 'ditutup',
            ]);

            $attendanceService->closeOpenLogsForShift($shift);

            // Kirim setoran shift langsung ke Admin Pusat (tanpa perantara SPV Regional).
            $closedShift = $shift->fresh();
            if (! $closedShift->cashHandover()->exists()) {
                $setoran = (float) $closedShift->setoranAmount();
                $handover = CashHandover::create([
                    'outlet_id' => $outlet->id,
                    'spv_id' => null,
                    'total_kas_fisik' => $setoran,
                    'expected_amount' => $setoran,
                    'status' => 'disetor',
                    'taken_at' => $closedShift->closed_at,
                    'deposited_at' => $closedShift->closed_at,
                ]);
                $handover->shifts()->attach($closedShift->id);

                ActivityLogger::log(
                    'cash.deposited',
                    "Setoran shift {$outlet->name} sebesar Rp".number_format($setoran, 0, ',', '.').' dikirim ke Admin Pusat untuk konfirmasi',
                    $handover,
                    ['setoran' => $setoran, 'shift_id' => $closedShift->id],
                );
            }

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
