<?php

namespace App\Filament\Resources\PosChecklistItems\Pages;

use App\Filament\Resources\PosChecklistItems\PosChecklistItemResource;
use App\Services\ActivityLogger;
use Filament\Resources\Pages\CreateRecord;

class CreatePosChecklistItem extends CreateRecord
{
    protected static string $resource = PosChecklistItemResource::class;

    protected function afterCreate(): void
    {
        $item = $this->getRecord();
        ActivityLogger::log(
            'settings.pos_checklist_created',
            "Menambah item checklist POS {$item->label} ({$item->key})",
            $item,
        );
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
