<?php

namespace App\Services\Pos;

use App\Models\CancellationRequest;
use App\Models\Order;
use App\Models\User;
use App\Services\ActivityLogger;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Pengajuan dan persetujuan pembatalan pesanan POS.
 *
 * Kasir mengajukan pembatalan untuk pesanan aktif (`diproses` atau `siap`) dari layar Antrian;
 * Admin Pusat meninjau (menyetujui atau menolak dengan catatan wajib) atau membatalkan
 * pesanan aktif secara langsung lewat panel Admin di bawah menu Sistem.
 */
class OrderCancellationService
{
    /** @var array<int, string> */
    public const CANCELLABLE_STATUSES = ['diproses', 'siap'];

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

            return $cancellation;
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

            $locked->update([
                'status' => 'disetujui',
                'approved_by' => $admin->id,
                'decision_note' => $cleanNote,
                'resolved_at' => now(),
            ]);

            $order->update(['status' => 'dibatalkan']);

            ActivityLogger::log(
                'pos.cancellation_approved',
                "Menyetujui pembatalan pesanan #{$order->queue_no} ({$order->invoice_no})",
                $locked,
                [
                    'total' => (float) $order->total,
                    'alasan' => $cleanNote,
                ],
                $admin,
            );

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
                $existingPending->update([
                    'status' => 'disetujui',
                    'approved_by' => $admin->id,
                    'decision_note' => $cleanNote,
                    'resolved_at' => now(),
                ]);
                $cancellation = $existingPending;
            } else {
                $now = now();
                $cancellation = CancellationRequest::create([
                    'order_id' => $lockedOrder->id,
                    'requested_by' => $admin->id,
                    'note' => null,
                    'status' => 'disetujui',
                    'approved_by' => $admin->id,
                    'decision_note' => $cleanNote,
                    'requested_at' => $now,
                    'resolved_at' => $now,
                ]);
            }

            $lockedOrder->update(['status' => 'dibatalkan']);

            ActivityLogger::log(
                'pos.cancellation_approved',
                "Membatalkan pesanan #{$lockedOrder->queue_no} ({$lockedOrder->invoice_no})",
                $cancellation,
                [
                    'total' => (float) $lockedOrder->total,
                    'alasan' => $cleanNote,
                    'langsung' => $existingPending === null,
                ],
                $admin,
            );

            return $cancellation->fresh();
        });
    }
}
