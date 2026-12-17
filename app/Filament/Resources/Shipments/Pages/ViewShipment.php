<?php

namespace App\Filament\Resources\Shipments\Pages;

use App\Filament\Resources\Shipments\ShipmentActions;
use App\Filament\Resources\Shipments\ShipmentResource;
use Filament\Resources\Pages\ViewRecord;

class ViewShipment extends ViewRecord
{
    protected static string $resource = ShipmentResource::class;

    /** Aksi yang sama dengan di daftar, supaya tidak perlu kembali ke tabel untuk konfirmasi tiba / lapor kendala / cetak. */
    protected function getHeaderActions(): array
    {
        return [
            ShipmentActions::deliver(),
            ShipmentActions::incident(),
            ...ShipmentActions::documents(),
        ];
    }
}
