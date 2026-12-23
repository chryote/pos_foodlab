<?php

namespace App\Filament\Resources\Outlets\Pages;

use App\Filament\Resources\Outlets\OutletResource;
use App\Services\ActivityLogger;
use Filament\Resources\Pages\EditRecord;

class EditOutlet extends EditRecord
{
    protected static string $resource = OutletResource::class;

    /** @var array<string, mixed> */
    private array $before = [];

    protected function beforeSave(): void
    {
        $this->before = [
            'name' => $this->record->name,
            'address' => $this->record->address,
            'modal_awal' => $this->record->modal_awal,
            'is_active' => (bool) $this->record->is_active,
        ];
    }

    protected function afterSave(): void
    {
        $this->record->refresh();

        ActivityLogger::log('outlet.updated', "Mengubah outlet {$this->record->name}", $this->record, [
            'sebelum' => $this->before,
            'sesudah' => [
                'name' => $this->record->name,
                'address' => $this->record->address,
                'modal_awal' => $this->record->modal_awal,
                'is_active' => (bool) $this->record->is_active,
            ],
        ]);
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
