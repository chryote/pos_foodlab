<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class VerifyErpSyncSignature
{
    public function handle(Request $request, Closure $next): Response
    {
        $secret = (string) config('erp_sync.secret');

        if ($secret === '') {
            return response()->json(['message' => 'ERP sync secret belum dikonfigurasi.'], 503);
        }

        $timestamp = (string) $request->header('X-Pos-Sync-Timestamp', '');
        $signature = (string) $request->header('X-Pos-Sync-Signature', '');

        if ($timestamp === '' || $signature === '' || ! ctype_digit($timestamp)) {
            return response()->json(['message' => 'Header signature sinkronisasi ERP tidak valid.'], 401);
        }

        if (abs(now()->timestamp - (int) $timestamp) > 300) {
            return response()->json(['message' => 'Signature sinkronisasi ERP sudah kedaluwarsa.'], 401);
        }

        $expected = hash_hmac('sha256', $timestamp.'.'.$request->getContent(), $secret);

        if (! hash_equals($expected, $signature)) {
            return response()->json(['message' => 'Signature sinkronisasi ERP tidak cocok.'], 401);
        }

        return $next($request);
    }
}
