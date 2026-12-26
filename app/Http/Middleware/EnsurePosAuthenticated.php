<?php

namespace App\Http\Middleware;

use App\Models\Outlet;
use App\Models\UserOutletRole;
use App\Services\Pos\OutletConnectivityService;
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

        if ($request->session()->get('pos_login.pending_checklist')) {
            return redirect()->route('pos.login');
        }

        // Pegawai POS yang login harus punya peran kasir/barista aktif di outlet sesi saat ini.
        $outletId = $request->session()->get('pos_outlet_id');

        $hasPosAccess = UserOutletRole::where('user_id', Auth::id())
            ->when($outletId, fn ($q) => $q->where('outlet_id', $outletId))
            ->whereIn('role', ['kasir', 'barista'])
            ->where('is_active', true)
            ->exists();

        if (! $hasPosAccess) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('pos.login');
        }

        if (! $request->routeIs('pos.orders.sync', 'pos.connectivity.store')) {
            try {
                $outlet = Outlet::resolveForPos($request);
                $pendingHeader = $request->header('X-Pos-Pending-Count');
                $pendingCount = is_string($pendingHeader) && is_numeric($pendingHeader)
                    ? max(0, (int) $pendingHeader)
                    : null;

                app(OutletConnectivityService::class)->recordHeartbeat(
                    $outlet,
                    Auth::user(),
                    $pendingCount,
                    $request->ip(),
                    ['userAgent' => mb_substr((string) $request->userAgent(), 0, 250)],
                );
            } catch (\Throwable) {
                // Jangan blokir transaksi kasir bila pencatatan heartbeat bermasalah.
            }
        }

        return $next($request);
    }
}
