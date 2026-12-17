<?php

namespace App\Filament\Resources\DeliveryInvoices\Pages;

use App\Filament\Resources\DeliveryInvoices\DeliveryInvoiceResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListDeliveryInvoices extends ListRecords
{
    protected static string $resource = DeliveryInvoiceResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
