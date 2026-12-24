<?php

namespace App\Filament\Resources\MenuSchedules\Pages;

use App\Filament\Resources\MenuSchedules\MenuScheduleResource;
use App\Services\ActivityLogger;
use Filament\Resources\Pages\CreateRecord;

class CreateMenuSchedule extends CreateRecord
{
    protected static string $resource = MenuScheduleResource::class;

    protected function afterCreate(): void
    {
        $schedule = $this->getRecord();
        $schedule->loadMissing('product');
        $menuName = $schedule->product?->name ?? "#{$schedule->product_id}";

        ActivityLogger::log(
            'settings.menu_schedule_created',
            "Menambah jadwal menu berjangka {$menuName} ({$schedule->windowLabel()}, {$schedule->daysLabel()})",
            $schedule,
        );
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
