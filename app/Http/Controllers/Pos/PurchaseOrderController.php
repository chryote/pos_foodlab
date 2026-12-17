<?php

namespace App\Http\Controllers\Pos;

use App\Http\Controllers\Controller;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Services\Scm\PurchaseOrderService;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Approve/reject hanya bisa diakses lewat sesi SPV aktif (middleware
 * `spv.active`, sama seperti approve/reject cancellation_requests di Fase 11
 * POS) — `approved_by` diisi SPV yang sungguhan sedang login.
 *
 * Logic asli dipindah ke `PurchaseOrderService` (2026-09-23) supaya bisa
 * dipakai juga dari panel Filament SPV Regional (approve lintas-outlet,
 * tidak perlu hadir fisik) tanpa duplikasi — controller ini jadi tipis,
 * cuma resolve SPV yang login dari sesi lalu panggil Service yang sama.
 * Guard status (dulu diam-diam `return back()`) sekarang RuntimeException
 * dari Service — di-catch di sini supaya perilaku Inertia TIDAK berubah.
 */
class PurchaseOrderController extends Controller
{
    public function approve(Request $request, PurchaseOrder $purchaseOrder, PurchaseOrderService $service)
    {
        $data = $request->validate([
            'items' => ['sometimes', 'array'],
            'items.*.id' => ['required_with:items', 'integer', 'exists:purchase_order_items,id'],
            'items.*.qty_disetujui' => ['required_with:items', 'numeric', 'min:0'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $approvedBy = User::findOrFail($request->session()->get('spv_session.user_id'));

        try {
            $service->approve($purchaseOrder, $data['items'] ?? [], $approvedBy, $data['note'] ?? null);
        } catch (RuntimeException $e) {
            return back()->withErrors(['poApprove' => $e->getMessage()]);
        }

        return back()->with('success', "PO {$purchaseOrder->po_no} disetujui SPV.");
    }

    public function reject(Request $request, PurchaseOrder $purchaseOrder, PurchaseOrderService $service)
    {
        $data = $request->validate(['note' => ['required', 'string', 'max:500']], ['note.required' => 'Alasan penolakan wajib diisi.']);
        $approvedBy = User::findOrFail($request->session()->get('spv_session.user_id'));

        try {
            $service->reject($purchaseOrder, $approvedBy, $data['note']);
        } catch (RuntimeException $e) {
            return back()->withErrors(['poApprove' => $e->getMessage()]);
        }

        return back()->with('success', "PO {$purchaseOrder->po_no} ditolak SPV.");
    }
}
