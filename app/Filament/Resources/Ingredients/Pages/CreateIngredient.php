<?php

namespace App\Filament\Resources\Ingredients\Pages;

use App\Filament\Resources\Ingredients\IngredientResource;
use App\Services\ActivityLogger;
use Filament\Resources\Pages\CreateRecord;

class CreateIngredient extends CreateRecord
{
    protected static string $resource = IngredientResource::class;

    protected function afterCreate(): void
    {
        $item = $this->getRecord();
        ActivityLogger::log('settings.item_created', "Menambah item {$item->code} {$item->name}", $item);
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
