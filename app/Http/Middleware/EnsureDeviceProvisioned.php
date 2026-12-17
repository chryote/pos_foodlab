<?php

namespace App\Http\Middleware;

use App\Models\DeviceProvisioning;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pengganti "blokir akses publik di level proxy Nginx" (Keputusan Arsitektur
 * Dokumen 2 Bagian 4.2) — dipindah ke middleware Laravel karena Cloud Hosting
 * Hostinger tidak memberi akses konfigurasi reverse-proxy custom (lihat
 * diskusi hosting di sesi ini). Efeknya sama: tanpa token device yang sah,
 * pengunjung dapat halaman 404 generic, bukan halaman login.
 */
class EnsureDeviceProvisioned
{
    protected const COOKIE_NAME = 'device_token';

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        // Token dari URL SELALU menang atas cookie lama — sama seperti fix
        // EnsureCompanyDeviceProvisioned (2026-09-23): tanpa ini, begitu ada
        // cookie tersimpan dari outlet/device lain, cookie tidak akan pernah
        // ter-refresh lagi walau URL bawa ?device_token= yang baru.
        $queryToken = $request->query('device_token');
        $token = $queryToken ?? $request->cookie(self::COOKIE_NAME);

        $provisioning = $token
            ? DeviceProvisioning::where('device_token', $token)->where('status', 'aktif')->first()
            : null;

        // Token device milik PT (company_id, tanpa outlet_id) bukan token POS —
        // tanpa outlet, POS tidak tahu harus bekerja di outlet mana.
        if (! $provisioning || ! $provisioning->outlet_id) {
            // Login terbuka masa review: halaman login kasir/SPV boleh dibuka tanpa token; outlet ditentukan dari
            // username kredensial harian / akun SPV (Pos\AuthController::verifyCredential), lalu cookie token dipasang.
            if (\App\Support\ReviewBypass::openLogin() && $request->routeIs('pos.login', 'pos.login.credential', 'pos.login.restart', 'pos.login.back')) {
                $request->attributes->set('device_outlet_id', null);

                return $next($request);
            }

            abort(404);
        }

        $request->attributes->set('device_outlet_id', $provisioning->outlet_id);

        $response = $next($request);

        // Simpan token via cookie 1 tahun begitu tervalidasi — supaya kunjungan
        // berikutnya tidak perlu membawa ?device_token= lagi di URL.
        if ($queryToken && $response instanceof \Symfony\Component\HttpFoundation\Response) {
            $response->headers->setCookie(Cookie::make(self::COOKIE_NAME, $queryToken, 60 * 24 * 365));
        }

        return $response;
    }
}
