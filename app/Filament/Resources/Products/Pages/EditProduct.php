<?php

namespace App\Filament\Resources\Products\Pages;

use App\Filament\Resources\Products\ProductResource;
use App\Services\ActivityLogger;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Facades\Auth;

class EditProduct extends EditRecord
{
    protected static string $resource = ProductResource::class;

    /** @var array<string, mixed> */
    private array $before = [];

    private ?string $previousPhotoPath = null;

    protected function beforeSave(): void
    {
        $this->previousPhotoPath = $this->record->photo_path;
        $this->before = [
            'harga' => (float) $this->record->price,
            'aktif' => (bool) $this->record->is_active,
            'bahan' => $this->record->ingredients()->count(),
            'foto' => (bool) $this->record->photo_path,
        ];
    }

    /**
     * Filament saves Repeater relationships during getState() before handleRecordUpdate(),
     * so sync brand_id first inside the active DB transaction before ProductIngredient::saving() runs.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        if (array_key_exists('brand_id', $data)) {
            $nextBrandId = $data['brand_id'] !== null ? (int) $data['brand_id'] : null;
            if ($this->record->brand_id !== $nextBrandId) {
                $this->record->forceFill(['brand_id' => $nextBrandId])->saveQuietly();
            }
        }

        return $data;
    }

    protected function afterSave(): void
    {
        $this->record->refresh();
        $this->record->syncPhotoDocument($this->previousPhotoPath, Auth::user());
        $this->record->refresh();

        ActivityLogger::log('menu.updated', "Mengubah menu {$this->record->name}", $this->record, [
            'sebelum' => $this->before,
            'sesudah' => [
                'harga' => (float) $this->record->price,
                'aktif' => (bool) $this->record->is_active,
                'bahan' => $this->record->ingredients()->count(),
                'foto' => (bool) $this->record->photo_path,
            ],
        ]);
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
