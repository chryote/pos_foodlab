<?php

namespace App\Services\Pos;

use App\Models\CancellationRequest;
use App\Models\ClosingStock;
use App\Models\Order;
use App\Models\Shift;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\Keu\LedgerPostingService;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Pengajuan dan persetujuan pembatalan pesanan POS.
 *
 * Kasir mengajukan pembatalan untuk pesanan aktif (`diproses` atau `siap`) dari layar Antrian;
 * Admin Pusat meninjau (menyetujui atau menolak dengan catatan wajib) atau membatalkan
 * pesanan aktif secara langsung lewat panel Admin di bawah menu Sistem.
 * Jika outlet sudah menyelesaikan Closing Stock untuk shift terkait, pengajuan pembatalan
 * disetujui otomatis oleh sistem dengan catatan jelas pada dashboard admin.
 */
class OrderCancellationService
{
    /** @var array<int, string> */
    public const CANCELLABLE_STATUSES = ['diproses', 'siap'];

    public const AUTO_APPROVE_NOTE = 'Disetujui otomatis oleh sistem karena outlet sudah melakukan Closing Stock.';

    public function __construct(
        private readonly CouponService $coupons,
        private readonly LedgerPostingService $ledger,
    ) {}

    public function request(Order $order, User $kasir, ?string $note = null): CancellationRequest
    {
        return DB::transaction(function () use ($order, $kasir, $note): CancellationRequest {
            $lockedOrder = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();

            if (! in_array($lockedOrder->status, self::CANCELLABLE_STATUSES, true)) {
                throw new RuntimeException('Pesanan ini sudah selesai, tidak bisa diajukan pembatalan.');
            }

            $hasPending = CancellationRequest::where('order_id', $lockedOrder->id)
                ->where('status', 'menunggu')
                ->lockForUpdate()
                ->exists();

            if ($hasPending) {
                throw new RuntimeException('Sudah ada pengajuan pembatalan yang menunggu untuk pesanan ini.');
            }

            $cleanNote = filled($note) ? mb_substr(trim((string) $note), 0, 500) : null;

            $cancellation = CancellationRequest::create([
                'order_id' => $lockedOrder->id,
                'requested_by' => $kasir->id,
                'note' => $cleanNote,
                'status' => 'menunggu',
                'requested_at' => now(),
            ]);

            ActivityLogger::log(
                'pos.cancellation_requested',
                "Mengajukan pembatalan pesanan #{$lockedOrder->queue_no} ({$lockedOrder->invoice_no})",
                $cancellation,
                array_filter([
                    'total' => (float) $lockedOrder->total,
                    'catatan' => $cleanNote,
                ]),
                $kasir,
            );

            if (ClosingStock::where('shift_id', $lockedOrder->shift_id)->exists()) {
                $this->finalizeApproval($cancellation, $lockedOrder, null, self::AUTO_APPROVE_NOTE, true, $kasir);
            }

            return $cancellation->fresh();
        });
    }

    public function approve(CancellationRequest $cancellationRequest, User $admin, string $note): CancellationRequest
    {
        $cleanNote = trim($note);

        if ($cleanNote === '') {
            throw new RuntimeException('Alasan pembatalan wajib diisi.');
        }

        $cleanNote = mb_substr($cleanNote, 0, 500);

        return DB::transaction(function () use ($cancellationRequest, $admin, $cleanNote): CancellationRequest {
            $locked = CancellationRequest::whereKey($cancellationRequest->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'menunggu') {
                throw new RuntimeException('Pengajuan pembatalan ini sudah diproses.');
            }

            $order = Order::whereKey($locked->order_id)->lockForUpdate()->firstOrFail();

            if (! in_array($order->status, self::CANCELLABLE_STATUSES, true)) {
                throw new RuntimeException('Hanya pesanan dengan status Diproses atau Siap yang dapat dibatalkan.');
            }

            $this->finalizeApproval($locked, $order, $admin, $cleanNote, false, $admin);

            return $locked->fresh();
        });
    }

    public function reject(CancellationRequest $cancellationRequest, User $admin, string $note): CancellationRequest
    {
        $cleanNote = trim($note);

        if ($cleanNote === '') {
            throw new RuntimeException('Alasan penolakan wajib diisi.');
        }

        $cleanNote = mb_substr($cleanNote, 0, 500);

        return DB::transaction(function () use ($cancellationRequest, $admin, $cleanNote): CancellationRequest {
            $locked = CancellationRequest::whereKey($cancellationRequest->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'menunggu') {
                throw new RuntimeException('Pengajuan pembatalan ini sudah diproses.');
            }

            $order = Order::whereKey($locked->order_id)->lockForUpdate()->firstOrFail();

            $locked->update([
                'status' => 'ditolak',
                'approved_by' => $admin->id,
                'decision_note' => $cleanNote,
                'resolved_at' => now(),
            ]);

            ActivityLogger::log(
                'pos.cancellation_rejected',
                "Menolak pembatalan pesanan #{$order->queue_no} ({$order->invoice_no})",
                $locked,
                ['alasan' => $cleanNote],
                $admin,
            );

            return $locked->fresh();
        });
    }

    public function cancelOrderDirectly(Order $order, User $admin, string $note): CancellationRequest
    {
        $cleanNote = trim($note);

        if ($cleanNote === '') {
            throw new RuntimeException('Alasan pembatalan wajib diisi.');
        }

        $cleanNote = mb_substr($cleanNote, 0, 500);

        return DB::transaction(function () use ($order, $admin, $cleanNote): CancellationRequest {
            $lockedOrder = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();

            if (! in_array($lockedOrder->status, self::CANCELLABLE_STATUSES, true)) {
                throw new RuntimeException('Hanya pesanan dengan status Diproses atau Siap yang dapat dibatalkan.');
            }

            $existingPending = CancellationRequest::where('order_id', $lockedOrder->id)
                ->where('status', 'menunggu')
                ->lockForUpdate()
                ->first();

            if ($existingPending) {
                $cancellation = $existingPending;
            } else {
                $now = now();
                $cancellation = CancellationRequest::create([
                    'order_id' => $lockedOrder->id,
                    'requested_by' => $admin->id,
                    'note' => null,
                    'status' => 'menunggu',
                    'requested_at' => $now,
                ]);
            }

            $this->finalizeApproval(
                $cancellation,
                $lockedOrder,
                $admin,
                $cleanNote,
                false,
                $admin,
                $existingPending === null,
            );

            return $cancellation->fresh();
        });
    }

    /** Setujui otomatis seluruh pengajuan pembatalan yang masih menunggu pada shift ini saat Closing Stock selesai. */
    public function autoApprovePendingForShift(Shift $shift, ?User $actor = null): int
    {
        return DB::transaction(function () use ($shift, $actor): int {
            $pendingRequests = CancellationRequest::query()
                ->where('status', 'menunggu')
                ->whereHas('order', fn ($query) => $query->where('shift_id', $shift->id))
                ->lockForUpdate()
                ->get();

            $approvedCount = 0;

            foreach ($pendingRequests as $request) {
                $lockedOrder = Order::whereKey($request->order_id)->lockForUpdate()->first();

                if (! $lockedOrder || ! in_array($lockedOrder->status, self::CANCELLABLE_STATUSES, true)) {
                    continue;
                }

                $this->finalizeApproval(
                    $request,
                    $lockedOrder,
                    null,
                    self::AUTO_APPROVE_NOTE,
                    true,
                    $actor,
                );

                $approvedCount++;
            }

            return $approvedCount;
        });
    }

    private function finalizeApproval(
        CancellationRequest $cancellation,
        Order $order,
        ?User $admin,
        string $note,
        bool $automatic,
        ?User $actor,
        bool $directWithoutPending = false,
    ): void {
        $cancellation->update([
            'status' => 'disetujui',
            'approved_by' => $admin?->id,
            'decision_note' => $note,
            'resolved_at' => now(),
        ]);

        $order->update(['status' => 'dibatalkan']);
        $this->ledger->reverseOrder($order);
        $this->coupons->restoreForCancelledOrder($order);

        $description = match (true) {
            $automatic => "Menyetujui otomatis pembatalan pesanan #{$order->queue_no} ({$order->invoice_no}) karena Closing Stock selesai",
            $directWithoutPending => "Membatalkan pesanan #{$order->queue_no} ({$order->invoice_no})",
            default => "Menyetujui pembatalan pesanan #{$order->queue_no} ({$order->invoice_no})",
        };

        $context = [
            'total' => (float) $order->total,
            'alasan' => $note,
        ];
        if ($automatic) {
            $context['otomatis'] = true;
        }
        if ($directWithoutPending) {
            $context['langsung'] = true;
        }

        ActivityLogger::log(
            'pos.cancellation_approved',
            $description,
            $cancellation,
            $context,
            $actor,
        );
    }
}
