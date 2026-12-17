<?php

namespace App\Filament\Resources\Companies\Pages;

use App\Filament\Resources\Companies\CompanyResource;
use App\Services\ActivityLogger;
use Filament\Resources\Pages\EditRecord;

class EditCompany extends EditRecord
{
    protected static string $resource = CompanyResource::class;

    /** @var array<string, mixed> */
    private array $before = [];

    protected function beforeSave(): void
    {
        $this->before = [
            'name' => $this->record->name,
            'code' => $this->record->code,
            'type' => $this->record->type,
            'is_active' => (bool) $this->record->is_active,
        ];
    }

    protected function afterSave(): void
    {
        $this->record->refresh();

        ActivityLogger::log('company.updated', "Mengubah perusahaan {$this->record->name}", $this->record, [
            'sebelum' => $this->before,
            'sesudah' => [
                'name' => $this->record->name,
                'code' => $this->record->code,
                'type' => $this->record->type,
                'is_active' => (bool) $this->record->is_active,
            ],
        ]);
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
