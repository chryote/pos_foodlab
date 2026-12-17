<?php

namespace App\Http\Middleware;

use App\Models\UserOutletRole;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsurePosAuthenticated
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! Auth::check()) {
            return redirect()->route('pos.login');
        }

        // Kasir yang login harus terdaftar di outlet milik device ini — kalau
        // tidak (mis. sesi kasir outlet A terbawa ke tablet outlet B), sesi
        // diakhiri supaya tidak bisa membuat transaksi di outlet yang salah.
        $outletId = $request->attributes->get('device_outlet_id');

        if ($outletId && ! UserOutletRole::where('user_id', Auth::id())
            ->where('outlet_id', $outletId)->where('role', 'kasir')->where('is_active', true)->exists()) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('pos.login');
        }

        return $next($request);
    }
}
