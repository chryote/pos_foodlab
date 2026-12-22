<?php

namespace App\Filament\Resources\Employees\Pages;

use App\Filament\Resources\Employees\EmployeeResource;
use App\Filament\Support\EmployeePinSupport;
use App\Models\Employee;
use App\Models\User;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewEmployee extends ViewRecord
{
    protected static string $resource = EmployeeResource::class;

    protected function getHeaderActions(): array
    {
        return [
            EmployeePinSupport::generatePinAction(
                userResolver: fn (Employee $record): ?User => $record->user,
                visibilityResolver: fn (Employee $record): bool => $record->status === 'aktif' && (bool) $record->user?->is_active,
            ),
            EditAction::make(),
        ];
    }
}
