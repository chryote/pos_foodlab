<?php

namespace App\Filament\Resources\Outlets\Pages;

use App\Filament\Resources\Outlets\OutletResource;
use App\Services\ActivityLogger;
use Filament\Resources\Pages\CreateRecord;

class CreateOutlet extends CreateRecord
{
    protected static string $resource = OutletResource::class;

    protected static bool $canCreateAnother = false;

    protected function afterCreate(): void
    {
        ActivityLogger::log('outlet.created', "Menambah outlet {$this->record->name}", $this->record, [
            'company_id' => $this->record->company_id,
            'modal_awal' => $this->record->modal_awal,
            'aktif' => (bool) $this->record->is_active,
        ]);
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
