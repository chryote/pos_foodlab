<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\PackingOrders\PackingOrderResource;
use App\Filament\Support\CompanyRoleAccess;
use App\Models\PackingOrder;
use App\Support\PackingStatus;
use Filament\Widgets\Widget;

/** SPV Packing — daftar paket yang menunggu tindakan, yang paling mendesak di atas (QC gagal → QC → kemas). */
class PackingWorkListWidget extends Widget
{
    protected string $view = 'filament.widgets.packing-work-list-widget';

    protected ?string $pollingInterval = '15s';

    protected static ?int $sort = 2;

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return CompanyRoleAccess::check(['spv_packing']);
    }

    private static function query()
    {
        return PackingOrder::with('productionBatch.purchaseOrder.outlet')->whereIn('status', PackingStatus::ACTIONABLE);
    }

    /** @return \Illuminate\Support\Collection<int, PackingOrder> */
    public function getPackages()
    {
        return self::query()
            ->orderByRaw("case status when 'qc_gagal' then 1 when 'dikemas' then 2 else 3 end")
            ->orderBy('id')
            ->limit(8)
            ->get();
    }

    public function getTotal(): int
    {
        return self::query()->count();
    }

    public function urlFor(PackingOrder $package): string
    {
        return PackingOrderResource::getUrl('view', ['record' => $package]);
    }

    public function listUrl(): string
    {
        return PackingOrderResource::getUrl('index').'?filters[perlu_tindakan][isActive]=true';
    }
}
