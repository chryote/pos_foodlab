<?php

namespace App\Filament\Resources\MenuSchedules\Pages;

use App\Filament\Resources\MenuSchedules\MenuScheduleResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListMenuSchedules extends ListRecords
{
    protected static string $resource = MenuScheduleResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('Tambah jadwal')];
    }
}
