<?php

namespace App\Filament\Resources\Products\Pages;

use App\Filament\Resources\Products\ProductResource;
use App\Services\ActivityLogger;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Facades\Auth;

class CreateProduct extends CreateRecord
{
    protected static string $resource = ProductResource::class;

    protected static bool $canCreateAnother = false;

    protected function afterCreate(): void
    {
        $this->record->syncPhotoDocument(null, Auth::user());
        ActivityLogger::log('menu.created', "Menambah menu {$this->record->name} (Rp".number_format((float) $this->record->price, 0, ',', '.').')', $this->record, ['bahan' => $this->record->ingredients()->count()]);
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
