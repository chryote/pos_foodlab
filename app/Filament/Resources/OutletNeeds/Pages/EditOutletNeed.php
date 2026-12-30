<?php

namespace App\Filament\Resources\OutletNeeds\Pages;

use App\Filament\Resources\OutletNeeds\OutletNeedResource;
use App\Services\ActivityLogger;
use Filament\Resources\Pages\EditRecord;

class EditOutletNeed extends EditRecord
{
    protected static string $resource = OutletNeedResource::class;

    protected function afterSave(): void
    {
        $need = $this->getRecord();
        ActivityLogger::log('settings.outlet_need_updated', "Mengubah kebutuhan outlet {$need->name}", $need, $need->getChanges());
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
