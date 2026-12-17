<?php

namespace App\Filament\Resources\Companies\Pages;

use App\Filament\Resources\Companies\CompanyResource;
use App\Services\ActivityLogger;
use Filament\Resources\Pages\CreateRecord;

class CreateCompany extends CreateRecord
{
    protected static string $resource = CompanyResource::class;

    protected static bool $canCreateAnother = false;

    protected function afterCreate(): void
    {
        ActivityLogger::log('company.created', "Menambah perusahaan {$this->record->name} ({$this->record->code})", $this->record, [
            'type' => $this->record->type,
            'aktif' => (bool) $this->record->is_active,
        ]);
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
