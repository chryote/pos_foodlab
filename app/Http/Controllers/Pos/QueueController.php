<?php

namespace App\Http\Controllers\Pos;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Pos\Concerns\ResolvesCurrentOutlet;
use App\Models\CancellationRequest;
use App\Models\Order;
use App\Models\Outlet;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

class QueueController extends Controller
{
    use ResolvesCurrentOutlet;

    public function index()
    {
        $outlet = $this->currentOutlet();
        $mapped = $this->todayOrders($outlet->id);

        return Inertia::render('Pos/Antrian', [
            'outlet' => ['id' => $outlet->id, 'name' => $outlet->name],
            'diproses' => $mapped->filter(fn ($o) => $o['status'] === 'diproses' && ! $o['pendingCancellation'])->values(),
            'siap' => $mapped->filter(fn ($o) => $o['status'] === 'siap' && ! $o['pendingCancellation'])->values(),
            'pendingCancel' => $mapped->filter(fn ($o) => $o['pendingCancellation'])->values(),
            'riwayat' => $mapped->filter(fn ($o) => in_array($o['status'], ['diambil', 'dibatalkan']))->values(),
            // Keputusan SPV atas permintaan pembatalan yang belum dilihat kasir: disetujui = hijau, ditolak = abu-abu.
            'decisions' => $this->unseenDecisions($outlet->id),
        ]);
    }

    /** Kasir sudah melihat keputusan SPV (dipanggil layar Antrian setelah banner tampil). */
    public function acknowledgeDecisions()
    {
        $outlet = $this->currentOutlet();

        CancellationRequest::whereHas('order', fn ($q) => $q->where('outlet_id', $outlet->id))
            ->whereIn('status', ['disetujui', 'ditolak'])->whereNull('acknowledged_at')
            ->update(['acknowledged_at' => now()]);

        return back();
    }

    /** @return \Illuminate\Support\Collection<int, array{id:int, queueNo:int, status:string, resolvedAt:?string}> */
    protected function unseenDecisions(int $outletId)
    {
        return CancellationRequest::with('order')
            ->whereHas('order', fn ($q) => $q->where('outlet_id', $outletId))
            ->whereDate('requested_at', today())
            ->whereIn('status', ['disetujui', 'ditolak'])->whereNull('acknowledged_at')
            ->orderBy('resolved_at')->get()
            ->map(fn ($r) => ['id' => $r->id, 'queueNo' => $r->order->queue_no, 'status' => $r->status, 'resolvedAt' => $r->resolved_at?->toIso8601String()])
            ->values();
    }

    /**
     * Tampilan layar TV untuk pelanggan — publik (tanpa login kasir), cuma
     * nomor antrian + status, tanpa detail item.
     */
    public function tvBoard(Request $request)
    {
        // Publik & di luar gate device. Outlet ditentukan: (1) ?outlet=ID (alamat khusus TV tiap outlet), (2) cookie token
        // perangkat kasir yang sah (membuka dari tablet kasir), (3) bila tidak ada keduanya: halaman PILIH OUTLET —
        // jangan diam-diam menampilkan outlet pertama (data antrian outlet lain akan tampak "tidak ter-update").
        $outlet = $request->integer('outlet') ? Outlet::find($request->integer('outlet')) : null;

        if (! $outlet && ($token = $request->cookie('device_token'))) {
            $outletId = \App\Models\DeviceProvisioning::where('device_token', $token)->where('status', 'aktif')->value('outlet_id');
            $outlet = $outletId ? Outlet::find($outletId) : null;
        }

        if (! $outlet) {
            return Inertia::render('Pos/TvBoard', [
                'outlet' => null,
                'outlets' => Outlet::orderBy('name')->get(['id', 'name']),
                'diproses' => [],
                'siap' => [],
            ]);
        }

        $mapped = $this->todayOrders($outlet->id);

        return Inertia::render('Pos/TvBoard', [
            'outlet' => ['id' => $outlet->id, 'name' => $outlet->name],
            'outlets' => [],
            'diproses' => $mapped->filter(fn ($o) => $o['status'] === 'diproses' && ! $o['pendingCancellation'])
                ->map(fn ($o) => ['queueNo' => $o['queueNo'], 'createdAt' => $o['createdAt'], 'items' => $o['itemsSummary']])->values(),
            'siap' => $mapped->filter(fn ($o) => $o['status'] === 'siap' && ! $o['pendingCancellation'])
                ->map(fn ($o) => ['queueNo' => $o['queueNo'], 'items' => $o['itemsSummary']])->values(),
            'serverTime' => now()->toIso8601String(),
        ]);
    }

    /** Kasir hanya boleh mengubah pesanan outlet perangkat ini (bukan outlet lain lewat id yang ditebak). */
    private function ensureOwnOutlet(Order $order): void
    {
        abort_unless($order->outlet_id === $this->currentOutlet()->id, 404);
    }

    public function markSiap(Order $order)
    {
        $this->ensureOwnOutlet($order);

        if ($order->status === 'diproses') {
            $order->update(['status' => 'siap']);

            return back()->with('success', "Pesanan #{$order->queue_no} siap diambil.");
        }

        return back();
    }

    public function markDiambil(Order $order)
    {
        $this->ensureOwnOutlet($order);

        if ($order->status === 'siap') {
            $order->update(['status' => 'diambil']);
        }

        return back()->with('success', "Pesanan #{$order->queue_no} sudah diambil pelanggan.");
    }

    public function requestCancellation(Order $order)
    {
        $this->ensureOwnOutlet($order);

        if (in_array($order->status, ['diambil', 'dibatalkan'])) {
            return back()->withErrors(['cancel' => 'Pesanan ini sudah selesai, tidak bisa diajukan pembatalan.']);
        }

        if ($order->cancellationRequest?->status === 'menunggu') {
            return back()->withErrors(['cancel' => 'Sudah ada pengajuan pembatalan yang menunggu untuk pesanan ini.']);
        }

        CancellationRequest::create([
            'order_id' => $order->id,
            'requested_by' => Auth::id(),
            'status' => 'menunggu',
            'requested_at' => now(),
        ]);

        return back()->with('success', "Permintaan pembatalan #{$order->queue_no} terkirim ke SPV.");
    }

    /**
     * Approve/reject hanya bisa diakses lewat sesi SPV aktif (middleware
     * `spv.active`, lihat Fase 11) — `approved_by` diisi SPV yang sungguhan
     * sedang login, bukan lagi placeholder "SPV pertama yang ditemukan".
     */
    public function approveCancellation(Request $request, CancellationRequest $cancellationRequest)
    {
        abort_unless($cancellationRequest->order->outlet_id === $this->currentOutlet()->id, 404);

        if ($cancellationRequest->status !== 'menunggu') {
            return back();
        }

        $cancellationRequest->update([
            'status' => 'disetujui',
            'approved_by' => $request->session()->get('spv_session.user_id'),
            'resolved_at' => now(),
        ]);
        $cancellationRequest->order->update(['status' => 'dibatalkan']);

        \App\Services\ActivityLogger::log('pos.cancellation_approved', "Menyetujui pembatalan pesanan #{$cancellationRequest->order->queue_no} ({$cancellationRequest->order->invoice_no})", $cancellationRequest, [
            'total' => (float) $cancellationRequest->order->total,
        ], \App\Models\User::find($request->session()->get('spv_session.user_id')));

        return back()->with('success', "Pembatalan #{$cancellationRequest->order->queue_no} disetujui SPV.");
    }

    public function rejectCancellation(Request $request, CancellationRequest $cancellationRequest)
    {
        abort_unless($cancellationRequest->order->outlet_id === $this->currentOutlet()->id, 404);

        if ($cancellationRequest->status !== 'menunggu') {
            return back();
        }

        $cancellationRequest->update([
            'status' => 'ditolak',
            'approved_by' => $request->session()->get('spv_session.user_id'),
            'resolved_at' => now(),
        ]);

        \App\Services\ActivityLogger::log('pos.cancellation_rejected', "Menolak pembatalan pesanan #{$cancellationRequest->order->queue_no} ({$cancellationRequest->order->invoice_no})", $cancellationRequest, [], \App\Models\User::find($request->session()->get('spv_session.user_id')));

        return back()->with('success', "Pembatalan #{$cancellationRequest->order->queue_no} ditolak SPV, pesanan dilanjutkan.");
    }

    protected function todayOrders(int $outletId)
    {
        return Order::where('outlet_id', $outletId)
            ->whereDate('created_at', today())
            ->with(['cancellationRequest', 'items.product'])
            ->orderBy('queue_no')
            ->get()
            ->map(fn ($o) => [
                'id' => $o->id,
                'queueNo' => $o->queue_no,
                'invoiceNo' => $o->invoice_no,
                // Barista butuh tahu APA yang harus dibuat, bukan cuma nomor invoice —
                // ini yang ditampilkan sebagai info utama di kartu Antrian.
                'itemsSummary' => $o->items
                    ->map(fn ($it) => $it->qty.'× '.($it->product->name ?? 'Produk dihapus'))
                    ->implode(', '),
                'total' => (float) $o->total,
                'paymentMethod' => $o->payment_method,
                'status' => $o->status,
                'createdAt' => $o->created_at->toIso8601String(),
                'pendingCancellation' => $o->cancellationRequest?->status === 'menunggu'
                    ? $o->cancellationRequest->id
                    : null,
            ]);
    }
}
