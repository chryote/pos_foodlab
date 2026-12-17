<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Str;

/**
 * Bypass verifikasi wajah KHUSUS akun uji (config `review.face_bypass_usernames`) agar
 * alur kasir/SPV Regional bisa diuji otomatis tanpa kamera. Hanya aktif bila
 * `review.demo_face_bypass` menyala DAN lingkungan bukan production — mematikan
 * REVIEW_DEMO_FACE_BYPASS sebelum go-live otomatis mematikan bypass ini juga.
 */
class ReviewBypass
{
    /** Login terbuka masa review (tanpa token perangkat di URL) — lihat config/review.php `open_login`. */
    public static function openLogin(): bool
    {
        return (bool) config('review.open_login') && ! app()->isProduction();
    }

    public static function allows(?User $user): bool
    {
        return $user !== null
            && config('review.demo_face_bypass')
            && ! app()->isProduction()
            && (in_array($user->username, (array) config('review.face_bypass_usernames'), true)
                || Str::startsWith($user->username, (array) config('review.face_bypass_prefixes')));
    }
}
