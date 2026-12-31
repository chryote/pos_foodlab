<?php

namespace App\Services\Pos;

use App\Models\MenuSchedule;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Outlet;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Shift;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\IdempotencyConflictException;
use App\Services\IdempotencyService;
use App\Services\Stk\InventoryLedgerService;
use Carbon\Carbon;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Menyelaraskan transaksi POS yang dibuat saat tablet kasir sedang offline.
 * Transaksi tunai/QRIS/kupon yang sudah dibayar pelanggan tetap dicatat agar kas
 * dan stok outlet tetap sinkron; kejanggalan (stok minus, kupon bermasalah, di luar
 * jam menu) dicatat sebagai peringatan di ActivityLogger.
 */
class OfflineOrderSyncService
{
    public function __construct(
        private readonly StockDeductionService $stockDeduction,
        private readonly CouponService $coupons,
        private readonly IdempotencyService $idempotency,
        private readonly ShiftService $shiftService,
    ) {}

    /**
     * @param  array<string, mixed>  $orderData
     * @return array{
     *     idempotency_key: string,
     *     status: 'synced'|'duplicate'|'failed',
     *     receipt: ?array<string, mixed>,
     *     warnings: list<string>,
     *     error: ?string
     * }
     */
    public function syncOne(Outlet $outlet, User $kasir, array $orderData): array
    {
        $idempotencyKey = trim((string) ($orderData['idempotency_key'] ?? ''));

        if ($idempotencyKey === '') {
            return [
                'idempotency_key' => '',
                'status' => 'failed',
                'receipt' => null,
                'warnings' => [],
                'error' => 'Kunci idempotensi transaksi offline tidak valid.',
            ];
        }

        $items = collect($orderData['items'] ?? [])
            ->map(fn (array $item): array => [
                'product_id' => (int) $item['product_id'],
                'qty' => (int) $item['qty'],
            ])
            ->values()
            ->all();

        $payload = [
            'kasir_id' => $kasir->id,
            'items' => $items,
            'payment_method' => $orderData['payment_method'],
            'payment_detail' => $orderData['payment_detail'] ?? null,
            'tunai_dibayar' => isset($orderData['tunai_dibayar']) ? (float) $orderData['tunai_dibayar'] : null,
            'coupon_code' => $orderData['coupon_code'] ?? null,
        ];

        $scope = "pos.orders.store:outlet:{$outlet->id}";

        try {
            if ($completed = $this->idempotency->findCompleted($scope, $idempotencyKey, $payload)) {
                return [
                    'idempotency_key' => $idempotencyKey,
                    'status' => 'duplicate',
                    'receipt' => $completed['response']['receipt'] ?? null,
                    'warnings' => [],
                    'error' => null,
                ];
            }
        } catch (IdempotencyConflictException $e) {
            return [
                'idempotency_key' => $idempotencyKey,
                'status' => 'failed',
                'receipt' => null,
                'warnings' => [],
                'error' => $e->getMessage(),
            ];
        }

        $orderCreatedAt = $this->parseCreatedAt($orderData['created_at'] ?? null);
        $rawClientInvoice = is_string($orderData['client_invoice_no'] ?? null)
            ? trim((string) $orderData['client_invoice_no'])
            : '';
        $clientInvoiceNo = ($rawClientInvoice !== '' && preg_match('/^[A-Za-z0-9_-]{1,60}$/', $rawClientInvoice) === 1)
            ? $rawClientInvoice
            : null;

        try {
            $outcome = $this->idempotency->run($scope, $idempotencyKey, $payload, function () use (
                $outlet,
                $kasir,
                $orderData,
                $items,
                $orderCreatedAt,
                $clientInvoiceNo,
                $idempotencyKey
            ) {
                $warnings = [];

                $lockedOutlet = Outlet::whereKey($outlet->id)->lockForUpdate()->firstOrFail();
                $shift = $this->resolveShift($lockedOutlet, $kasir, $orderCreatedAt, $warnings);

                $productIds = collect($items)->pluck('product_id')->unique();
                $products = Product::whereIn('id', $productIds)->get()->keyBy('id');

                if ($products->count() !== $productIds->count()) {
                    throw new RuntimeException('Ada menu pada transaksi offline yang tidak ditemukan di database.');
                }

                $inactiveNames = $products
                    ->filter(fn (Product $product): bool => ! $product->is_active)
                    ->pluck('name')
                    ->values()
                    ->all();

                if ($inactiveNames !== []) {
                    $warnings[] = 'Menu sudah nonaktif saat sinkronisasi (tetap dicatat): '.implode(', ', $inactiveNames).'.';
                }

                $brandMismatchNames = $products
                    ->filter(fn (Product $product): bool => $lockedOutlet->brand_id !== null
                        ? (int) $product->brand_id !== (int) $lockedOutlet->brand_id
                        : $product->brand_id !== null)
                    ->pluck('name')
                    ->values()
                    ->all();

                if ($brandMismatchNames !== []) {
                    $warnings[] = 'Menu tidak sesuai brand outlet saat sinkronisasi offline (tetap dicatat): '.implode(', ', $brandMismatchNames).'.';
                }

                $unavailableNames = MenuSchedule::unavailableProductNames($productIds->all(), $orderCreatedAt);

                if ($unavailableNames !== []) {
                    $warnings[] = 'Menu di luar Jam Tersedia saat transaksi offline (tetap dicatat): '.implode(', ', $unavailableNames).'.';
                }

                $total = (float) collect($items)->sum(
                    fn (array $item): float => (float) $products[$item['product_id']]->price * $item['qty']
                );
                $totalItemQty = (int) collect($items)->sum('qty');

                $appTz = (string) config('app.timezone', 'Asia/Jakarta');
                $localOrderDate = $orderCreatedAt->copy()->timezone($appTz);
                $queueNo = ((int) Order::where('outlet_id', $lockedOutlet->id)
                    ->whereDate('created_at', $localOrderDate->toDateString())
                    ->max('queue_no')) + 1;

                $invoiceNo = $this->resolveUniqueInvoiceNo(
                    $lockedOutlet->id,
                    $localOrderDate,
                    $queueNo,
                    $clientInvoiceNo,
                    $idempotencyKey,
                );

                $method = (string) $orderData['payment_method'];
                $isTunai = $method === 'tunai';
                $isKupon = $method === 'kupon';
                $isQris = $method === 'qris';

                $tunaiDibayar = $isTunai ? (float) ($orderData['tunai_dibayar'] ?? 0) : null;

                if ($isTunai && $tunaiDibayar + 1e-6 < $total) {
                    $warnings[] = 'Nominal tunai transaksi offline lebih kecil dari total server (tetap dicatat).';
                }

                $order = Order::create([
                    'outlet_id' => $lockedOutlet->id,
                    'shift_id' => $shift->id,
                    'kasir_id' => $kasir->id,
                    'invoice_no' => $invoiceNo,
                    'queue_no' => $queueNo,
                    'total' => $total,
                    'payment_method' => $method,
                    'status' => 'diproses',
                    'created_at' => $orderCreatedAt,
                ]);

                foreach ($items as $item) {
                    $product = $products[$item['product_id']];
                    OrderItem::create([
                        'order_id' => $order->id,
                        'product_id' => $product->id,
                        'qty' => $item['qty'],
                        'price' => $product->price,
                    ]);
                }

                $detail = $isQris ? (trim((string) ($orderData['payment_detail'] ?? '')) ?: 'QRIS lain-lain') : null;

                $payment = Payment::create([
                    'order_id' => $order->id,
                    'method' => $method,
                    'detail' => $detail,
                    'amount' => $total,
                    'tunai_dibayar' => $tunaiDibayar,
                    'kembalian' => $isTunai ? round($tunaiDibayar - $total, 2) : null,
                    'status' => 'berhasil',
                    'paid_at' => $orderCreatedAt,
                ]);

                $couponDisplayCode = null;

                if ($isKupon) {
                    $rawCoupon = trim((string) ($orderData['coupon_code'] ?? ''));

                    try {
                        $redeemed = $this->coupons->redeem($rawCoupon, $order, $totalItemQty);
                        $couponDisplayCode = $redeemed->displayCode();
                    } catch (RuntimeException $e) {
                        $cleanCode = strtoupper($rawCoupon);
                        $warnings[] = "Kupon {$cleanCode} gagal divalidasi saat sinkronisasi ({$e->getMessage()}); pesanan tetap dicatat.";
                        $payment->update([
                            'detail' => mb_substr("Kupon offline bermasalah ({$cleanCode}): {$e->getMessage()}", 0, 100),
                        ]);
                        $couponDisplayCode = $cleanCode !== '' ? $cleanCode : null;
                    }
                }

                $shortages = $this->stockDeduction->shortagesFor($lockedOutlet->id, $items);

                if ($shortages !== []) {
                    $warnings[] = 'Stok bahan tidak cukup saat sinkronisasi (stok menjadi minus): '.implode('; ', $shortages).'.';
                }

                $this->stockDeduction->deductForOrder($order->load('items'), $orderCreatedAt);
                app(InventoryLedgerService::class)->reconcileOutOfOrderOrder($order, $orderCreatedAt);
                $order->load('items.product', 'coupon', 'payment');

                $receipt = [
                    'invoiceNo' => $order->invoice_no,
                    'queueNo' => $order->queue_no,
                    'kasir' => $kasir->name,
                    'createdAt' => $order->created_at->toIso8601String(),
                    'items' => $order->items->map(fn ($i): array => [
                        'name' => $i->product->name,
                        'qty' => $i->qty,
                        'price' => (float) $i->price,
                    ])->values()->all(),
                    'total' => (float) $order->total,
                    'paymentMethod' => $order->payment_method,
                    'paymentDetail' => $order->payment->detail,
                    'tunaiDibayar' => (float) $order->payment->tunai_dibayar,
                    'kembalian' => (float) $order->payment->kembalian,
                    'couponCode' => $order->coupon?->displayCode() ?? $couponDisplayCode,
                ];

                return [
                    'result' => [
                        'order_id' => $order->id,
                        'warnings' => $warnings,
                    ],
                    'resource_type' => Order::class,
                    'resource_id' => $order->id,
                    'response' => [
                        'receipt' => $receipt,
                        'warnings' => $warnings,
                    ],
                ];
            });
        } catch (IdempotencyConflictException|RuntimeException $e) {
            return [
                'idempotency_key' => $idempotencyKey,
                'status' => 'failed',
                'receipt' => null,
                'warnings' => [],
                'error' => $e->getMessage(),
            ];
        } catch (Throwable $e) {
            report($e);

            return [
                'idempotency_key' => $idempotencyKey,
                'status' => 'failed',
                'receipt' => null,
                'warnings' => [],
                'error' => 'Gagal menyinkronkan transaksi offline ke server.',
            ];
        }

        if ($outcome['replayed']) {
            return [
                'idempotency_key' => $idempotencyKey,
                'status' => 'duplicate',
                'receipt' => $outcome['response']['receipt'] ?? null,
                'warnings' => $outcome['response']['warnings'] ?? [],
                'error' => null,
            ];
        }

        $warnings = $outcome['response']['warnings'] ?? [];

        if ($warnings !== []) {
            $order = Order::find($outcome['result']['order_id'] ?? null);
            ActivityLogger::log(
                'pos.offline_sync_warning',
                "Sinkronisasi offline {$order?->invoice_no} di {$outlet->name} dengan peringatan: ".implode(' | ', $warnings),
                $order,
                [
                    'outlet_id' => $outlet->id,
                    'client_invoice_no' => $clientInvoiceNo,
                    'offline_created_at' => $orderCreatedAt->toIso8601String(),
                    'warnings' => $warnings,
                ],
                $kasir,
            );
        }

        return [
            'idempotency_key' => $idempotencyKey,
            'status' => 'synced',
            'receipt' => $outcome['response']['receipt'] ?? null,
            'warnings' => $warnings,
            'error' => null,
        ];
    }

    private function parseCreatedAt(mixed $raw): Carbon
    {
        if (! is_string($raw) || trim($raw) === '') {
            return now();
        }

        try {
            $parsed = Carbon::parse($raw);
            if ($parsed->greaterThan(now()->addMinutes(5)) || $parsed->lessThan(now()->subHours(72))) {
                return now();
            }

            return $parsed;
        } catch (Throwable) {
            return now();
        }
    }

    /**
     * @param  list<string>  $warnings
     */
    private function resolveShift(Outlet $outlet, User $kasir, Carbon $orderCreatedAt, array &$warnings): Shift
    {
        $ownOpen = Shift::where('outlet_id', $outlet->id)
            ->where('kasir_id', $kasir->id)
            ->where('status', 'berjalan')
            ->lockForUpdate()
            ->first();

        if ($ownOpen) {
            return $ownOpen;
        }

        $anyOpen = Shift::where('outlet_id', $outlet->id)
            ->where('status', 'berjalan')
            ->latest('id')
            ->lockForUpdate()
            ->first();

        if ($anyOpen) {
            $warnings[] = "Shift aktif saat sinkronisasi dipegang kasir lain (#{$anyOpen->id}); transaksi offline tetap dicatat ke shift berjalan.";

            return $anyOpen;
        }

        $recentClosed = Shift::where('outlet_id', $outlet->id)
            ->where('opened_at', '<=', $orderCreatedAt)
            ->latest('id')
            ->lockForUpdate()
            ->first();

        if ($recentClosed) {
            $warnings[] = "Shift #{$recentClosed->id} sudah ditutup sebelum sinkronisasi; transaksi offline tetap dicatat agar kas & stok tercatat.";

            return $recentClosed;
        }

        if ($outlet->modal_awal !== null) {
            return $this->shiftService->open($outlet, $kasir, null, []);
        }

        throw new RuntimeException('Shift belum dibuka untuk outlet ini.');
    }

    private function resolveUniqueInvoiceNo(
        int $outletId,
        Carbon $localOrderDate,
        int $queueNo,
        ?string $clientInvoiceNo,
        string $idempotencyKey,
    ): string {
        $base = $clientInvoiceNo !== null && $clientInvoiceNo !== ''
            ? $clientInvoiceNo
            : 'OFF-'.$localOrderDate->format('Ymd').'-'.str_pad((string) $outletId, 2, '0', STR_PAD_LEFT).'-'.str_pad((string) $queueNo, 4, '0', STR_PAD_LEFT);

        if (! Order::where('invoice_no', $base)->exists()) {
            return $base;
        }

        $suffix = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $idempotencyKey), 0, 4));
        $candidate = $suffix !== '' ? "{$base}-{$suffix}" : "{$base}-".strtoupper(Str::random(4));

        while (Order::where('invoice_no', $candidate)->exists()) {
            $candidate = "{$base}-".strtoupper(Str::random(4));
        }

        return $candidate;
    }
}
