<?php

namespace App\Http\Middleware;

use App\Models\DeviceProvisioning;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * Varian company dari EnsureDeviceProvisioned (POS) — dipakai jalur login
 * staf non-kasir (Fase 8 SCM). Beda penting dari versi outlet: versi outlet
 * bisa hardcode ke outlet pilot tunggal (`ResolvesCurrentOutlet`), tapi di
 * sini beberapa PT (Produksi/Packing/Pengiriman) beneran perlu dibedakan,
 * jadi provisioning yang cocok disimpan di request attributes untuk dipakai
 * controller lewat trait `ResolvesCurrentCompanyDevice`.
 */
class EnsureCompanyDeviceProvisioned
{
    protected const COOKIE_NAME = 'company_device_token';

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        // Token dari URL SELALU menang atas cookie lama — supaya klik link
        // login role/PT lain (tiap role di erp-overview.blade.php punya
        // device_token sendiri) langsung ganti konteks company, bukan
        // kepentok cookie dari percobaan login sebelumnya di company lain.
        $queryToken = $request->query('device_token');
        $token = $queryToken ?? $request->cookie(self::COOKIE_NAME);

        $provisioning = $token
            ? DeviceProvisioning::whereNotNull('company_id')->where('device_token', $token)->where('status', 'aktif')->first()
            : null;

        if (! $provisioning) {
            // Login terbuka masa review: login staf & panel bisa dibuka tanpa token; PT ditentukan dari akun saat login
            // (Staff\AuthController::verifyCredential). Panel tanpa login → ke halaman login staf, bukan 404.
            if (\App\Support\ReviewBypass::openLogin()) {
                if ($request->routeIs('staff.*')) {
                    $request->attributes->set('companyDeviceProvisioning', null);

                    return $next($request);
                }

                if (! \Illuminate\Support\Facades\Auth::check()) {
                    return redirect()->route('staff.login');
                }

                $request->attributes->set('companyDeviceProvisioning', null);

                return $next($request);
            }

            abort(404);
        }

        $request->attributes->set('companyDeviceProvisioning', $provisioning);

        $response = $next($request);

        if ($queryToken && $response instanceof Response) {
            $response->headers->setCookie(Cookie::make(self::COOKIE_NAME, $queryToken, 60 * 24 * 365));
        }

        return $response;
    }
}
