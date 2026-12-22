<?php

namespace App\Filament\Resources\ReceiptFormats\Pages;

use App\Filament\Resources\ReceiptFormats\ReceiptFormatResource;
use App\Services\ActivityLogger;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Facades\Auth;

class CreateReceiptFormat extends CreateRecord
{
    protected static string $resource = ReceiptFormatResource::class;

    protected static bool $canCreateAnother = false;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['updated_by'] = Auth::id();

        return $data;
    }

    protected function afterCreate(): void
    {
        $this->record->syncImageDocuments(null, null, Auth::user());

        $scope = $this->record->outlet?->name ?? 'Semua Outlet (Default Global)';
        ActivityLogger::log('settings.receipt_format_created', "Menambah format nota untuk {$scope}", $this->record, [
            'outlet_id' => $this->record->outlet_id,
            'header_image' => filled($this->record->header_image_path),
            'qris_image' => filled($this->record->qris_image_path),
        ]);
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
