<?php

namespace App\Filament\Resources\OutletNeeds\Pages;

use App\Filament\Resources\OutletNeeds\OutletNeedResource;
use App\Services\ActivityLogger;
use Filament\Resources\Pages\CreateRecord;

class CreateOutletNeed extends CreateRecord
{
    protected static string $resource = OutletNeedResource::class;

    protected function afterCreate(): void
    {
        $need = $this->getRecord();
        ActivityLogger::log('settings.outlet_need_created', "Menambah kebutuhan outlet {$need->name}", $need);
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
