<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pengguna yang ditandai `must_change_password` hanya boleh membuka halaman
 * profil (untuk mengganti password) dan logout — selainnya dialihkan ke profil.
 * Request Livewire dibiarkan lewat supaya form profil sendiri tetap berfungsi.
 */
class RequirePasswordChange
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::user();

        if (
            $user
            && $user->must_change_password
            && ! $request->routeIs('filament.admin.auth.profile', 'staff.logout')
            && ! $request->is('livewire*', 'livewire-*')
            && ! $request->header('X-Livewire')
        ) {
            return redirect()->route('filament.admin.auth.profile');
        }

        return $next($request);
    }
}
