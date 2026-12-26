<?php

namespace App\Http\Controllers\Concerns;

use App\Services\ActivityLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Pembatas percobaan login (anti tebak password): {MAX_ATTEMPTS} percobaan GAGAL
 * per username+IP, lalu terkunci {DECAY_SECONDS} detik. Percobaan berhasil
 * menghapus hitungan. Dipakai login staf, kasir (kredensial harian — 6 digit,
 * paling rentan ditebak), dan overlay SPV.
 */
trait ThrottlesLogins
{
    private const LOGIN_MAX_ATTEMPTS = 5;

    private const LOGIN_GLOBAL_MAX_ATTEMPTS = 15;

    private const LOGIN_DECAY_SECONDS = 300;

    private function loginKey(Request $request, string $scope, ?string $identifier = null): string
    {
        $id = $identifier ?? (string) $request->input('username');

        return $scope.'|'.mb_strtolower($id).'|'.$request->ip();
    }

    private function globalLoginKey(Request $request, string $scope, ?string $identifier = null): string
    {
        $id = $identifier ?? (string) $request->input('username');

        return $scope.'|global|'.mb_strtolower($id);
    }

    /** Kembalikan redirect berisi pesan terkunci bila sudah terlalu banyak gagal; null bila boleh lanjut. */
    protected function lockedOut(Request $request, string $scope, string $field = 'password', ?string $identifier = null): ?RedirectResponse
    {
        $key = $this->loginKey($request, $scope, $identifier);
        $globalKey = $this->globalLoginKey($request, $scope, $identifier);

        if (RateLimiter::tooManyAttempts($key, self::LOGIN_MAX_ATTEMPTS)) {
            $seconds = RateLimiter::availableIn($key);

            return back()->withErrors([
                $field => 'Terlalu banyak percobaan gagal. Coba lagi dalam '.ceil($seconds / 60).' menit.',
            ]);
        }

        if (RateLimiter::tooManyAttempts($globalKey, self::LOGIN_GLOBAL_MAX_ATTEMPTS)) {
            $seconds = RateLimiter::availableIn($globalKey);

            return back()->withErrors([
                $field => 'Terlalu banyak percobaan gagal. Coba lagi dalam '.ceil($seconds / 60).' menit.',
            ]);
        }

        return null;
    }

    protected function loginFailed(Request $request, string $scope, ?string $identifier = null, ?string $displayUsername = null): void
    {
        $key = $this->loginKey($request, $scope, $identifier);
        $globalKey = $this->globalLoginKey($request, $scope, $identifier);

        RateLimiter::hit($key, self::LOGIN_DECAY_SECONDS);
        RateLimiter::hit($globalKey, self::LOGIN_DECAY_SECONDS);

        if (
            RateLimiter::attempts($key) === self::LOGIN_MAX_ATTEMPTS
            || RateLimiter::attempts($globalKey) === self::LOGIN_GLOBAL_MAX_ATTEMPTS
        ) {
            $label = $displayUsername ?? (string) $request->input('username');
            ActivityLogger::log('auth.locked', 'Login dikunci sementara setelah beberapa percobaan gagal untuk username "'.$label.'"', null, ['scope' => $scope]);
        }
    }

    protected function loginSucceeded(Request $request, string $scope, ?string $identifier = null): void
    {
        RateLimiter::clear($this->loginKey($request, $scope, $identifier));
        RateLimiter::clear($this->globalLoginKey($request, $scope, $identifier));
    }
}
