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
 * Kupon pembayaran (aturan sementara, 2026-10-04): kode sekali pakai, berlaku untuk SEMUA produk dan menggantikan penuh
 * total satu transaksi. Siapa yang berhak diinformasikan lewat WhatsApp (di luar sistem); Admin Pusat membuat kodenya.
 * Kupon tidak masuk kas fisik maupun pendapatan (promosi); HPP tetap dihitung.
 */
class CouponService
{
    public const DEFAULT_VALID_DAYS = 30;

    /** Tanpa karakter yang mudah tertukar (0/O, 1/I). */
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    /** @return list<Coupon> */
    public function generate(int $count, User $admin, int $validDays = self::DEFAULT_VALID_DAYS, ?int $outletId = null, ?string $note = null, int|float|null $nominal = null): array
    {
        if ($count < 1 || $count > 100) {
            throw new RuntimeException('Jumlah kupon harus antara 1 dan 100.');
        }

        if ($validDays < 1 || $validDays > 365) {
            throw new RuntimeException('Masa berlaku harus antara 1 dan 365 hari.');
        }

        if ($nominal !== null && $nominal < 0) {
            throw new RuntimeException('Nominal kupon tidak boleh negatif.');
        }

        if ($outletId !== null && ! Outlet::whereKey($outletId)->exists()) {
            throw new RuntimeException('Outlet tidak ditemukan.');
        }

        $coupons = DB::transaction(function () use ($count, $admin, $validDays, $outletId, $note, $nominal) {
            $made = [];
            for ($i = 0; $i < $count; $i++) {
                $made[] = Coupon::create([
                    'code' => $this->uniqueCode(),
                    'status' => 'aktif',
                    'nominal' => $nominal,
                    'expires_on' => now()->addDays($validDays)->toDateString(),
                    'outlet_id' => $outletId,
                    'note' => filled($note) ? mb_substr(trim($note), 0, 200) : null,
                    'created_by' => $admin->id,
                ]);
            }

            return $made;
        });

        ActivityLogger::log('coupon.generated', "Membuat {$count} kupon (berlaku {$validDays} hari)", null, ['jumlah' => $count, 'nominal' => $nominal, 'catatan' => $note], $admin);

        return $coupons;
    }

    /** Kode yang diketik kasir (huruf besar/kecil, dengan/tanpa strip, dengan/tanpa awalan KPN) -> bentuk simpan 8 karakter. */
    public function normalize(string $code): string
    {
        $clean = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code));

        return str_starts_with($clean, 'KPN') && strlen($clean) === 11 ? substr($clean, 3) : $clean;
    }

    /** Periksa kupon untuk outlet tertentu TANPA memakainya. */
    public function check(string $code, int $outletId): Coupon
    {
        $coupon = Coupon::where('code', $this->normalize($code))->first();

        if (! $coupon) {
            throw new RuntimeException('Kode kupon tidak ditemukan.');
        }

        if ($coupon->status === 'terpakai') {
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

        return $coupon;
    }

    /** Pakai kupon untuk sebuah order (dipanggil di dalam transaksi pembuatan order; kunci baris anti dobel pakai). */
    public function redeem(string $code, Order $order): Coupon
    {
        Coupon::where('code', $this->normalize($code))->lockForUpdate()->first();

        $coupon = $this->check($code, $order->outlet_id);
        $coupon->update(['status' => 'terpakai', 'order_id' => $order->id, 'used_outlet_id' => $order->outlet_id, 'used_at' => now()]);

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
