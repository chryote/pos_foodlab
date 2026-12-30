<?php

namespace App\Filament\Resources\Ingredients\Pages;

use App\Filament\Resources\Ingredients\IngredientResource;
use App\Services\ActivityLogger;
use Filament\Resources\Pages\EditRecord;

class EditIngredient extends EditRecord
{
    protected static string $resource = IngredientResource::class;

    protected function afterSave(): void
    {
        $item = $this->getRecord();
        ActivityLogger::log('settings.item_updated', "Mengubah master item {$item->code} {$item->name}", $item, $item->getChanges());
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
