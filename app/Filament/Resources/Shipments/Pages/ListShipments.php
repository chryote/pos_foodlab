<?php

namespace App\Filament\Resources\Shipments\Pages;

use App\Filament\Resources\Shipments\ShipmentActions;
use App\Filament\Resources\Shipments\ShipmentResource;
use Filament\Resources\Pages\ListRecords;

class ListShipments extends ListRecords
{
    protected static string $resource = ShipmentResource::class;

    protected function getHeaderWidgets(): array
    {
        return [\App\Filament\Resources\Shipments\Widgets\ReadyPackagesWidget::class];
    }

    public function getHeaderWidgetsColumns(): int|array
    {
        return 1;
    }

    /** Mulai Pengiriman (satu atau banyak paket) dan Tolak Paket — logika di `ShipmentService`, form di `ShipmentActions`. */
    protected function getHeaderActions(): array
    {
        return [
            ShipmentActions::reject(),
            ShipmentActions::start(),
        ];
    }
}
