<?php

namespace App\Filament\Resources\PosChecklistItems\Pages;

use App\Filament\Resources\PosChecklistItems\PosChecklistItemResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListPosChecklistItems extends ListRecords
{
    protected static string $resource = PosChecklistItemResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('Tambah item')];
    }
}
