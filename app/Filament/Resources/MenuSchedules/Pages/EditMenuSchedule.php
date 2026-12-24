<?php

namespace App\Filament\Resources\MenuSchedules\Pages;

use App\Filament\Resources\MenuSchedules\MenuScheduleResource;
use App\Models\MenuSchedule;
use App\Services\ActivityLogger;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditMenuSchedule extends EditRecord
{
    protected static string $resource = MenuScheduleResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()
                ->after(function (MenuSchedule $record): void {
                    $record->loadMissing('product');
                    $menuName = $record->product?->name ?? "#{$record->product_id}";

                    ActivityLogger::log(
                        'settings.menu_schedule_deleted',
                        "Menghapus jadwal menu berjangka {$menuName} ({$record->windowLabel()})",
                        $record,
                    );
                }),
        ];
    }

    protected function afterSave(): void
    {
        $schedule = $this->getRecord();
        $schedule->loadMissing('product');
        $menuName = $schedule->product?->name ?? "#{$schedule->product_id}";

        ActivityLogger::log(
            'settings.menu_schedule_updated',
            "Mengubah jadwal menu berjangka {$menuName} ({$schedule->windowLabel()}, {$schedule->daysLabel()})",
            $schedule,
            $schedule->getChanges(),
        );
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
