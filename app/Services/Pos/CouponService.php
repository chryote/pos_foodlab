<?php

namespace App\Services\Pos;

use App\Models\Coupon;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\User;
use App\Services\ActivityLogger;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Kupon pembayaran (WhatsApp gateway): kode dengan kuota pakai (terbatas atau tak terbatas) dan batas jumlah menu
 * per transaksi, menggantikan penuh total transaksi yang memenuhi syarat. Kupon tidak masuk kas fisik maupun
 * pendapatan (promosi); HPP tetap dihitung.
 */
class CouponService
{
    public const DEFAULT_VALID_DAYS = 30;

    /** Tanpa karakter yang mudah tertukar (0/O, 1/I). */
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    /** @return list<Coupon> */
    public function generate(
        int $count,
        User $admin,
        int $validDays = self::DEFAULT_VALID_DAYS,
        ?int $outletId = null,
        ?string $note = null,
        ?int $usageLimit = 1,
        ?int $maxItems = null,
    ): array {
        if ($count < 1 || $count > 100) {
            throw new RuntimeException('Jumlah kupon harus antara 1 dan 100.');
        }

        if ($validDays < 1 || $validDays > 365) {
            throw new RuntimeException('Masa berlaku harus antara 1 dan 365 hari.');
        }

        if ($usageLimit !== null && $usageLimit < 1) {
            throw new RuntimeException('Kuota pakai kupon minimal 1 (atau kosongkan untuk tak terbatas).');
        }

        if ($maxItems !== null && $maxItems < 1) {
            throw new RuntimeException('Maksimal menu per transaksi minimal 1 (atau kosongkan untuk tanpa batas).');
        }

        if ($outletId !== null && ! Outlet::whereKey($outletId)->exists()) {
            throw new RuntimeException('Outlet tidak ditemukan.');
        }

        $coupons = DB::transaction(function () use ($count, $admin, $validDays, $outletId, $note, $usageLimit, $maxItems) {
            $made = [];
            for ($i = 0; $i < $count; $i++) {
                $made[] = Coupon::create([
                    'code' => $this->uniqueCode(),
                    'status' => 'aktif',
                    'usage_limit' => $usageLimit,
                    'used_count' => 0,
                    'max_items' => $maxItems,
                    'expires_on' => now()->addDays($validDays)->toDateString(),
                    'outlet_id' => $outletId,
                    'note' => filled($note) ? mb_substr(trim($note), 0, 200) : null,
                    'created_by' => $admin->id,
                ]);
            }

            return $made;
        });

        ActivityLogger::log('coupon.generated', "Membuat {$count} kupon (berlaku {$validDays} hari)", null, [
            'jumlah' => $count,
            'kuota' => $usageLimit,
            'maks_menu' => $maxItems,
            'catatan' => $note,
        ], $admin);

        return $coupons;
    }

    /** Kode yang diketik kasir (huruf besar/kecil, dengan/tanpa strip, dengan/tanpa awalan KPN) -> bentuk simpan 8 karakter. */
    public function normalize(string $code): string
    {
        $clean = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code));

        return str_starts_with($clean, 'KPN') && strlen($clean) === 11 ? substr($clean, 3) : $clean;
    }

    /** Periksa kupon untuk outlet dan jumlah item keranjang tertentu TANPA memakainya. */
    public function check(string $code, int $outletId, ?int $totalMenuQty = null): Coupon
    {
        $coupon = Coupon::where('code', $this->normalize($code))->first();

        if (! $coupon) {
            throw new RuntimeException('Kode kupon tidak ditemukan.');
        }

        if ($coupon->status === 'terpakai' || ! $coupon->hasRemainingUses()) {
            if ($coupon->usage_limit !== null && $coupon->usage_limit > 1) {
                throw new RuntimeException("Kupon ini sudah dipakai maksimal ({$coupon->used_count}/{$coupon->usage_limit} kali).");
            }

            throw new RuntimeException('Kupon ini sudah dipakai.');
        }

        if ($coupon->status === 'dibatalkan') {
            throw new RuntimeException('Kupon ini sudah dibatalkan.');
        }

        if ($coupon->isExpired()) {
            throw new RuntimeException('Kupon ini sudah kedaluwarsa ('.$coupon->expires_on->translatedFormat('d F Y').').');
        }

        if ($coupon->outlet_id !== null && $coupon->outlet_id !== $outletId) {
            throw new RuntimeException('Kupon ini hanya berlaku di outlet lain.');
        }

        if ($totalMenuQty !== null && $coupon->max_items !== null && $totalMenuQty > $coupon->max_items) {
            throw new RuntimeException("Kupon ini maksimal berlaku untuk {$coupon->max_items} menu per transaksi (keranjang berisi {$totalMenuQty} menu).");
        }

        return $coupon;
    }

    /** Pakai kupon untuk sebuah order (dipanggil di dalam transaksi pembuatan order; kunci baris anti balap kuota). */
    public function redeem(string $code, Order $order, ?int $totalMenuQty = null): Coupon
    {
        Coupon::where('code', $this->normalize($code))->lockForUpdate()->first();

        $totalMenuQty ??= (int) ($order->relationLoaded('items')
            ? $order->items->sum('qty')
            : $order->items()->sum('qty'));

        $coupon = $this->check($code, $order->outlet_id, $totalMenuQty > 0 ? $totalMenuQty : null);
        $nextUsedCount = $coupon->used_count + 1;
        $exhausted = $coupon->usage_limit !== null && $nextUsedCount >= $coupon->usage_limit;

        $coupon->update([
            'status' => $exhausted ? 'terpakai' : 'aktif',
            'used_count' => $nextUsedCount,
            'order_id' => $order->id,
            'used_outlet_id' => $order->outlet_id,
            'used_at' => now(),
        ]);

        $order->update(['coupon_id' => $coupon->id]);

        return $coupon;
    }

    /** Kembalikan 1 kuota pakai kupon saat pesanan berbayar kupon resmi dibatalkan oleh Admin Pusat. */
    public function restoreForCancelledOrder(Order $order): ?Coupon
    {
        if ($order->payment_method !== 'kupon') {
            return null;
        }

        $coupon = $order->coupon_id
            ? Coupon::whereKey($order->coupon_id)->lockForUpdate()->first()
            : Coupon::where('order_id', $order->id)->lockForUpdate()->first();

        if (! $coupon) {
            return null;
        }

        $nextUsedCount = max(0, $coupon->used_count - 1);
        $nextStatus = $coupon->status === 'dibatalkan'
            ? 'dibatalkan'
            : (($coupon->usage_limit === null || $nextUsedCount < $coupon->usage_limit) ? 'aktif' : 'terpakai');

        $latestActiveOrder = Order::where('coupon_id', $coupon->id)
            ->where('id', '!=', $order->id)
            ->where('status', '!=', 'dibatalkan')
            ->latest('id')
            ->first();

        $coupon->update([
            'status' => $nextStatus,
            'used_count' => $nextUsedCount,
            'order_id' => $latestActiveOrder?->id,
            'used_outlet_id' => $latestActiveOrder?->outlet_id,
            'used_at' => $latestActiveOrder?->created_at,
        ]);

        return $coupon;
    }

    public function cancel(Coupon $coupon, User $admin): Coupon
    {
        return DB::transaction(function () use ($coupon, $admin) {
            $coupon = Coupon::whereKey($coupon->id)->lockForUpdate()->firstOrFail();

            if ($coupon->status !== 'aktif') {
                throw new RuntimeException('Hanya kupon aktif yang bisa dibatalkan.');
            }

            $coupon->update(['status' => 'dibatalkan']);
            ActivityLogger::log('coupon.cancelled', "Membatalkan kupon {$coupon->displayCode()}", $coupon, [], $admin);

            return $coupon;
        });
    }

    private function uniqueCode(): string
    {
        do {
            $code = '';
            for ($i = 0; $i < 8; $i++) {
                $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
            }
        } while (Coupon::where('code', $code)->exists());

        return $code;
    }
}
