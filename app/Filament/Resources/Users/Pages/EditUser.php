<?php

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Resources\Users\UserResource;
use App\Services\Sdm\UserAdministrationService;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use RuntimeException;

class EditUser extends EditRecord
{
    protected static string $resource = UserResource::class;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $user = $this->getRecord();

        $data['company_roles'] = $user->companyRoles()->where('is_active', true)->get()
            ->map(fn ($r) => ['role' => $r->role, 'company_id' => $r->company_id])->all();
        $data['outlet_roles'] = $user->outletRoles()->where('is_active', true)->get()
            ->map(fn ($r) => ['role' => $r->role, 'outlet_id' => $r->outlet_id, 'shift' => $r->shift])->all();

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        try {
            return app(UserAdministrationService::class)->update($record, $data, Auth::user());
        } catch (RuntimeException $e) {
            Notification::make()->title($e->getMessage())->danger()->send();

            throw new Halt;
        }
    }

    protected function getRedirectUrl(): ?string
    {
        return static::getResource()::getUrl('index');
    }
}
