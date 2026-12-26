<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\OutletOfflineIncidents\OutletOfflineIncidentResource;
use App\Filament\Support\CompanyRoleAccess;
use App\Services\Pos\OutletConnectivityService;
use Filament\Widgets\Widget;

/**
 * Dasbor /admin: detektor real-time status koneksi POS setiap outlet (heartbeat 10 detik,
 * antrian transaksi offline tertunda/gagal, serta ekspor JSON diagnostik untuk analisis
 * cepat oleh manusia maupun agentic coder).
 */
class OfflineOutletDetectorWidget extends Widget
{
    protected string $view = 'filament.widgets.offline-outlet-detector-widget';

    protected ?string $pollingInterval = '10s';

    protected static ?int $sort = -8;

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return CompanyRoleAccess::management();
    }

    /**
     * @return array<string, mixed>
     */
    public function getSnapshot(): array
    {
        return app(OutletConnectivityService::class)->snapshot();
    }

    public function getIncidentsUrl(): string
    {
        return OutletOfflineIncidentResource::getUrl('index');
    }

    public function getJsonUrl(): string
    {
        return route('filament.admin.offline-detector.json');
    }
}
