<?php

namespace App\Services\Pos;

use App\Models\Coupon;
use App\Models\Employee;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\User;
use App\Services\ActivityLogger;
use Carbon\CarbonInterface;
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

    /** Tanpa karakter yang mudah tertukar (legacy). */
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public function nextAvailableCode(): string
    {
        return $this->uniqueCode();
    }

    /** @return list<Coupon> */
    public function generate(
        int $count,
        User $admin,
        ?int $validDays = self::DEFAULT_VALID_DAYS,
        ?int $outletId = null,
        ?string $note = null,
        ?int $usageLimit = 1,
        ?int $maxItems = null,
        bool $isDaily = false,
        ?int $employeeId = null,
        ?string $customCode = null,
        bool $isActive = true,
    ): array {
        if ($count < 1 || $count > 100) {
            throw new RuntimeException('Jumlah kupon harus antara 1 dan 100.');
        }

        $cleanCustomCode = $customCode !== null ? trim($customCode) : null;
        if ($cleanCustomCode === '') {
            $cleanCustomCode = null;
        }

        if ($cleanCustomCode !== null) {
            if (preg_match('/^\d{4}$/', $cleanCustomCode) !== 1) {
                throw new RuntimeException('Kode kupon harus terdiri dari tepat 4 angka (0000-9999).');
            }

            if ($count > 1) {
                throw new RuntimeException('Kode kupon kustom hanya dapat dipakai untuk membuat 1 kupon.');
            }

            if (Coupon::where('code', $cleanCustomCode)->exists()) {
                throw new RuntimeException("Kode kupon {$cleanCustomCode} sudah digunakan.");
            }
        }

        if (! $isDaily) {
            $validDays ??= self::DEFAULT_VALID_DAYS;
            if ($validDays < 1 || $validDays > 365) {
                throw new RuntimeException('Masa berlaku harus antara 1 dan 365 hari.');
            }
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

        $employee = null;
        if ($employeeId !== null) {
            $employee = Employee::query()
                ->whereIn('employee_type', ['office', 'outlet'])
                ->find($employeeId);
            if (! $employee) {
                throw new RuntimeException('Karyawan tidak ditemukan.');
            }
        }

        $expiresOn = $isDaily ? null : now()->addDays($validDays)->toDateString();

        $coupons = DB::transaction(function () use ($count, $admin, $expiresOn, $outletId, $employeeId, $note, $usageLimit, $maxItems, $isDaily, $cleanCustomCode, $isActive) {
            $made = [];
            for ($i = 0; $i < $count; $i++) {
                $made[] = Coupon::create([
                    'code' => $cleanCustomCode ?? $this->uniqueCode(),
                    'status' => 'aktif',
                    'is_daily' => $isDaily,
                    'is_active' => $isActive,
                    'usage_limit' => $usageLimit,
                    'used_count' => 0,
                    'max_items' => $maxItems,
                    'expires_on' => $expiresOn,
                    'outlet_id' => $outletId,
                    'employee_id' => $employeeId,
                    'note' => filled($note) ? mb_substr(trim($note), 0, 200) : null,
                    'created_by' => $admin->id,
                ]);
            }

            return $made;
        });

        $validityDescription = $isDaily ? 'berlaku tiap hari' : "berlaku {$validDays} hari";
        ActivityLogger::log('coupon.generated', "Membuat {$count} kupon ({$validityDescription})", null, [
            'jumlah' => $count,
            'tiap_hari' => $isDaily,
            'kuota' => $usageLimit,
            'maks_menu' => $maxItems,
            'karyawan' => $employee?->display_name,
            'catatan' => $note,
        ], $admin);

        return $coupons;
    }

    /** Kode yang diketik kasir -> bentuk simpan 4 angka (atau 8 karakter legacy). */
    public function normalize(string $code): string
    {
        $clean = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code));

        return str_starts_with($clean, 'KPN') && strlen($clean) === 11 ? substr($clean, 3) : $clean;
    }

    /**
     * Perbarui pengaturan kupon yang sudah dibuat oleh Admin Pusat.
     *
     * @param  array{code?:?string,usage_limit?:int|string|null,max_items?:int|string|null,is_daily?:bool,expires_on?:?CarbonInterface|string,outlet_id?:int|string|null,employee_id?:int|string|null,is_active?:bool,note?:?string}  $data
     */
    public function update(Coupon $coupon, array $data, User $admin): Coupon
    {
        return DB::transaction(function () use ($coupon, $data, $admin): Coupon {
            $locked = Coupon::whereKey($coupon->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === 'dibatalkan') {
                throw new RuntimeException('Kupon yang sudah dibatalkan tidak bisa diubah.');
            }

            $code = trim((string) ($data['code'] ?? $locked->code));
            if (preg_match('/^\d{4}$/', $code) !== 1) {
                throw new RuntimeException('Kode kupon harus terdiri dari tepat 4 angka (0000-9999).');
            }

            if ($code !== $locked->code && Coupon::where('code', $code)->whereKeyNot($locked->id)->exists()) {
                throw new RuntimeException("Kode kupon {$code} sudah digunakan.");
            }

            $isDaily = (bool) ($data['is_daily'] ?? $locked->is_daily);
            $usageLimit = array_key_exists('usage_limit', $data) && filled($data['usage_limit'])
                ? (int) $data['usage_limit']
                : (array_key_exists('usage_limit', $data) ? null : $locked->usage_limit);
            $maxItems = array_key_exists('max_items', $data) && filled($data['max_items'])
                ? (int) $data['max_items']
                : (array_key_exists('max_items', $data) ? null : $locked->max_items);

            if ($usageLimit !== null && $usageLimit < 1) {
                throw new RuntimeException('Kuota pakai kupon minimal 1 (atau kosongkan untuk tak terbatas).');
            }

            if ($maxItems !== null && $maxItems < 1) {
                throw new RuntimeException('Maksimal menu per transaksi minimal 1 (atau kosongkan untuk tanpa batas).');
            }

            $outletId = array_key_exists('outlet_id', $data)
                ? (filled($data['outlet_id']) ? (int) $data['outlet_id'] : null)
                : $locked->outlet_id;
            if ($outletId !== null && ! Outlet::whereKey($outletId)->exists()) {
                throw new RuntimeException('Outlet tidak ditemukan.');
            }

            $employeeId = array_key_exists('employee_id', $data)
                ? (filled($data['employee_id']) ? (int) $data['employee_id'] : null)
                : $locked->employee_id;
            $employee = null;
            if ($employeeId !== null) {
                $employee = Employee::query()
                    ->whereIn('employee_type', ['office', 'outlet'])
                    ->find($employeeId);
                if (! $employee) {
                    throw new RuntimeException('Karyawan tidak ditemukan.');
                }
            }

            $expiresOn = null;
            if (! $isDaily) {
                $rawExpiresOn = $data['expires_on'] ?? $locked->expires_on?->toDateString();
                if (! filled($rawExpiresOn)) {
                    throw new RuntimeException('Tanggal berlaku wajib diisi untuk kupon non-harian.');
                }

                $expiresOn = $rawExpiresOn instanceof CarbonInterface
                    ? $rawExpiresOn->toDateString()
                    : (string) $rawExpiresOn;
            }

            $isActive = array_key_exists('is_active', $data) ? (bool) $data['is_active'] : (bool) $locked->is_active;
            $note = array_key_exists('note', $data)
                ? (filled($data['note']) ? mb_substr(trim((string) $data['note']), 0, 200) : null)
                : $locked->note;

            $nextStatus = (! $isDaily && $usageLimit !== null && $locked->used_count >= $usageLimit)
                ? 'terpakai'
                : 'aktif';

            $locked->update([
                'code' => $code,
                'status' => $nextStatus,
                'is_daily' => $isDaily,
                'is_active' => $isActive,
                'usage_limit' => $usageLimit,
                'max_items' => $maxItems,
                'expires_on' => $expiresOn,
                'outlet_id' => $outletId,
                'employee_id' => $employeeId,
                'note' => $note,
            ]);

            ActivityLogger::log('coupon.updated', "Memperbarui kupon {$locked->displayCode()}", $locked, [
                'kode' => $code,
                'tiap_hari' => $isDaily,
                'aktif' => $isActive,
                'kuota' => $usageLimit,
                'maks_menu' => $maxItems,
                'karyawan' => $employee?->display_name,
                'catatan' => $note,
            ], $admin);

            return $locked->refresh();
        });
    }

    /** Periksa kupon untuk outlet dan jumlah item keranjang tertentu TANPA memakainya. */
    public function check(string $code, int $outletId, ?int $totalMenuQty = null, ?CarbonInterface $forDate = null): Coupon
    {
        $normalized = $this->normalize($code);
        $coupon = Coupon::where('code', $normalized)->first();

        if (! $coupon) {
            if (preg_match('/^\d{4}$/', $normalized) !== 1) {
                throw new RuntimeException('Kode kupon harus terdiri dari 4 angka (0000-9999).');
            }

            throw new RuntimeException('Kode kupon tidak ditemukan.');
        }

        if ($coupon->status === 'dibatalkan') {
            throw new RuntimeException('Kupon ini sudah dibatalkan.');
        }

        if (! $coupon->is_active) {
            throw new RuntimeException('Kupon ini sedang nonaktif.');
        }

        if ($coupon->is_daily) {
            if ($coupon->usage_limit !== null) {
                $dailyUsed = $coupon->dailyUsedCount($forDate);
                if ($dailyUsed >= $coupon->usage_limit) {
                    throw new RuntimeException("Kupon harian ini sudah dipakai maksimal hari ini ({$dailyUsed}/{$coupon->usage_limit} kali).");
                }
            }
        } else {
            if ($coupon->status === 'terpakai' || ! $coupon->hasRemainingUses()) {
                if ($coupon->usage_limit !== null && $coupon->usage_limit > 1) {
                    throw new RuntimeException("Kupon ini sudah dipakai maksimal ({$coupon->used_count}/{$coupon->usage_limit} kali).");
                }

                throw new RuntimeException('Kupon ini sudah dipakai.');
            }

            if ($coupon->isExpired()) {
                throw new RuntimeException('Kupon ini sudah kedaluwarsa ('.$coupon->expires_on->translatedFormat('d F Y').').');
            }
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

        $coupon = $this->check(
            $code,
            $order->outlet_id,
            $totalMenuQty > 0 ? $totalMenuQty : null,
            $order->created_at,
        );
        $nextUsedCount = $coupon->used_count + 1;
        $exhausted = ! $coupon->is_daily && $coupon->usage_limit !== null && $nextUsedCount >= $coupon->usage_limit;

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
            : (($coupon->is_daily || $coupon->usage_limit === null || $nextUsedCount < $coupon->usage_limit) ? 'aktif' : 'terpakai');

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

            $coupon->update([
                'status' => 'dibatalkan',
                'is_active' => false,
            ]);
            ActivityLogger::log('coupon.cancelled', "Membatalkan kupon {$coupon->displayCode()}", $coupon, [], $admin);

            return $coupon;
        });
    }

    private function uniqueCode(): string
    {
        $attempts = 0;

        do {
            if ($attempts++ >= 200) {
                $used = Coupon::query()
                    ->whereRaw("code REGEXP '^[0-9]{4}$'")
                    ->pluck('code')
                    ->flip();

                for ($candidate = 0; $candidate <= 9999; $candidate++) {
                    $padded = str_pad((string) $candidate, 4, '0', STR_PAD_LEFT);
                    if (! $used->has($padded)) {
                        return $padded;
                    }
                }

                throw new RuntimeException('Semua kombinasi kode kupon 4 angka (0000-9999) sudah terpakai.');
            }

            $code = str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);
        } while (Coupon::where('code', $code)->exists());

        return $code;
    }
}
