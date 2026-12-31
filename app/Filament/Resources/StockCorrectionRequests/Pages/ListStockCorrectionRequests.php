<?php

namespace App\Filament\Resources\StockCorrectionRequests\Pages;

use App\Filament\Pages\OutletStockAdjustment;
use App\Filament\Resources\StockCorrectionRequests\StockCorrectionRequestResource;
use App\Filament\Support\AdminPusatAccess;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;

class ListStockCorrectionRequests extends ListRecords
{
    protected static string $resource = StockCorrectionRequestResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('inputKoreksi')
                ->label('Input / Koreksi Stok Outlet')
                ->icon(Heroicon::OutlinedPlusCircle)
                ->color('primary')
                ->url(fn (): string => OutletStockAdjustment::getUrl(['mode' => 'set']))
                ->visible(fn (): bool => AdminPusatAccess::check()),
        ];
    }
}
