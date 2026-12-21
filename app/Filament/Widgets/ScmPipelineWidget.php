<?php

namespace App\Filament\Widgets;

use App\Services\Dsh\DashboardService;
use Filament\Widgets\Widget;

class ScmPipelineWidget extends Widget
{
    protected string $view = 'filament.widgets.scm-pipeline-widget';

    protected ?string $pollingInterval = '10s';

    protected static ?int $sort = 4;

    protected int|string|array $columnSpan = 'full';

    // Disembunyikan dari dasbor manajemen.
    public static function canView(): bool
    {
        return false;
    }

    public function getScmPipeline(): array
    {
        return app(DashboardService::class)->scmPipeline();
    }
}
