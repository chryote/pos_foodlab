<?php

namespace App\Filament\Resources\Products\Pages;

use App\Filament\Resources\Products\ProductResource;
use App\Services\ActivityLogger;
use Filament\Resources\Pages\EditRecord;

class EditProduct extends EditRecord
{
    protected static string $resource = ProductResource::class;

    /** @var array<string, mixed> */
    private array $before = [];

    protected function beforeSave(): void
    {
        $this->before = ['harga' => (float) $this->record->price, 'aktif' => (bool) $this->record->is_active, 'bahan' => $this->record->ingredients()->count()];
    }

    protected function afterSave(): void
    {
        $this->record->refresh();
        ActivityLogger::log('menu.updated', "Mengubah menu {$this->record->name}", $this->record, [
            'sebelum' => $this->before,
            'sesudah' => ['harga' => (float) $this->record->price, 'aktif' => (bool) $this->record->is_active, 'bahan' => $this->record->ingredients()->count()],
        ]);
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
