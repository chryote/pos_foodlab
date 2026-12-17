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
    private const LOGIN_DECAY_SECONDS = 300;

    private function loginKey(Request $request, string $scope): string
    {
        return $scope.'|'.mb_strtolower((string) $request->input('username')).'|'.$request->ip();
    }

    /** Kembalikan redirect berisi pesan terkunci bila sudah terlalu banyak gagal; null bila boleh lanjut. */
    protected function lockedOut(Request $request, string $scope, string $field = 'password'): ?RedirectResponse
    {
        $key = $this->loginKey($request, $scope);

        if (! RateLimiter::tooManyAttempts($key, self::LOGIN_MAX_ATTEMPTS)) {
            return null;
        }

        $seconds = RateLimiter::availableIn($key);

        return back()->withErrors([
            $field => 'Terlalu banyak percobaan gagal. Coba lagi dalam '.ceil($seconds / 60).' menit.',
        ]);
    }

    protected function loginFailed(Request $request, string $scope): void
    {
        $key = $this->loginKey($request, $scope);
        RateLimiter::hit($key, self::LOGIN_DECAY_SECONDS);

        if (RateLimiter::attempts($key) === self::LOGIN_MAX_ATTEMPTS) {
            ActivityLogger::log('auth.locked', 'Login dikunci sementara setelah '.self::LOGIN_MAX_ATTEMPTS.' percobaan gagal untuk username "'.$request->input('username').'"', null, ['scope' => $scope]);
        }
    }

    protected function loginSucceeded(Request $request, string $scope): void
    {
        RateLimiter::clear($this->loginKey($request, $scope));
    }
}
