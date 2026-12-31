<?php

namespace App\Http\Controllers\Pos;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Pos\Concerns\ResolvesCurrentOutlet;
use App\Models\CancellationRequest;
use App\Models\IngredientStock;
use App\Models\MenuSchedule;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Outlet;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductIngredient;
use App\Models\ReceiptFormat;
use App\Models\Shift;
use App\Models\UserOutletRole;
use App\Services\ActivityLogger;
use App\Services\IdempotencyConflictException;
use App\Services\IdempotencyService;
use App\Services\Pos\AttendanceService;
use App\Services\Pos\CouponService;
use App\Services\Pos\InsufficientStockException;
use App\Services\Pos\OfflineOrderSyncService;
use App\Services\Pos\OutletConnectivityService;
use App\Services\Pos\RainCounterService;
use App\Services\Pos\ShiftService;
use App\Services\Pos\StockDeductionService;
use App\Support\OutletInitials;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use RuntimeException;

class OrderController extends Controller
{
    use ResolvesCurrentOutlet;

    public function index(Request $request, ShiftService $shiftService)
    {
        $outlet = $this->currentOutlet();
        $outlet->loadMissing('brand');

        $shift = Shift::where('outlet_id', $outlet->id)
            ->where('kasir_id', Auth::id())
            ->where('status', 'berjalan')
            ->first();

        if (! $shift && $outlet->modal_awal !== null) {
            $crew = $request->session()->pull('pos_pending_shift_crew', []);
            $shift = $shiftService->open($outlet, Auth::id(), null, $crew);
        }

        // Porsi yang masih bisa dibuat per menu menurut stok bahan outlet ini (null = menu tanpa resep).
        $availability = app(StockDeductionService::class)->availability($outlet->id);
        $scheduleMap = MenuSchedule::activeMap(now());

        $categories = ProductCategory::with(['products' => fn ($q) => $q
            ->where('is_active', true)
            ->when(
                $outlet->brand_id !== null,
                fn ($query) => $query->where('brand_id', $outlet->brand_id),
                fn ($query) => $query->whereNull('brand_id')
            )
            ->with('documents')
            ->orderBy('name')])
            ->get()
            ->filter(fn ($c) => $c->products->isNotEmpty())
            ->map(fn ($c) => [
                'id' => $c->id,
                'name' => $c->name,
                'products' => $c->products->map(fn ($p) => [
                    'id' => $p->id,
                    'name' => $p->name,
                    'price' => (float) $p->price,
                    'imageUrl' => $p->photoUrl(60 * 24),
                    'portions' => $availability[$p->id]['portions'] ?? null,
                    'shortage' => $availability[$p->id]['shortage'] ?? null,
                    'scheduledUnavailable' => $scheduleMap[$p->id]['unavailable'] ?? false,
                    'availableSchedules' => $scheduleMap[$p->id]['schedules'] ?? [],
                ]),
            ])->values();

        $productIds = $categories->flatMap(fn (array $category) => collect($category['products'])->pluck('id'))->all();
        $recipes = ProductIngredient::whereIn('product_id', $productIds)
            ->get()
            ->groupBy('product_id')
            ->map(fn ($lines) => $lines->map(fn (ProductIngredient $line): array => [
                'ingredientId' => $line->ingredient_id,
                'qty' => (float) $line->qty_per_unit,
            ])->values()->all())
            ->all();
        $ingredientStocks = IngredientStock::where('outlet_id', $outlet->id)
            ->pluck('current_stock', 'ingredient_id')
            ->map(fn ($qty): float => (float) $qty)
            ->all();
        $maxQueueNoToday = (int) Order::where('outlet_id', $outlet->id)
            ->whereDate('created_at', today())
            ->max('queue_no');

        $latestWeather = app(RainCounterService::class)->currentStatus($outlet->id);
        $attendanceService = app(AttendanceService::class);
        $todayLogs = $attendanceService->todayLogsByUser($outlet);
        $pendingCrew = $request->session()->get('pos_pending_shift_crew', []);
        $shiftCrew = $attendanceService->formatShiftCrew($outlet, $shift, $pendingCrew);
        $onDutyIds = collect($shiftCrew)->pluck('id')->all();

        $availableStaff = UserOutletRole::query()
            ->with('user')
            ->where('outlet_id', $outlet->id)
            ->whereIn('role', ['kasir', 'barista'])
            ->where('is_active', true)
            ->whereHas('user', fn ($query) => $query->where('is_active', true))
            ->orderByRaw("case when role = 'kasir' then 0 else 1 end")
            ->orderBy('user_id')
            ->get()
            ->unique('user_id')
            ->filter(fn (UserOutletRole $role) => ! in_array($role->user->id, $onDutyIds, true))
            ->map(function (UserOutletRole $role) use ($attendanceService, $outlet, $shift) {
                $openLog = $attendanceService->openLog($role->user, $outlet, $shift);

                return [
                    'id' => $role->user->id,
                    'name' => $role->user->name,
                    'outletRole' => $role->role,
                    'shift' => $role->shift,
                    'shiftLabel' => $role->shift ? "Shift {$role->shift}" : null,
                    'checkedIn' => $openLog !== null,
                    'checkedOut' => false,
                    'checkedInAt' => $openLog?->verified_at?->toIso8601String(),
                    'checkedOutAt' => null,
                ];
            })
            ->values();

        $attendanceKasirs = UserOutletRole::query()
            ->with('user')
            ->where('outlet_id', $outlet->id)
            ->whereIn('role', ['kasir', 'barista'])
            ->where('is_active', true)
            ->where('user_id', '!=', Auth::id())
            ->whereHas('user', fn ($query) => $query->where('is_active', true))
            ->orderBy('user_id')
            ->get()
            ->unique('user_id')
            ->map(fn (UserOutletRole $role) => $attendanceService->formatAttendanceStatus(
                $role->user,
                $todayLogs->get($role->user->id),
            ))
            ->values();

        $kasirShift = UserOutletRole::shiftForOutletUser((int) Auth::id(), $outlet->id);

        return Inertia::render('Pos/Transaksi', [
            'outlet' => [
                'id' => $outlet->id,
                'name' => $outlet->name,
                'brandName' => $outlet->brand?->name,
                'address' => $outlet->address,
                'initials' => OutletInitials::for($outlet->name),
            ],
            'kasir' => Auth::user()->only(['id', 'name']),
            'kasirShift' => $kasirShift,
            'requiresClosingStock' => $kasirShift !== 1,
            'shiftCrew' => $shiftCrew,
            'availableStaff' => $availableStaff,
            'attendanceKasirs' => $attendanceKasirs,
            'selfAttendance' => $attendanceService->formatAttendanceStatus(
                Auth::user(),
                $todayLogs->get(Auth::id()),
                'kasir',
                $kasirShift,
            ),
            'shift' => $shift ? [
                'id' => $shift->id,
                'modal_awal' => (float) $shift->modal_awal,
                'opened_at' => $shift->opened_at->toIso8601String(),
            ] : null,
            'categories' => $categories,
            'recipes' => $recipes,
            'ingredientStocks' => $ingredientStocks,
            'maxQueueNoToday' => $maxQueueNoToday,
            'weather' => $latestWeather['status'],
            'stockMode' => config('pos.out_of_stock_mode'),
            // Nilai tak dikenal jatuh ke 'preview' (aman: tanpa printer, tidak mengunci alur).
            'printerDefault' => in_array(config('pos.printer_default'), ['preview', 'bluetooth', 'usb', 'browser'], true) ? config('pos.printer_default') : 'preview',
            'receiptFormat' => fn () => ReceiptFormat::forOutlet($outlet->id),
            'serverNow' => now()->getTimestampMs(),
            'cancelBadge' => fn () => CancellationRequest::badgeFor($outlet->id),
            'queueCount' => fn () => Order::activeQueueCount($outlet->id),
        ]);
    }

    public function store(Request $request, StockDeductionService $stockDeduction, CouponService $coupons, IdempotencyService $idempotency)
    {
        $data = $request->validate([
            'idempotency_key' => ['nullable', 'string', 'max:100'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'exists:products,id'],
            'items.*.qty' => ['required', 'integer', 'min:1'],
            'payment_method' => ['required', 'in:tunai,qris,kupon'],
            'payment_detail' => ['nullable', 'string', 'max:100'],
            'tunai_dibayar' => ['required_if:payment_method,tunai', 'nullable', 'numeric', 'min:0'],
            'coupon_code' => ['required_if:payment_method,kupon', 'nullable', 'string', 'max:30'],
        ]);

        $outlet = $this->currentOutlet();
        $idempotencyKey = $idempotency->extractKey($request);
        $scope = "pos.orders.store:outlet:{$outlet->id}";
        $payload = [
            'kasir_id' => Auth::id(),
            'items' => collect($data['items'])->map(fn (array $item): array => [
                'product_id' => (int) $item['product_id'],
                'qty' => (int) $item['qty'],
            ])->values()->all(),
            'payment_method' => $data['payment_method'],
            'payment_detail' => $data['payment_detail'] ?? null,
            'tunai_dibayar' => isset($data['tunai_dibayar']) ? (float) $data['tunai_dibayar'] : null,
            'coupon_code' => $data['coupon_code'] ?? null,
        ];

        try {
            if ($completed = $idempotency->findCompleted($scope, $idempotencyKey, $payload)) {
                return redirect()->route('pos.home')->with('receipt', $completed['response']['receipt']);
            }
        } catch (IdempotencyConflictException $e) {
            return back()->withErrors(['items' => $e->getMessage()]);
        }

        $shift = Shift::where('outlet_id', $outlet->id)
            ->where('kasir_id', Auth::id())
            ->where('status', 'berjalan')
            ->first();

        if (! $shift) {
            return redirect()->route('pos.home')->withErrors([
                'items' => 'Shift belum dibuka.',
            ]);
        }

        $productIds = collect($data['items'])->pluck('product_id')->unique();
        $products = Product::whereIn('id', $productIds)->where('is_active', true)->get()->keyBy('id');

        if ($products->count() !== $productIds->count()) {
            return back()->withErrors(['items' => 'Ada menu yang sudah tidak aktif. Muat ulang halaman kasir.']);
        }

        $brandMismatch = $products->contains(fn (Product $product): bool => $outlet->brand_id !== null
            ? (int) $product->brand_id !== (int) $outlet->brand_id
            : $product->brand_id !== null);

        if ($brandMismatch) {
            return back()->withErrors(['items' => 'Ada menu yang tidak sesuai dengan brand outlet.']);
        }

        $unavailableNames = MenuSchedule::unavailableProductNames($productIds->all(), now());

        if ($unavailableNames !== []) {
            return back()->withErrors([
                'items' => 'Menu tidak dapat dijual (di luar Jam Tersedia): '.implode(', ', $unavailableNames).'.',
            ]);
        }

        $total = collect($data['items'])->sum(
            fn ($item) => $products[$item['product_id']]->price * $item['qty']
        );
        $totalItemQty = (int) collect($data['items'])->sum('qty');

        $isTunai = $data['payment_method'] === 'tunai';
        $isKupon = $data['payment_method'] === 'kupon';
        $isQris = $data['payment_method'] === 'qris';

        if ($isTunai && $data['tunai_dibayar'] < $total) {
            return back()->withErrors(['tunai_dibayar' => 'Tunai dibayar kurang dari total belanja.']);
        }

        if ($isKupon) {
            try {
                $coupons->check($data['coupon_code'], $outlet->id, $totalItemQty);
            } catch (RuntimeException $e) {
                return back()->withErrors(['coupon_code' => $e->getMessage()]);
            }
        }

        $kasirName = Auth::user()->name;

        try {
            $outcome = $idempotency->run($scope, $idempotencyKey, $payload, function () use ($data, $products, $total, $totalItemQty, $outlet, $shift, $isTunai, $isKupon, $isQris, $coupons, $stockDeduction, $kasirName) {
                // Kunci outlet agar queue_no & invoice_no berurutan tanpa tabrakan antar-checkout bersamaan.
                Outlet::whereKey($outlet->id)->lockForUpdate()->firstOrFail();

                $lockedShift = Shift::whereKey($shift->id)
                    ->where('status', 'berjalan')
                    ->lockForUpdate()
                    ->first();

                if (! $lockedShift) {
                    throw new InsufficientStockException('Shift belum dibuka atau sudah ditutup.');
                }

                $queueNo = ((int) Order::where('outlet_id', $outlet->id)->whereDate('created_at', today())->max('queue_no')) + 1;
                // invoice_no unik GLOBAL sedangkan queue_no dihitung per outlet —
                // tanpa kode outlet, order pertama outlet ke-2 di hari yang sama
                // bentrok dengan outlet ke-1 (unique violation).
                $invoiceNo = 'INV-'.now()->format('Ymd').'-'.str_pad($outlet->id, 2, '0', STR_PAD_LEFT).'-'.str_pad($queueNo, 4, '0', STR_PAD_LEFT);

                $order = Order::create([
                    'outlet_id' => $outlet->id,
                    'shift_id' => $lockedShift->id,
                    'kasir_id' => Auth::id(),
                    'invoice_no' => $invoiceNo,
                    'queue_no' => $queueNo,
                    'total' => $total,
                    'payment_method' => $data['payment_method'],
                    'status' => 'diproses',
                    'created_at' => now(),
                ]);

                foreach ($data['items'] as $item) {
                    $product = $products[$item['product_id']];
                    OrderItem::create([
                        'order_id' => $order->id,
                        'product_id' => $product->id,
                        'qty' => $item['qty'],
                        'price' => $product->price,
                    ]);
                }

                $detail = $isQris ? (trim((string) ($data['payment_detail'] ?? '')) ?: 'QRIS lain-lain') : null;

                Payment::create([
                    'order_id' => $order->id,
                    'method' => $data['payment_method'],
                    'detail' => $detail,
                    'amount' => $total,
                    'tunai_dibayar' => $isTunai ? $data['tunai_dibayar'] : null,
                    'kembalian' => $isTunai ? $data['tunai_dibayar'] - $total : null,
                    'status' => 'berhasil',
                    'paid_at' => now(),
                ]);

                if ($isKupon) {
                    $coupons->redeem($data['coupon_code'], $order, $totalItemQty);
                }

                // Cek stok + kurangi stok dalam transaksi yang sama (baris stok dikunci): pesanan yang kekurangan bahan batal seluruhnya.
                $stockDeduction->assertAvailable($outlet->id, $data['items']);
                $stockDeduction->deductForOrder($order->load('items'));

                $order->load('items.product', 'coupon', 'payment');

                $receipt = [
                    'invoiceNo' => $order->invoice_no,
                    'queueNo' => $order->queue_no,
                    'kasir' => $kasirName,
                    'createdAt' => $order->created_at->toIso8601String(),
                    'items' => $order->items->map(fn ($i) => [
                        'name' => $i->product->name,
                        'qty' => $i->qty,
                        'price' => (float) $i->price,
                    ])->values()->all(),
                    'total' => (float) $order->total,
                    'paymentMethod' => $order->payment_method,
                    'paymentDetail' => $order->payment->detail,
                    'tunaiDibayar' => (float) $order->payment->tunai_dibayar,
                    'kembalian' => (float) $order->payment->kembalian,
                    'couponCode' => $order->coupon?->displayCode(),
                ];

                return [
                    'result' => $order,
                    'resource_type' => Order::class,
                    'resource_id' => $order->id,
                    'response' => ['receipt' => $receipt],
                ];
            });
        } catch (IdempotencyConflictException $e) {
            return back()->withErrors(['items' => $e->getMessage()]);
        } catch (InsufficientStockException $e) {
            return back()->withErrors(['items' => $e->getMessage()]);
        } catch (RuntimeException $e) {
            // Kupon dipakai kasir lain / dibatalkan Pusat di antara pengecekan dan pembayaran: order dibatalkan otomatis (rollback).
            return back()->withErrors(['coupon_code' => $e->getMessage()]);
        }

        return redirect()->route('pos.home')->with('receipt', $outcome['response']['receipt']);
    }

    /**
     * Sinkronisasi transaksi POS yang dibuat saat perangkat kasir offline.
     */
    public function sync(Request $request, OfflineOrderSyncService $syncService, OutletConnectivityService $connectivity): JsonResponse
    {
        $data = $request->validate([
            'offline_started_at' => ['nullable', 'string', 'max:50'],
            'remaining_pending_count' => ['nullable', 'integer', 'min:0'],
            'client_info' => ['nullable', 'array'],
            'orders' => ['required', 'array', 'min:1', 'max:50'],
            'orders.*.idempotency_key' => ['required', 'string', 'max:100'],
            'orders.*.client_invoice_no' => ['nullable', 'string', 'max:60'],
            'orders.*.local_queue_no' => ['nullable', 'integer', 'min:1'],
            'orders.*.created_at' => ['nullable', 'string', 'max:50'],
            'orders.*.items' => ['required', 'array', 'min:1'],
            'orders.*.items.*.product_id' => ['required', 'integer', 'min:1'],
            'orders.*.items.*.qty' => ['required', 'integer', 'min:1'],
            'orders.*.payment_method' => ['required', 'in:tunai,qris,kupon'],
            'orders.*.payment_detail' => ['nullable', 'string', 'max:100'],
            'orders.*.tunai_dibayar' => ['required_if:orders.*.payment_method,tunai', 'nullable', 'numeric', 'min:0'],
            'orders.*.coupon_code' => ['required_if:orders.*.payment_method,kupon', 'nullable', 'string', 'max:30'],
        ]);

        $outlet = $this->currentOutlet();
        $kasir = Auth::user();
        $results = [];

        foreach ($data['orders'] as $orderData) {
            $results[] = $syncService->syncOne($outlet, $kasir, $orderData);
        }

        $connectivity->recordSyncOutcome(
            $outlet,
            $kasir,
            $results,
            $data['offline_started_at'] ?? null,
            $data['remaining_pending_count'] ?? null,
            $data['client_info'] ?? null,
            $request->ip(),
        );

        return response()->json([
            'results' => $results,
            'maxQueueNoToday' => (int) Order::where('outlet_id', $outlet->id)
                ->whereDate('created_at', today())
                ->max('queue_no'),
            'queueCount' => Order::activeQueueCount($outlet->id),
        ]);
    }

    /**
     * Laporkan status konektivitas / pemulihan koneksi POS untuk detektor offline di /admin.
     */
    public function connectivity(Request $request, OutletConnectivityService $connectivity): JsonResponse
    {
        $data = $request->validate([
            'event' => ['required', 'in:heartbeat,back_online'],
            'started_at' => ['nullable', 'string', 'max:50'],
            'pending_count' => ['nullable', 'integer', 'min:0'],
            'client_info' => ['nullable', 'array'],
        ]);

        $outlet = $this->currentOutlet();
        $kasir = Auth::user();
        $pendingCount = (int) ($data['pending_count'] ?? 0);
        $clientInfo = $data['client_info'] ?? null;

        if ($data['event'] === 'back_online') {
            $connectivity->recordBackOnline(
                $outlet,
                $kasir,
                $data['started_at'] ?? null,
                $pendingCount,
                $clientInfo,
                $request->ip(),
            );
        } else {
            $connectivity->recordHeartbeat(
                $outlet,
                $kasir,
                $pendingCount,
                $request->ip(),
                $clientInfo,
            );
        }

        return response()->json(['ok' => true]);
    }

    /** Kasir melanjutkan tanpa struk karena printer bermasalah: dicatat di log aktivitas agar Pusat bisa meninjau. */
    public function printSkipped(Request $request)
    {
        $data = $request->validate([
            'invoice_no' => ['required', 'string', 'max:40'],
            'reason' => ['nullable', 'string', 'max:300'],
        ]);

        $order = Order::where('invoice_no', $data['invoice_no'])->where('outlet_id', $this->currentOutlet()->id)->first();

        ActivityLogger::log('pos.print_skipped', "Struk {$data['invoice_no']} tidak tercetak (printer bermasalah), kasir lanjut tanpa struk", $order, ['alasan' => $data['reason'] ?? null]);

        return back();
    }
}
