<?php

namespace App\Filament\Pages\Auth;

use App\Models\FaceEnrollment;
use App\Services\ActivityLogger;
use Filament\Auth\Pages\EditProfile as BaseEditProfile;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Auth;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Halt;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use SensitiveParameter;

/**
 * Profil & ubah password (menu pengguna di pojok kanan atas). Memperluas
 * halaman profil bawaan Filament (rate limit, validasi password lama, dan
 * sinkron sesi sudah ditangani di sana).
 *
 * Bisa diubah sendiri: nama, nomor HP, email, password. TIDAK bisa: username
 * (identitas login), peran/PT, pendaftaran wajah — itu lewat Admin Pusat.
 */
class EditProfile extends BaseEditProfile
{
    private const ROLE_LABEL = [
        'admin_pusat' => 'Admin Pusat',
        'manajer_holding' => 'Manajer Holding',
        'owner' => 'Owner',
        'spv_regional' => 'SPV Regional',
        'spv_produksi' => 'SPV Produksi',
        'spv_packing' => 'SPV Packing',
        'spv_pengiriman' => 'SPV Pengiriman',
    ];

    public static function getLabel(): string
    {
        return 'Profil Saya';
    }

    public function getTitle(): string|Htmlable
    {
        return 'Profil Saya';
    }

    public function getSubheading(): string|Htmlable|null
    {
        return $this->getUser()->must_change_password
            ? 'Demi keamanan, Anda wajib mengganti password sebelum memakai aplikasi.'
            : null;
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $user = $this->getUser();

        $data['no_hp'] = $user->employee?->no_hp;
        $data['peran'] = $user->companyRoles()->where('is_active', true)->with('company')->get()
            ->map(fn ($r) => (self::ROLE_LABEL[$r->role] ?? $r->role).' — '.$r->company->name)
            ->implode(', ');
        $data['status_wajah'] = FaceEnrollment::where('user_id', $user->id)->exists()
            ? 'Sudah terdaftar'
            : 'Belum terdaftar — hubungi Admin Pusat untuk pendaftaran wajah';

        return $data;
    }

    protected function getEmailFormComponent(): Component
    {
        return TextInput::make('email')
            ->label('Email')
            ->email()
            ->maxLength(255)
            ->unique(ignoreRecord: true)
            ->live(debounce: 500);
    }

    protected function getPasswordFormComponent(): Component
    {
        return parent::getPasswordFormComponent()
            ->label('Password baru')
            ->validationAttribute('password baru')
            ->rule(fn () => function (string $attribute, mixed $value, \Closure $fail) {
                if ($value === 'Demo@2026') {
                    $fail('Password ini adalah password demo yang tampil di halaman publik. Pilih password lain.');
                }
            });
    }

    protected function getPasswordConfirmationFormComponent(): Component
    {
        return parent::getPasswordConfirmationFormComponent()
            ->label('Ulangi password baru')
            ->validationAttribute('ulangi password baru');
    }

    protected function getCurrentPasswordFormComponent(): Component
    {
        // Bawaan Filament juga mewajibkan password lama saat email berubah. Di sini email
        // bukan identitas login (username yang dipakai), jadi cukup saat password diganti.
        return parent::getCurrentPasswordFormComponent()
            ->label('Password saat ini')
            ->validationAttribute('password saat ini')
            ->visible(fn (\Filament\Schemas\Components\Utilities\Get $get): bool => filled($get('password')));
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Data diri')
                ->description('Username dan peran hanya bisa diubah Admin Pusat.')
                ->schema([
                    $this->getNameFormComponent(),
                    TextInput::make('username')->label('Username')->disabled()->dehydrated(false),
                    TextInput::make('peran')->label('Peran')->disabled()->dehydrated(false),
                    TextInput::make('no_hp')
                        ->label('Nomor HP')
                        // Nomor HP tersimpan di data pegawai — akun tanpa data pegawai tidak punya tempat menyimpannya.
                        ->visible(fn () => (bool) $this->getUser()->employee)
                        ->tel()
                        ->maxLength(20)
                        ->regex('/^[0-9+\-\s]{8,20}$/')
                        ->validationMessages(['regex' => 'Nomor HP hanya boleh berisi angka, spasi, + dan -.']),
                    $this->getEmailFormComponent(),
                ]),
            Section::make('Ubah password')
                ->description('Kosongkan jika tidak ingin mengganti password. Minimal 8 karakter.')
                ->schema([
                    $this->getPasswordFormComponent(),
                    $this->getPasswordConfirmationFormComponent(),
                    $this->getCurrentPasswordFormComponent(),
                ]),
            Section::make('Keamanan')
                ->schema([
                    TextInput::make('status_wajah')->label('Verifikasi wajah')->disabled()->dehydrated(false),
                ]),
        ]);
    }

    protected function handleRecordUpdate(Model $record, #[SensitiveParameter] array $data): Model
    {
        $passwordChanged = filled($data['password'] ?? null);

        if ($record->must_change_password && ! $passwordChanged) {
            Notification::make()->title('Anda wajib mengganti password terlebih dahulu.')->danger()->send();

            throw new Halt;
        }

        $phone = $data['no_hp'] ?? null;
        unset($data['no_hp']);

        $changed = collect(['name', 'email'])->filter(fn ($f) => array_key_exists($f, $data) && $data[$f] !== $record->getAttribute($f))->values()->all();
        $phoneChanged = $record->employee && $record->employee->no_hp !== $phone;

        $record->fill($data);

        if ($passwordChanged) {
            $record->forceFill(['must_change_password' => false, 'password_changed_at' => now()]);
        }

        $record->save();

        $record->employee?->update([
            'no_hp' => $phone,
            'email' => $record->email,
        ]);

        if ($changed || $phoneChanged) {
            ActivityLogger::log('profile.updated', 'Memperbarui data profil', $record, ['field' => array_merge($changed, $phoneChanged ? ['no_hp'] : [])], $record);
        }

        if ($passwordChanged) {
            ActivityLogger::log('profile.password_changed', 'Mengganti password', $record, [], $record);
        }

        return $record;
    }

    /** Akhiri sesi login di perangkat/browser lain (mis. laptop yang lupa logout). Sesi ini tetap aktif. */
    protected function getHeaderActions(): array
    {
        return [
            \Filament\Actions\Action::make('logoutOtherDevices')
                ->label('Keluar dari semua perangkat lain')
                ->icon(\Filament\Support\Icons\Heroicon::OutlinedArrowRightStartOnRectangle)
                ->color('gray')
                ->modalHeading('Keluar dari semua perangkat lain?')
                ->modalDescription('Semua sesi login Anda di perangkat atau browser lain akan diakhiri. Sesi di perangkat ini tetap aktif.')
                ->schema([
                    TextInput::make('password')
                        ->label('Password saat ini')
                        ->password()
                        ->required()
                        ->currentPassword(guard: Filament::getAuthGuard()),
                ])
                ->modalSubmitActionLabel('Keluarkan perangkat lain')
                ->action(function (array $data) {
                    Auth::guard(Filament::getAuthGuard())->logoutOtherDevices($data['password']);

                    ActivityLogger::log('profile.logout_others', 'Mengeluarkan semua sesi login di perangkat lain', $this->getUser());

                    Notification::make()->title('Sesi di perangkat lain sudah diakhiri.')->success()->send();
                }),
        ];
    }

    protected function getRedirectUrl(): ?string
    {
        // Setelah wajib-ganti-password selesai, arahkan ke dasbor.
        return $this->getUser()->wasChanged('must_change_password') ? filament()->getUrl() : null;
    }
}
