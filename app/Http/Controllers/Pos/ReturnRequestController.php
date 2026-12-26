<?php

namespace App\Http\Controllers\Pos;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Pos\Concerns\ResolvesCurrentOutlet;
use App\Models\ReturnRequest;
use App\Models\User;
use App\Services\DocumentService;
use App\Services\IdempotencyConflictException;
use App\Services\IdempotencyService;
use App\Services\Scm\ReturnRequestService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use RuntimeException;

class ReturnRequestController extends Controller
{
    use ResolvesCurrentOutlet;

    /** Pengajuan retur per bahan (qty + alasan) dengan foto bukti — foto wajib untuk barang rusak. */
    public function store(Request $request, ReturnRequestService $service, DocumentService $documents, IdempotencyService $idempotency)
    {
        $data = $request->validate([
            'idempotency_key' => ['nullable', 'string', 'max:100'],
            'type' => ['required', 'in:barang_rusak,kelebihan_stok'],
            'delivery_invoice_id' => ['nullable', 'exists:delivery_invoices,id'],
            'note' => ['nullable', 'string', 'max:500'],
            'items' => ['required', 'array', 'min:1', 'max:40'],
            'items.*.ingredient_id' => ['required', 'exists:ingredients,id'],
            'items.*.qty' => ['required', 'numeric', 'gt:0'],
            'items.*.reason' => ['nullable', Rule::in(array_keys(ReturnRequestService::RUSAK_REASONS))],
            'photos' => ['nullable', 'array', 'max:'.ReturnRequestService::MAX_PHOTOS],
            'photos.*' => ['image', 'max:5120'],
        ], [
            'items.required' => 'Pilih minimal satu bahan yang diretur.',
            'items.min' => 'Pilih minimal satu bahan yang diretur.',
            'photos.max' => 'Foto bukti maksimal '.ReturnRequestService::MAX_PHOTOS.' lembar.',
            'photos.*.image' => 'Foto bukti harus berupa gambar.',
        ]);

        $outlet = $this->currentOutlet();
        $idempotencyKey = $idempotency->extractKey($request);
        $scope = "pos.return-requests.store:outlet:{$outlet->id}";
        $payload = [
            'type' => $data['type'],
            'delivery_invoice_id' => isset($data['delivery_invoice_id']) ? (int) $data['delivery_invoice_id'] : null,
            'note' => $data['note'] ?? null,
            'items' => collect($data['items'])->map(fn (array $row): array => [
                'ingredient_id' => (int) $row['ingredient_id'],
                'qty' => (float) $row['qty'],
                'reason' => $row['reason'] ?? null,
            ])->values()->all(),
        ];

        try {
            if ($completed = $idempotency->findCompleted($scope, $idempotencyKey, $payload)) {
                return back()->with('success', $completed['response']['message'] ?? 'Pengajuan retur terkirim ke SPV.');
            }
        } catch (IdempotencyConflictException $e) {
            return back()->withErrors(['retur' => $e->getMessage()]);
        }

        $uploaded = $documents->uploadMany(
            $request->file('photos', []),
            directory: 'returns',
            disk: $documents->publicDisk(),
            uploadedBy: Auth::user(),
            collection: 'returns',
        );
        $paths = $uploaded->pluck('path')->all();

        try {
            $outcome = $idempotency->run($scope, $idempotencyKey, $payload, function () use ($service, $documents, $uploaded, $outlet, $data, $paths) {
                $returnRequest = $service->submit(
                    $outlet,
                    Auth::user(),
                    $data['type'],
                    $data['delivery_invoice_id'] ?? null,
                    $data['note'] ?? null,
                    $data['items'],
                    $paths
                );
                $documents->attachTo($uploaded, $returnRequest);

                return [
                    'result' => $returnRequest,
                    'resource_type' => ReturnRequest::class,
                    'resource_id' => $returnRequest->id,
                    'response' => ['message' => 'Pengajuan retur terkirim ke SPV.'],
                ];
            });
        } catch (IdempotencyConflictException|RuntimeException $e) {
            $documents->delete($uploaded);   // pengajuan ditolak: jangan sisakan foto yatim

            return back()->withErrors(['retur' => $e->getMessage()]);
        }

        if ($outcome['replayed']) {
            $documents->delete($uploaded);
        }

        return back()->with('success', $outcome['response']['message'] ?? 'Pengajuan retur terkirim ke SPV.');
    }

    /**
     * Approve/reject hanya bisa diakses lewat sesi SPV aktif (middleware
     * `spv.active`) — sama pola dengan approve/reject cancellation_requests
     * dan purchase_orders (Fase 2 SCM).
     */
    public function approve(Request $request, ReturnRequest $returnRequest, ReturnRequestService $service)
    {
        try {
            $service->approve($returnRequest, User::findOrFail($request->session()->get('spv_session.user_id')));
        } catch (RuntimeException $e) {
            return back()->withErrors(['returApprove' => $e->getMessage()]);
        }

        return back()->with('success', 'Retur disetujui SPV.');
    }

    public function reject(Request $request, ReturnRequest $returnRequest, ReturnRequestService $service)
    {
        $data = $request->validate(['note' => ['required', 'string', 'max:500']], ['note.required' => 'Alasan penolakan wajib diisi.']);

        try {
            $service->reject($returnRequest, User::findOrFail($request->session()->get('spv_session.user_id')), $data['note']);
        } catch (RuntimeException $e) {
            return back()->withErrors(['returReject' => $e->getMessage()]);
        }

        return back()->with('success', 'Retur ditolak SPV.');
    }
}
