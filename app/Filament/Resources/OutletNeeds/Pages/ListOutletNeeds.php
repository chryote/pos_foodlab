<?php

namespace App\Filament\Resources\OutletNeeds\Pages;

use App\Filament\Resources\OutletNeeds\OutletNeedResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListOutletNeeds extends ListRecords
{
    protected static string $resource = OutletNeedResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('Tambah kebutuhan')];
    }
}
