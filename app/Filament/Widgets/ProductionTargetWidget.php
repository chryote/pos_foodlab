<?php

namespace App\Filament\Widgets;

use App\Filament\Support\CompanyRoleAccess;
use App\Services\Dsh\ScmInsightsService;
use Filament\Widgets\Widget;

/** SPV Produksi — realisasi produksi 7 hari terakhir vs target harian × 7. */
class ProductionTargetWidget extends Widget
{
    protected string $view = 'filament.widgets.production-target-widget';

    protected ?string $pollingInterval = '30s';

    protected static ?int $sort = 2;

    protected int|string|array $columnSpan = 1;

    public static function canView(): bool
    {
        return CompanyRoleAccess::check(['spv_produksi']);
    }

    public function getRows(): array
    {
        return app(ScmInsightsService::class)->productionTarget(7);
    }
}
