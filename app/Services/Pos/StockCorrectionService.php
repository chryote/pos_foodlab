<?php

namespace App\Services\Pos;

use App\Filament\Support\CompanyRoleAccess;
use App\Models\DeliveryInvoice;
use App\Models\Ingredient;
use App\Models\IngredientStock;
use App\Models\Outlet;
use App\Models\StockCorrectionRequest;
use App\Models\StockCorrectionRequestItem;
use App\Models\User;
use App\Services\ActivityLogger;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Pengajuan dan persetujuan koreksi stok outlet (`mode = set`).
 *
 * Koreksi yang dilakukan oleh Admin Pusat disimpan sebagai pengajuan berstatus
 * `menunggu` dan baru mengubah stok sistem (`ingredient_stocks`,
 * `outlet_stock_lots`, `stock_movements`) setelah disetujui oleh akun Holding
 * (`manajer_holding`). Koreksi yang dibuat langsung oleh Holding berlaku
 * seketika tanpa antrean persetujuan kedua.
 */
class StockCorrectionService
{
    /**
     * @param  list<array{
     *     ingredient: Ingredient,
     *     qty: float,
     *     expected_current_stock: float,
     *     lot_no?: ?string,
     *     expiry_date?: ?string,
     * }>  $items
     */
    public function submit(
        Outlet $outlet,
        array $items,
        string $reasonKey,
        ?string $note,
        User $requestedBy,
        ?string $invoiceCode = null,
        ?int $deliveryInvoiceId = null,
        ?string $idempotencyKey = null,
    ): StockCorrectionRequest {
        if ($items === []) {
            throw new RuntimeException('Tidak ada perubahan stok untuk diajukan.');
        }

        if (! array_key_exists($reasonKey, OutletLotService::ADMIN_REASONS)) {
            throw new RuntimeException('Alasan perubahan stok tidak valid.');
        }

        $cleanNote = trim((string) $note);
        if ($reasonKey === 'lainnya' && $cleanNote === '') {
            throw new RuntimeException('Keterangan wajib diisi untuk alasan "Lainnya".');
        }

        $cleanInvoiceCode = trim((string) $invoiceCode);
        $cleanInvoiceCode = $cleanInvoiceCode === '' ? null : $cleanInvoiceCode;
        if ($cleanInvoiceCode !== null && preg_match('/^[A-Za-z0-9]+$/', $cleanInvoiceCode) !== 1) {
            throw new RuntimeException('Kode invoice harus berupa karakter alfanumerik (huruf dan angka).');
        }

        $cleanIdempotencyKey = trim((string) $idempotencyKey);
        $cleanIdempotencyKey = $cleanIdempotencyKey === '' ? null : $cleanIdempotencyKey;

        if ($cleanIdempotencyKey !== null) {
            $existing = StockCorrectionRequest::query()
                ->with(['outlet', 'requestedBy', 'items.ingredient'])
                ->where('idempotency_key', $cleanIdempotencyKey)
                ->first();

            if ($existing) {
                return $existing;
            }
        }

        if ($deliveryInvoiceId !== null && ! DeliveryInvoice::query()->whereKey($deliveryInvoiceId)->exists()) {
            throw new RuntimeException('Invoice pengiriman tidak ditemukan.');
        }

        $seenIngredients = [];
        foreach ($items as $entry) {
            $ingredient = $entry['ingredient'];
            if (isset($seenIngredients[$ingredient->id])) {
                throw new RuntimeException("{$ingredient->name} tercatat lebih dari satu kali dalam pengajuan.");
            }
            $seenIngredients[$ingredient->id] = true;

            if ((float) $entry['qty'] < 0) {
                throw new RuntimeException("Stok fisik {$ingredient->name} tidak boleh negatif.");
            }
        }

        $request = DB::transaction(function () use (
            $outlet,
            $items,
            $reasonKey,
            $cleanNote,
            $requestedBy,
            $cleanInvoiceCode,
            $deliveryInvoiceId,
            $cleanIdempotencyKey,
        ): StockCorrectionRequest {
            if ($cleanIdempotencyKey !== null) {
                $existing = StockCorrectionRequest::query()
                    ->where('idempotency_key', $cleanIdempotencyKey)
                    ->first();

                if ($existing) {
                    return $existing;
                }
            }

            foreach ($items as $entry) {
                /** @var Ingredient $ingredient */
                $ingredient = $entry['ingredient'];
                $expectedCurrent = (float) $entry['expected_current_stock'];

                IngredientStock::insertOrIgnore([
                    'outlet_id' => $outlet->id,
                    'ingredient_id' => $ingredient->id,
                    'current_stock' => 0,
                ]);
                $stock = IngredientStock::query()
                    ->where('outlet_id', $outlet->id)
                    ->where('ingredient_id', $ingredient->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if (abs((float) $stock->current_stock - $expectedCurrent) > 1e-6) {
                    throw new RuntimeException('Stok sistem sudah berubah sejak form dibuka — muat ulang halaman lalu ulangi pengajuan koreksi.');
                }

                if (round((float) $entry['qty'] - (float) $stock->current_stock, 4) == 0.0) {
                    throw new RuntimeException("Stok fisik {$ingredient->name} sama dengan stok sistem (tidak ada perubahan).");
                }
            }

            $request = StockCorrectionRequest::create([
                'request_no' => $this->generateRequestNo(),
                'outlet_id' => $outlet->id,
                'requested_by' => $requestedBy->id,
                'reason' => $reasonKey,
                'invoice_code' => $cleanInvoiceCode,
                'delivery_invoice_id' => $deliveryInvoiceId,
                'note' => $cleanNote !== '' ? $cleanNote : null,
                'status' => 'menunggu',
                'idempotency_key' => $cleanIdempotencyKey,
            ]);

            foreach ($items as $entry) {
                /** @var Ingredient $ingredient */
                $ingredient = $entry['ingredient'];
                $cleanLot = trim((string) ($entry['lot_no'] ?? ''));
                $expiryDate = filled($entry['expiry_date'] ?? null)
                    ? Carbon::parse($entry['expiry_date'])->toDateString()
                    : null;

                StockCorrectionRequestItem::create([
                    'stock_correction_request_id' => $request->id,
                    'ingredient_id' => $ingredient->id,
                    'expected_current_stock' => (float) $entry['expected_current_stock'],
                    'counted_qty' => (float) $entry['qty'],
                    'lot_no' => $cleanLot !== '' ? $cleanLot : null,
                    'expiry_date' => $expiryDate,
                ]);
            }

            return $request;
        });

        $request->load(['outlet', 'requestedBy', 'items.ingredient']);

        ActivityLogger::log(
            'outlet.stock_correction_requested',
            "Mengajukan koreksi stok {$request->request_no} di {$outlet->name} ({$request->items->count()} bahan)",
            $request,
            [
                'request_no' => $request->request_no,
                'outlet' => $outlet->name,
                'alasan' => $reasonKey,
                'jumlah_item' => $request->items->count(),
                'invoice_code' => $request->invoice_code,
            ],
            $requestedBy,
        );

        return $request;
    }

    public function approve(StockCorrectionRequest $request, User $approver, ?string $reviewNote = null): StockCorrectionRequest
    {
        if (! CompanyRoleAccess::isHolding($approver)) {
            throw new RuntimeException('Hanya akun Holding yang dapat menyetujui koreksi stok.');
        }

        $cleanReviewNote = trim((string) $reviewNote);

        $approved = DB::transaction(function () use ($request, $approver, $cleanReviewNote): StockCorrectionRequest {
            /** @var StockCorrectionRequest $locked */
            $locked = StockCorrectionRequest::query()
                ->with(['outlet', 'requestedBy', 'items.ingredient'])
                ->whereKey($request->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== 'menunggu') {
                throw new RuntimeException('Pengajuan koreksi stok ini sudah diproses sebelumnya.');
            }

            $outlet = $locked->outlet;
            $requester = $locked->requestedBy;
            $lots = app(OutletLotService::class);
            $approvalSuffix = "({$locked->request_no}, disetujui {$approver->name})";
            $effectiveNote = trim(($locked->note ? $locked->note.' ' : '').$approvalSuffix);

            foreach ($locked->items as $item) {
                $ingredient = $item->ingredient;
                if (! $ingredient) {
                    throw new RuntimeException('Bahan pada pengajuan koreksi tidak ditemukan.');
                }

                IngredientStock::insertOrIgnore([
                    'outlet_id' => $outlet->id,
                    'ingredient_id' => $ingredient->id,
                    'current_stock' => 0,
                ]);
                $stock = IngredientStock::query()
                    ->where('outlet_id', $outlet->id)
                    ->where('ingredient_id', $ingredient->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $delta = round((float) $item->counted_qty - (float) $stock->current_stock, 4);

                if ($delta == 0.0) {
                    $item->update([
                        'applied_delta' => 0,
                        'stock_movement_id' => null,
                    ]);

                    continue;
                }

                $movement = $lots->adminUpdateStock(
                    $outlet,
                    $ingredient,
                    'set',
                    (float) $item->counted_qty,
                    $locked->reason,
                    $effectiveNote,
                    $requester,
                    $item->expiry_date ? Carbon::parse($item->expiry_date) : null,
                    $item->lot_no,
                    null,
                    "stock-correction:{$locked->id}:item:{$item->id}",
                    null,
                    $locked->invoice_code,
                );

                $item->update([
                    'applied_delta' => (float) $movement->qty,
                    'stock_movement_id' => $movement->id,
                ]);
            }

            $locked->update([
                'status' => 'disetujui',
                'reviewed_by' => $approver->id,
                'reviewed_at' => now(),
                'review_note' => $cleanReviewNote !== '' ? $cleanReviewNote : null,
            ]);

            return $locked->fresh(['outlet', 'requestedBy', 'reviewedBy', 'items.ingredient']);
        });

        ActivityLogger::log(
            'outlet.stock_correction_approved',
            "Menyetujui koreksi stok {$approved->request_no} di {$approved->outlet->name}",
            $approved,
            [
                'request_no' => $approved->request_no,
                'outlet' => $approved->outlet->name,
                'diajukan_oleh' => $approved->requestedBy?->name,
                'catatan' => $approved->review_note,
            ],
            $approver,
        );

        return $approved;
    }

    public function reject(StockCorrectionRequest $request, User $approver, string $reviewNote): StockCorrectionRequest
    {
        if (! CompanyRoleAccess::isHolding($approver)) {
            throw new RuntimeException('Hanya akun Holding yang dapat menolak koreksi stok.');
        }

        $cleanReviewNote = trim($reviewNote);
        if ($cleanReviewNote === '') {
            throw new RuntimeException('Alasan penolakan wajib diisi.');
        }

        $rejected = DB::transaction(function () use ($request, $approver, $cleanReviewNote): StockCorrectionRequest {
            /** @var StockCorrectionRequest $locked */
            $locked = StockCorrectionRequest::query()
                ->with(['outlet', 'requestedBy', 'items.ingredient'])
                ->whereKey($request->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== 'menunggu') {
                throw new RuntimeException('Pengajuan koreksi stok ini sudah diproses sebelumnya.');
            }

            $locked->update([
                'status' => 'ditolak',
                'reviewed_by' => $approver->id,
                'reviewed_at' => now(),
                'review_note' => $cleanReviewNote,
            ]);

            return $locked->fresh(['outlet', 'requestedBy', 'reviewedBy', 'items.ingredient']);
        });

        ActivityLogger::log(
            'outlet.stock_correction_rejected',
            "Menolak koreksi stok {$rejected->request_no} di {$rejected->outlet->name}: {$rejected->review_note}",
            $rejected,
            [
                'request_no' => $rejected->request_no,
                'outlet' => $rejected->outlet->name,
                'diajukan_oleh' => $rejected->requestedBy?->name,
                'alasan_penolakan' => $rejected->review_note,
            ],
            $approver,
        );

        return $rejected;
    }

    private function generateRequestNo(): string
    {
        $prefix = 'KOR-'.now()->format('Ymd').'-';

        do {
            $candidate = $prefix.strtoupper(Str::random(4));
        } while (StockCorrectionRequest::query()->where('request_no', $candidate)->exists());

        return $candidate;
    }
}
