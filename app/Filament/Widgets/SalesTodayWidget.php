<?php

namespace App\Filament\Widgets;

use App\Services\Dsh\DashboardService;
use Filament\Widgets\Widget;

/**
 * Polling 10 detik (2026-09-22, migrasi Filament Fase 6) — pola bawaan
 * Filament (`$pollingInterval`) menggantikan `useEffect`+`setInterval`+
 * `router.reload` manual di versi Inertia, tetap konsisten dengan Keputusan
 * Arsitektur POS (polling, bukan WebSocket/Reverb).
 *
 * Diubah dari `StatsOverviewWidget` bawaan Filament jadi widget kustom
 * (2026-09-23, audit `frontend-design`) — `Stat::make()` bawaan Filament TIDAK
 * punya method `->color()` untuk mewarnai kartu/ikon per stat (cuma
 * `descriptionColor()`/`chartColor()`), jadi tidak bisa dibuat konsisten
 * dengan pola badge ikon+aksen-warna yang sudah dipakai di seluruh app ini
 * (halaman ringkasan ERP, dst) selama masih pakai kelas bawaan itu.
 */
class SalesTodayWidget extends Widget
{
    protected string $view = 'filament.widgets.sales-today-widget';

    protected ?string $pollingInterval = '10s';

    protected static ?int $sort = 1;

    protected int|string|array $columnSpan = 'full';

    // Memuat total setoran kas semua outlet — hanya role manajemen.
    public static function canView(): bool
    {
        return \App\Filament\Support\CompanyRoleAccess::management();
    }

    public function getSalesToday(): array
    {
        $service = app(DashboardService::class);
        $sales = $service->salesToday(); // konsolidasi semua outlet
        $kasRecap = $service->kasRecap();

        return [
            'totalRevenue' => $sales['totalRevenue'],
            'orderCount' => $sales['orderCount'],
            'totalKas' => collect($kasRecap)->sum('total'),
            'jumlahSetoran' => collect($kasRecap)->sum('jumlah'),
        ];
    }
}
