<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Varian company dari EnsurePosAuthenticated — dipakai staf non-kasir
 * (Fase 8 SCM). Sengaja pakai guard Auth::login() yang SAMA dengan kasir
 * (bukan sesi terpisah seperti spv_session.*) — beda dari SPV Regional yang
 * butuh sesi terpisah supaya bisa oversight TANPA mengganggu kasir yang
 * sedang aktif di device outlet yang SAMA. Staf PT lain beroperasi dari
 * device fisik yang berbeda sama sekali (fasilitas produksi/packing/
 * pengiriman, bukan booth outlet), jadi risiko tabrakan sesi ini tidak
 * relevan di sini.
 */
class EnsureCompanyAuthenticated
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! Auth::check()) {
            return redirect()->route('staff.login');
        }

        return $next($request);
    }
}
