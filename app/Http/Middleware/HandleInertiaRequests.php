<?php

namespace App\Http\Middleware;

use App\Models\Outlet;
use App\Services\Pos\SpvPanelData;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            // Daftar "Yang Baru" untuk tombol kiri bawah layar kasir (hanya rute POS; lihat App\Support\Changelog).
            'changelog' => fn () => $request->routeIs('pos.*') ? \App\Support\Changelog::for('pos') : [],
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'receipt' => fn () => $request->session()->get('receipt'),
                'warning' => fn () => $request->session()->get('warning'),
            ],
            'spv' => [
                'active' => fn () => (bool) $request->session()->get('spv_session.active'),
                'pendingFace' => fn () => $request->session()->has('spv_session.user_id')
                    && ! $request->session()->get('spv_session.active'),
                'panel' => fn () => $request->session()->get('spv_session.active')
                    ? app(SpvPanelData::class)->build(
                        Outlet::find($request->attributes->get('device_outlet_id')) ?? Outlet::firstOrFail()
                    )
                    : null,
            ],
            // Dipakai Sidebar back-office (Staff/SDM/KEU/DSH) — di-share global
            // supaya tidak perlu diulang di tiap controller. Kosong (bukan
            // error) untuk kasir/SPV Regional yang tidak punya company role.
            'staffAuth' => fn () => Auth::check()
                ? [
                    'userName' => Auth::user()->name,
                    'roles' => Auth::user()->companyRoles()
                        ->where('is_active', true)
                        ->with('company')
                        ->get()
                        ->map(fn ($r) => ['role' => $r->role, 'companyName' => $r->company->name]),
                ]
                : null,
        ];
    }
}
