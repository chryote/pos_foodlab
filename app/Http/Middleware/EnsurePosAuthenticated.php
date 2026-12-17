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

        // Kasir yang login harus punya peran kasir aktif di outlet sesi saat ini.
        $outletId = $request->session()->get('pos_outlet_id');

        $hasKasirAccess = UserOutletRole::where('user_id', Auth::id())
            ->when($outletId, fn ($q) => $q->where('outlet_id', $outletId))
            ->where('role', 'kasir')
            ->where('is_active', true)
            ->exists();

        if (! $hasKasirAccess) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('pos.login');
        }

        return $next($request);
    }
}
