<?php

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Resources\Users\UserResource;
use App\Services\Sdm\UserAdministrationService;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use RuntimeException;

class CreateUser extends CreateRecord
{
    protected static string $resource = UserResource::class;

    protected static bool $canCreateAnother = false;

    private string $temporaryPassword = '';

    protected function handleRecordCreation(array $data): Model
    {
        try {
            [$user, $this->temporaryPassword] = app(UserAdministrationService::class)->create($data, Auth::user());
        } catch (RuntimeException $e) {
            Notification::make()->title($e->getMessage())->danger()->send();

            throw new Halt;
        }

        return $user;
    }

    /** Password sementara hanya ditampilkan di sini, satu kali — tetap tampil sampai ditutup. */
    protected function getCreatedNotification(): ?Notification
    {
        return Notification::make()
            ->title('Akun '.$this->record->username.' dibuat')
            ->body('Password sementara: '.$this->temporaryPassword.'  — catat sekarang, tidak ditampilkan lagi. Pengguna wajib menggantinya saat login pertama. Lengkapi data gaji dan kepegawaian di menu Manajemen Pegawai.')
            ->success()
            ->persistent();
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('index');
    }
}
