<?php

namespace App\Filament\Resources\CashHandovers\Pages;

use App\Filament\Resources\CashHandovers\CashHandoverResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListCashHandovers extends ListRecords
{
    protected static string $resource = CashHandoverResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
