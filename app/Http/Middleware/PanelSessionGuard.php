<?php

namespace App\Http\Middleware;

use App\Services\ActivityLogger;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Penjaga sesi panel back-office:
 *  1. akun yang dinonaktifkan Admin Pusat langsung dikeluarkan (tidak menunggu sesi habis);
 *  2. sesi berakhir setelah `config('panel.idle_minutes')` menit TANPA aktivitas pengguna.
 *
 * Polling otomatis (lonceng 30 dtk, widget dasbor) BUKAN aktivitas pengguna —
 * kalau dihitung, sesi tidak akan pernah berakhir selama tab terbuka.
 */
class PanelSessionGuard
{
    private const KEY = 'panel_last_activity';

    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::user();

        if (! $user) {
            return $next($request);
        }

        // Hanya nilai eksplisit false/0 yang berarti nonaktif (null = atribut belum dimuat, bukan nonaktif).
        if ($user->is_active !== null && ! $user->is_active) {
            return $this->endSession($request, 'Akun Anda dinonaktifkan. Hubungi Admin Pusat.', 'auth.deactivated', 'Akun nonaktif ditolak masuk panel');
        }

        $idleSeconds = config('panel.idle_minutes') * 60;
        $last = $request->session()->get(self::KEY);

        if ($idleSeconds > 0 && $last && (now()->timestamp - $last) >= $idleSeconds) {
            return $this->endSession(
                $request,
                'Sesi berakhir karena tidak aktif selama '.config('panel.idle_minutes').' menit. Silakan login kembali.',
                'auth.timeout',
                'Sesi panel berakhir otomatis (tidak aktif)'
            );
        }

        if (! self::isPollOnly($request)) {
            $request->session()->put(self::KEY, now()->timestamp);
        }

        return $next($request);
    }

    /** Request Livewire yang isinya hanya refresh otomatis (wire:poll), tanpa aksi/perubahan dari pengguna. */
    public static function isPollOnly(Request $request): bool
    {
        if (! $request->header('X-Livewire')) {
            return false;
        }

        return self::componentsArePollOnly((array) $request->input('components', []));
    }

    /** @param  array<int, array<string, mixed>>  $components */
    public static function componentsArePollOnly(array $components): bool
    {
        if ($components === []) {
            return false;
        }

        foreach ($components as $component) {
            if (! empty($component['updates'])) {
                return false;
            }

            foreach ((array) ($component['calls'] ?? []) as $call) {
                if (($call['method'] ?? null) !== '$refresh') {
                    return false;
                }
            }
        }

        return true;
    }

    private function endSession(Request $request, string $message, string $action, string $description): Response
    {
        ActivityLogger::log($action, $description);

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        $request->session()->flash('warning', $message);

        // Request Livewire (aksi/polling) tidak bisa menerima redirect login — 419 membuat
        // Livewire menawarkan muat-ulang halaman, yang kemudian dialihkan ke login.
        if ($request->header('X-Livewire')) {
            return response('Sesi berakhir.', 419);
        }

        return redirect()->route('staff.login');
    }
}
