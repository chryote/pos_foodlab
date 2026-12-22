<?php

namespace App\Filament\Resources\ReceiptFormats\Pages;

use App\Filament\Resources\ReceiptFormats\ReceiptFormatResource;
use App\Services\ActivityLogger;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Facades\Auth;

class EditReceiptFormat extends EditRecord
{
    protected static string $resource = ReceiptFormatResource::class;

    private ?string $previousHeaderPath = null;

    private ?string $previousQrisPath = null;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()
                ->after(function (): void {
                    $scope = $this->record->outlet?->name ?? 'Semua Outlet (Default Global)';
                    ActivityLogger::log('settings.receipt_format_deleted', "Menghapus format nota untuk {$scope}");
                }),
        ];
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $data['updated_by'] = Auth::id();

        return $data;
    }

    protected function beforeSave(): void
    {
        $this->previousHeaderPath = $this->record->header_image_path;
        $this->previousQrisPath = $this->record->qris_image_path;
    }

    protected function afterSave(): void
    {
        $this->record->refresh();
        $this->record->syncImageDocuments($this->previousHeaderPath, $this->previousQrisPath, Auth::user());
        $this->record->refresh();

        $scope = $this->record->outlet?->name ?? 'Semua Outlet (Default Global)';
        ActivityLogger::log('settings.receipt_format_updated', "Mengubah format nota untuk {$scope}", $this->record, [
            'outlet_id' => $this->record->outlet_id,
            'header_image' => filled($this->record->header_image_path),
            'qris_image' => filled($this->record->qris_image_path),
            'aktif' => (bool) $this->record->is_active,
        ]);
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
