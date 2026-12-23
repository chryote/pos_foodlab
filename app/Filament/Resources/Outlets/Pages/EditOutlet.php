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

    private ?string $pendingOutletPin = null;

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $pin = trim((string) ($data['outlet_pin'] ?? ''));
        $this->pendingOutletPin = $pin !== '' ? $pin : null;
        unset($data['outlet_pin']);

        return $data;
    }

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
        if ($this->pendingOutletPin !== null) {
            $this->record->setOutletPin($this->pendingOutletPin);
            ActivityLogger::log('outlet.pin_updated', "Mengubah PIN outlet {$this->record->name}", $this->record);
        }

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
