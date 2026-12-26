<?php

namespace App\Services\Scm;

use App\Models\PurchaseOrder;
use App\Models\User;
use App\Services\ActivityLogger;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Diekstrak dari `Pos\PurchaseOrderController` (2026-09-23) supaya bisa
 * dipakai dari 2 tempat sekaligus — jalur Inertia lama (overlay SPV di
 * kasir, approve sambil di outlet) DAN Resource Filament baru (approve
 * dari panel, lintas-outlet) — tanpa duplikasi logic. Guard status
 * (RuntimeException, pola sama seperti ProductionBatchService/dst) baru
 * ditambahkan di sini — controller lama dulu diam-diam `return back()`
 * tanpa pesan kalau status sudah bukan `menunggu_approval_spv`; sekarang
 * dilempar exception supaya Filament bisa tampilkan notifikasi, dan
 * controller Inertia meng-catch-nya untuk balik ke `back()` seperti
 * sebelumnya (perilaku Inertia TIDAK berubah).
 */
class PurchaseOrderService
{
    /**
     * Setujui PO. Jumlah boleh direvisi; bila ADA yang berbeda dari permintaan, `$note` (alasan) wajib. Semua jumlah 0
     * ditolak (gunakan Tolak) — PO kosong hanya membuang pekerjaan Produksi.
     */
    public function approve(PurchaseOrder $purchaseOrder, array $revisions, User $approvedBy, ?string $note = null): PurchaseOrder
    {
        $revisions = collect($revisions)->keyBy('id');
        $note = $note !== null && trim($note) !== '' ? trim($note) : null;
        $changed = false;

        $locked = DB::transaction(function () use ($purchaseOrder, $revisions, $approvedBy, $note, &$changed): PurchaseOrder {
            $locked = PurchaseOrder::whereKey($purchaseOrder->id)
                ->with('items.ingredient')
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== 'menunggu_approval_spv') {
                throw new RuntimeException('PO ini sudah tidak menunggu approval SPV.');
            }

            $final = [];
            $changed = false;

            foreach ($locked->items as $item) {
                $qty = $revisions->has($item->id) ? $revisions[$item->id]['qty_disetujui'] : $item->qty_diminta;

                if (! is_numeric($qty) || (float) $qty < 0) {
                    throw new RuntimeException('Jumlah disetujui tidak valid untuk '.($item->ingredient?->name ?? 'salah satu bahan').'.');
                }

                $final[$item->id] = (float) $qty;
                $changed = $changed || abs((float) $qty - (float) $item->qty_diminta) > 1e-9;
            }

            if (array_sum($final) <= 0) {
                throw new RuntimeException('Semua jumlah disetujui bernilai 0 — gunakan "Tolak" bila order ini tidak disetujui.');
            }

            if ($changed && $note === null) {
                throw new RuntimeException('Alasan wajib diisi karena jumlah yang disetujui berbeda dari permintaan outlet.');
            }

            foreach ($locked->items as $item) {
                $item->update(['qty_disetujui' => $final[$item->id]]);
            }

            $locked->update([
                'status' => 'disetujui_spv',
                'approved_by' => $approvedBy->id,
                'approved_at' => now(),
                'decision_note' => $note,
            ]);

            return $locked->fresh();
        });

        ActivityLogger::log('po.approved', "Menyetujui order bahan {$locked->po_no}".($changed ? ' (jumlah direvisi: '.$note.')' : ''), $locked, [
            'po_no' => $locked->po_no,
            'direvisi' => $changed,
        ], $approvedBy);

        return $locked;
    }

    /** Tolak PO — alasan WAJIB. Item PO otomatis yang ditolak ditahan `config('ordering.reject_cooldown_days')` hari. */
    public function reject(PurchaseOrder $purchaseOrder, User $approvedBy, ?string $note = null): PurchaseOrder
    {
        if ($note === null || trim($note) === '') {
            throw new RuntimeException('Alasan penolakan wajib diisi.');
        }

        $cleanNote = trim($note);

        $locked = DB::transaction(function () use ($purchaseOrder, $approvedBy, $cleanNote): PurchaseOrder {
            $locked = PurchaseOrder::whereKey($purchaseOrder->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'menunggu_approval_spv') {
                throw new RuntimeException('PO ini sudah tidak menunggu approval SPV.');
            }

            $locked->update([
                'status' => 'ditolak_spv',
                'approved_by' => $approvedBy->id,
                'approved_at' => now(),
                'decision_note' => $cleanNote,
            ]);

            return $locked->fresh();
        });

        ActivityLogger::log('po.rejected', "Menolak order bahan {$locked->po_no}: {$cleanNote}", $locked, ['po_no' => $locked->po_no, 'alasan' => $cleanNote], $approvedBy);

        return $locked;
    }
}
