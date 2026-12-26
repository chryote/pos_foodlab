<?php

namespace App\Http\Controllers\Pos;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Pos\Concerns\ResolvesCurrentOutlet;
use App\Models\CancellationRequest;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\ReceiptFormat;
use App\Services\Pos\OrderCancellationService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use RuntimeException;

class QueueController extends Controller
{
    use ResolvesCurrentOutlet;

    public function index()
    {
        $outlet = $this->currentOutlet();
        $mapped = $this->todayOrders($outlet->id);

        return Inertia::render('Pos/Antrian', [
            'outlet' => ['id' => $outlet->id, 'name' => $outlet->name, 'address' => $outlet->address],
            'receiptFormat' => ReceiptFormat::forOutlet($outlet->id),
            'printerDefault' => in_array(config('pos.printer_default'), ['preview', 'bluetooth', 'usb', 'browser'], true) ? config('pos.printer_default') : 'preview',
            'diproses' => $mapped->filter(fn ($o) => $o['status'] === 'diproses' && ! $o['pendingCancellation'])->values(),
            'siap' => $mapped->filter(fn ($o) => $o['status'] === 'siap' && ! $o['pendingCancellation'])->values(),
            'pendingCancel' => $mapped->filter(fn ($o) => $o['pendingCancellation'])->values(),
            'riwayat' => $mapped->filter(fn ($o) => in_array($o['status'], ['diambil', 'dibatalkan']))->values(),
            // Keputusan Admin Pusat atas permintaan pembatalan yang belum dilihat kasir: disetujui = hijau, ditolak = abu-abu.
            'decisions' => $this->unseenDecisions($outlet->id),
        ]);
    }

    /** Kasir sudah melihat keputusan Admin (dipanggil layar Antrian setelah banner tampil). */
    public function acknowledgeDecisions()
    {
        $outlet = $this->currentOutlet();

        CancellationRequest::whereHas('order', fn ($q) => $q->where('outlet_id', $outlet->id))
            ->whereIn('status', ['disetujui', 'ditolak'])->whereNull('acknowledged_at')
            ->update(['acknowledged_at' => now()]);

        return back();
    }

    /** @return Collection<int, array{id:int, queueNo:int, status:string, decisionNote:?string, resolvedAt:?string}> */
    protected function unseenDecisions(int $outletId)
    {
        return CancellationRequest::with('order')
            ->whereHas('order', fn ($q) => $q->where('outlet_id', $outletId))
            ->whereDate('requested_at', today())
            ->whereIn('status', ['disetujui', 'ditolak'])->whereNull('acknowledged_at')
            ->orderBy('resolved_at')->get()
            ->map(fn ($r) => [
                'id' => $r->id,
                'queueNo' => $r->order->queue_no,
                'status' => $r->status,
                'decisionNote' => $r->decision_note,
                'resolvedAt' => $r->resolved_at?->toIso8601String(),
            ])
            ->values();
    }

    /**
     * Tampilan layar TV untuk pelanggan — publik (tanpa login kasir), cuma
     * nomor antrian + status, tanpa detail item.
     */
    public function tvBoard(Request $request)
    {
        // Publik. Outlet ditentukan: (1) ?outlet=ID (alamat khusus TV tiap outlet), (2) sesi POS aktif
        // (membuka dari browser kasir yang sedang login), (3) bila tidak ada keduanya: halaman PILIH OUTLET —
        // jangan diam-diam menampilkan outlet pertama (data antrian outlet lain akan tampak "tidak ter-update").
        $outlet = $request->integer('outlet') ? Outlet::find($request->integer('outlet')) : null;

        if (! $outlet && ($outletId = $request->session()->get('pos_outlet_id'))) {
            $outlet = Outlet::find($outletId);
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

        $result = DB::transaction(function () use ($order): string {
            $lockedOrder = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();

            $hasPendingCancel = CancellationRequest::where('order_id', $lockedOrder->id)
                ->where('status', 'menunggu')
                ->lockForUpdate()
                ->exists();

            if ($hasPendingCancel) {
                return 'pending_cancel';
            }

            if ($lockedOrder->status === 'diproses') {
                $lockedOrder->update(['status' => 'siap']);

                return 'updated';
            }

            return 'noop';
        });

        if ($result === 'pending_cancel') {
            return back()->withErrors(['cancel' => 'Pesanan sedang menunggu persetujuan pembatalan.']);
        }

        if ($result === 'updated') {
            return back()->with('success', "Pesanan #{$order->queue_no} siap diambil.");
        }

        return back();
    }

    public function markDiambil(Order $order)
    {
        $this->ensureOwnOutlet($order);

        $result = DB::transaction(function () use ($order): string {
            $lockedOrder = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();

            $hasPendingCancel = CancellationRequest::where('order_id', $lockedOrder->id)
                ->where('status', 'menunggu')
                ->lockForUpdate()
                ->exists();

            if ($hasPendingCancel) {
                return 'pending_cancel';
            }

            if ($lockedOrder->status === 'siap') {
                $lockedOrder->update(['status' => 'diambil']);
            }

            return 'ok';
        });

        if ($result === 'pending_cancel') {
            return back()->withErrors(['cancel' => 'Pesanan sedang menunggu persetujuan pembatalan.']);
        }

        return back()->with('success', "Pesanan #{$order->queue_no} sudah diambil pelanggan.");
    }

    public function requestCancellation(Request $request, Order $order, OrderCancellationService $service)
    {
        $this->ensureOwnOutlet($order);

        $data = $request->validate([
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $cancellation = $service->request($order, Auth::user(), $data['note'] ?? null);
        } catch (RuntimeException $e) {
            return back()->withErrors(['cancel' => $e->getMessage()]);
        }

        if ($cancellation->status === 'disetujui') {
            return back()->with('success', "Permintaan pembatalan #{$order->queue_no} disetujui otomatis karena Closing Stock sudah selesai.");
        }

        return back()->with('success', "Permintaan pembatalan #{$order->queue_no} terkirim ke Admin Pusat.");
    }

    protected function todayOrders(int $outletId)
    {
        return Order::where('outlet_id', $outletId)
            ->whereDate('created_at', today())
            ->with(['cancellationRequest', 'items.product', 'payment', 'coupon', 'kasir'])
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
                'receipt' => [
                    'invoiceNo' => $o->invoice_no,
                    'queueNo' => $o->queue_no,
                    'kasir' => $o->kasir?->name ?? '—',
                    'createdAt' => $o->created_at->toIso8601String(),
                    'items' => $o->items->map(fn ($item) => [
                        'name' => $item->product->name ?? 'Produk dihapus',
                        'qty' => $item->qty,
                        'price' => (float) $item->price,
                    ])->values(),
                    'total' => (float) $o->total,
                    'paymentMethod' => $o->payment_method,
                    'paymentDetail' => $o->payment?->detail,
                    'tunaiDibayar' => (float) ($o->payment?->tunai_dibayar ?? 0),
                    'kembalian' => (float) ($o->payment?->kembalian ?? 0),
                    'couponCode' => $o->coupon?->displayCode(),
                ],
                'pendingCancellation' => $o->cancellationRequest?->status === 'menunggu'
                    ? $o->cancellationRequest->id
                    : null,
            ]);
    }
}
