<?php

namespace App\Filament\Resources\Shipments\Widgets;

use App\Filament\Resources\Shipments\ShipmentActions;
use Filament\Widgets\Widget;

/** Header halaman Pengiriman: paket yang sudah lolos QC dan menunggu diambil dari Packing (terlama dulu). */
class ReadyPackagesWidget extends Widget
{
    protected string $view = 'filament.widgets.ready-packages-widget';

    protected ?string $pollingInterval = '15s';

    protected int|string|array $columnSpan = 'full';

    public function getPackages()
    {
        return ShipmentActions::readyPackages();
    }
}
