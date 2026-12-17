<?php

namespace App\Providers\Filament;

use App\Http\Middleware\EnsureCompanyAuthenticated;
use App\Http\Middleware\EnsureCompanyDeviceProvisioned;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\HtmlString;
use Illuminate\View\Middleware\ShareErrorsFromSession;

/**
 * Panel Admin Pusat/Manajer Holding/Owner (migrasi Filament, 2026-09-22) —
 * SENGAJA tidak pakai `->login()` bawaan Filament. Login tetap lewat flow
 * yang sudah ada (Staff\AuthController — kredensial+wajah, atau bypass
 * kredensial-saja khusus admin_pusat) — panel ini murni dipasang DI BELAKANG
 * middleware yang sama dengan seluruh area staf lain
 * (company.device.provisioned + company.auth), bukan sistem auth terpisah.
 * `->spa()` wajib aktif (lihat riset: Filament defaultnya full-page-reload
 * antar halaman, beda dari Inertia yang sudah SPA).
 */
class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->viteTheme('resources/css/filament/admin/theme.css')
            ->spa()
            // Sidebar bisa diciutkan jadi strip ikon di desktop (tombol di topbar);
            // status ciut/luas diingat Filament di localStorage.
            ->sidebarCollapsibleOnDesktop()
            ->colors([
                'primary' => Color::hex('#2f6feb'),
                'success' => Color::hex('#2f8f5b'),
            ])
            ->brandLogo(fn () => new HtmlString(
                '<span class="flex h-8 w-8 items-center justify-center rounded-lg bg-primary-600 text-sm font-bold text-white">C</span>'
            ))
            ->brandLogoHeight('2rem')
            ->renderHook(
                PanelsRenderHook::TOPBAR_LOGO_AFTER,
                fn () => view('filament.role-badge'),
            )
            // Tombol ciut/luas sidebar di baris atas sidebar (bukan di topbar).
            ->renderHook(
                PanelsRenderHook::SIDEBAR_NAV_START,
                fn () => view('filament.sidebar-toggle'),
            )
            // Topbar kanan: jam & tanggal (WIB) | pencarian | Beri Masukan + lonceng tugas | menu pengguna.
            ->renderHook(
                PanelsRenderHook::GLOBAL_SEARCH_BEFORE,
                fn () => view('filament.clock'),
            )
            ->renderHook(
                PanelsRenderHook::USER_MENU_BEFORE,
                fn () => view('filament.topbar-extras'),
            )
            // Banner masa review (REVIEW_BANNER=false untuk mematikan sebelum go-live).
            ->renderHook(
                PanelsRenderHook::CONTENT_START,
                fn () => config('panel.review_banner') ? view('filament.review-banner') : '',
            )
            // Menu pengguna: "Profil Saya" (edit profil + ubah password).
            ->profile(\App\Filament\Pages\Auth\EditProfile::class, isSimple: false)
            // Urutan grup menu SPV Produksi; grup lain mengikuti setelahnya.
            ->navigationGroups(['Produksi', 'Stok', 'Laporan', 'Pantau SCM'])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            // Dasbor kustom (filter periode & outlet) ditemukan otomatis dari app/Filament/Pages/Dashboard.php.
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->widgets([])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
                EnsureCompanyDeviceProvisioned::class,
            ])
            // Cetak dokumen PDF di tab baru: rute di dalam panel agar login & middleware panel berlaku (lihat App\Support\Documents).
            ->authenticatedRoutes(function () {
                \Illuminate\Support\Facades\Route::get('/dokumen/{doc}', [\App\Http\Controllers\DocumentController::class, 'show'])
                    ->middleware('signed')
                    ->name('dokumen');
            })
            ->authMiddleware([
                EnsureCompanyAuthenticated::class,
                \App\Http\Middleware\PanelSessionGuard::class,
                \App\Http\Middleware\RequirePasswordChange::class,
            ]);
    }
}
