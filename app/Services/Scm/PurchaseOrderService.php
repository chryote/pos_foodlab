<?php

namespace App\Services\Scm;

use App\Models\PurchaseOrder;
use App\Models\User;
use App\Services\ActivityLogger;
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
        if ($purchaseOrder->status !== 'menunggu_approval_spv') {
            throw new RuntimeException('PO ini sudah tidak menunggu approval SPV.');
        }

        $revisions = collect($revisions)->keyBy('id');
        $final = [];
        $changed = false;

        foreach ($purchaseOrder->items as $item) {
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

        $note = $note !== null && trim($note) !== '' ? trim($note) : null;

        if ($changed && $note === null) {
            throw new RuntimeException('Alasan wajib diisi karena jumlah yang disetujui berbeda dari permintaan outlet.');
        }

        foreach ($purchaseOrder->items as $item) {
            $item->update(['qty_disetujui' => $final[$item->id]]);
        }

        $purchaseOrder->update([
            'status' => 'disetujui_spv',
            'approved_by' => $approvedBy->id,
            'approved_at' => now(),
            'decision_note' => $note,
        ]);

        ActivityLogger::log('po.approved', "Menyetujui order bahan {$purchaseOrder->po_no}".($changed ? ' (jumlah direvisi: '.$note.')' : ''), $purchaseOrder, [
            'po_no' => $purchaseOrder->po_no,
            'direvisi' => $changed,
        ], $approvedBy);

        return $purchaseOrder;
    }

    /** Tolak PO — alasan WAJIB. Item PO otomatis yang ditolak ditahan `config('ordering.reject_cooldown_days')` hari. */
    public function reject(PurchaseOrder $purchaseOrder, User $approvedBy, ?string $note = null): PurchaseOrder
    {
        if ($purchaseOrder->status !== 'menunggu_approval_spv') {
            throw new RuntimeException('PO ini sudah tidak menunggu approval SPV.');
        }

        if ($note === null || trim($note) === '') {
            throw new RuntimeException('Alasan penolakan wajib diisi.');
        }

        $purchaseOrder->update([
            'status' => 'ditolak_spv',
            'approved_by' => $approvedBy->id,
            'approved_at' => now(),
            'decision_note' => trim($note),
        ]);

        ActivityLogger::log('po.rejected', "Menolak order bahan {$purchaseOrder->po_no}: ".trim($note), $purchaseOrder, ['po_no' => $purchaseOrder->po_no, 'alasan' => trim($note)], $approvedBy);

        return $purchaseOrder;
    }
}
