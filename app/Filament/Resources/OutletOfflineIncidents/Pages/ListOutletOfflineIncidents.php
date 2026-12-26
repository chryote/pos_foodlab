<?php

namespace App\Filament\Resources\OutletOfflineIncidents\Pages;

use App\Filament\Resources\OutletOfflineIncidents\OutletOfflineIncidentResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;

class ListOutletOfflineIncidents extends ListRecords
{
    protected static string $resource = OutletOfflineIncidentResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('jsonSnapshot')
                ->label('Buka JSON Diagnostik')
                ->icon(Heroicon::OutlinedCodeBracket)
                ->color('gray')
                ->url(fn (): string => route('filament.admin.offline-detector.json'), shouldOpenInNewTab: true),
        ];
    }
}
