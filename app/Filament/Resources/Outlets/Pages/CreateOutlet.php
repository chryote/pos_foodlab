<?php

namespace App\Filament\Resources\Outlets\Pages;

use App\Filament\Resources\Outlets\OutletResource;
use App\Services\ActivityLogger;
use Filament\Resources\Pages\CreateRecord;

class CreateOutlet extends CreateRecord
{
    protected static string $resource = OutletResource::class;

    protected static bool $canCreateAnother = false;

    private ?string $pendingOutletPin = null;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $pin = trim((string) ($data['outlet_pin'] ?? ''));
        $this->pendingOutletPin = $pin !== '' ? $pin : null;
        unset($data['outlet_pin']);

        return $data;
    }

    protected function afterCreate(): void
    {
        if ($this->pendingOutletPin !== null) {
            $this->record->setOutletPin($this->pendingOutletPin);
            ActivityLogger::log('outlet.pin_updated', "Mengatur PIN outlet {$this->record->name}", $this->record);
        }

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
