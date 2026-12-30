<?php

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Resources\Users\UserResource;
use App\Models\Outlet;
use App\Models\User;
use App\Models\UserOutletRole;
use App\Services\ActivityLogger;
use App\Services\Sdm\UserAdministrationService;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class ListUsers extends ListRecords
{
    protected static string $resource = UserResource::class;

    /**
     * @var array<int, string|int|null>
     */
    public array $selectedOutlets = [];

    /**
     * @var array<int, string|int|null>
     */
    public array $selectedShifts = [];

    /**
     * @var Collection<int, Outlet>|null
     */
    private ?Collection $cachedOutlets = null;

    protected function getHeaderActions(): array
    {
        return [];
    }

    /**
     * @return Collection<int, Outlet>
     */
    public function getOutletsById(): Collection
    {
        if ($this->cachedOutlets === null) {
            $this->cachedOutlets = Outlet::query()
                ->where('is_active', true)
                ->orderBy('name')
                ->get()
                ->keyBy('id');
        }

        return $this->cachedOutlets;
    }

    /**
     * @return array<int, string>
     */
    public function getOutletOptions(): array
    {
        return $this->getOutletsById()
            ->mapWithKeys(fn (Outlet $outlet): array => [$outlet->id => $outlet->name])
            ->all();
    }

    public function getSelectedOutletId(User $record): ?int
    {
        if (array_key_exists($record->id, $this->selectedOutlets)) {
            $raw = $this->selectedOutlets[$record->id];
            $parsed = is_numeric($raw) ? (int) $raw : 0;

            return $parsed > 0 ? $parsed : null;
        }

        $assignedId = $record->outletRoles->firstWhere('is_active', true)?->outlet_id;
        if ($assignedId) {
            $this->selectedOutlets[$record->id] = (string) $assignedId;

            return (int) $assignedId;
        }

        return null;
    }

    /**
     * @return array<int, string>
     */
    public function getShiftOptions(): array
    {
        return UserAdministrationService::OUTLET_SHIFTS;
    }

    public function getSelectedShift(User $record): ?int
    {
        if (array_key_exists($record->id, $this->selectedShifts)) {
            $raw = $this->selectedShifts[$record->id];
            $parsed = is_numeric($raw) ? (int) $raw : 0;

            return isset(UserAdministrationService::OUTLET_SHIFTS[$parsed]) ? $parsed : null;
        }

        $assignedShift = $record->outletRoles->firstWhere('is_active', true)?->shift;
        if ($assignedShift !== null && isset(UserAdministrationService::OUTLET_SHIFTS[(int) $assignedShift])) {
            $this->selectedShifts[$record->id] = (string) $assignedShift;

            return (int) $assignedShift;
        }

        return null;
    }

    public function getSelectedOutlet(User $record): ?Outlet
    {
        $outletId = $this->getSelectedOutletId($record);

        return $outletId ? $this->getOutletsById()->get($outletId) : null;
    }

    public function saveOutletAssignment(User $record): void
    {
        $outletId = $this->getSelectedOutletId($record);
        $shift = $this->getSelectedShift($record);

        if (! $outletId) {
            Notification::make()
                ->title('Pilih outlet terlebih dahulu.')
                ->danger()
                ->send();

            return;
        }

        if (array_key_exists($record->id, $this->selectedShifts)
            && $this->selectedShifts[$record->id] !== ''
            && $this->selectedShifts[$record->id] !== null
            && $shift === null) {
            Notification::make()
                ->title('Shift yang dipilih tidak valid.')
                ->danger()
                ->send();

            return;
        }

        $outlet = Outlet::whereKey($outletId)->where('is_active', true)->first();

        if (! $outlet) {
            Notification::make()
                ->title('Outlet tidak ditemukan atau tidak aktif.')
                ->danger()
                ->send();

            return;
        }

        DB::transaction(function () use ($record, $outlet, $shift): void {
            $existingRole = $record->outletRoles()
                ->whereIn('role', ['kasir', 'barista'])
                ->orderByDesc('is_active')
                ->orderBy('id')
                ->first();

            $role = $existingRole?->role ?? 'kasir';

            UserOutletRole::query()
                ->where('user_id', $record->id)
                ->whereIn('role', ['kasir', 'barista'])
                ->where('outlet_id', '!=', $outlet->id)
                ->delete();

            UserOutletRole::query()->updateOrCreate(
                [
                    'user_id' => $record->id,
                    'outlet_id' => $outlet->id,
                    'role' => $role,
                ],
                [
                    'shift' => $shift,
                    'is_active' => true,
                ]
            );
        });

        $this->selectedOutlets[$record->id] = (string) $outlet->id;
        $this->selectedShifts[$record->id] = $shift !== null ? (string) $shift : '';

        ActivityLogger::log(
            'user.outlet_assigned',
            "Menetapkan {$record->name} ke outlet {$outlet->name}".($shift ? " (Shift {$shift})" : ''),
            $record,
            ['outlet_id' => $outlet->id, 'outlet_name' => $outlet->name, 'shift' => $shift],
            Auth::user(),
        );

        Notification::make()
            ->title("Outlet {$outlet->name}".($shift ? " (Shift {$shift})" : '')." berhasil disimpan untuk {$record->name}.")
            ->success()
            ->send();
    }
}
