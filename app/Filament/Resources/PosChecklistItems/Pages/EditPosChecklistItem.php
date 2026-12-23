<?php

namespace App\Filament\Resources\PosChecklistItems\Pages;

use App\Filament\Resources\PosChecklistItems\PosChecklistItemResource;
use App\Models\PosChecklistItem;
use App\Services\ActivityLogger;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditPosChecklistItem extends EditRecord
{
    protected static string $resource = PosChecklistItemResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()
                ->after(function (PosChecklistItem $record): void {
                    ActivityLogger::log(
                        'settings.pos_checklist_deleted',
                        "Menghapus item checklist POS {$record->label} ({$record->key})",
                        $record,
                    );
                }),
        ];
    }

    protected function afterSave(): void
    {
        $item = $this->getRecord();
        ActivityLogger::log(
            'settings.pos_checklist_updated',
            "Mengubah item checklist POS {$item->label} ({$item->key})",
            $item,
            $item->getChanges(),
        );
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
