<?php

namespace App\Filament\Resources\WarehouseStocks\Pages;

use App\Filament\Resources\WarehouseStocks\Actions\AdjustStockAction;
use App\Filament\Resources\WarehouseStocks\WarehouseStockResource;
use Filament\Resources\Pages\ViewRecord;

class ViewWarehouseStock extends ViewRecord
{
    protected static string $resource = WarehouseStockResource::class;

    public function getTitle(): string
    {
        return 'Stok '.$this->getRecord()->ingredient->name;
    }

    protected function getHeaderActions(): array
    {
        return [
            AdjustStockAction::make(),
        ];
    }
}
