<?php

namespace App\Filament\Support;

use App\Services\ActivityLogger;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;

/**
 * Shared UI schema and rotation action for Outlet and Company shared login credentials.
 */
class SharedCredentialSupport
{
    public static function section(string $table, string $description, string $usernameHelper): Section
    {
        return Section::make('Kredensial Bersama (Shared Login)')
            ->description($description)
            ->columns(2)
            ->schema([
                TextInput::make('shared_username')
                    ->label('Username Bersama')
                    ->maxLength(100)
                    ->unique(table: $table, column: 'shared_username', ignoreRecord: true)
                    ->dehydrateStateUsing(fn (?string $state) => filled($state) ? trim($state) : null)
                    ->requiredWith('shared_password')
                    ->helperText($usernameHelper),
                TextInput::make('shared_password')
                    ->label('Password Bersama')
                    ->password()
                    ->revealable()
                    ->minLength(4)
                    ->maxLength(255)
                    ->dehydrated(fn (?string $state): bool => filled($state))
                    ->required(fn (?Model $record, Get $get): bool => filled($get('shared_username')) && ! $record?->shared_password)
                    ->helperText(fn (?Model $record): string => $record?->shared_password
                        ? 'Password sudah diatur. Kosongkan jika tidak ingin mengganti.'
                        : 'Wajib diisi jika username bersama diisi.'),
            ]);
    }

    /**
     * @param  callable(Model): string  $defaultUsernameResolver
     * @param  callable(Model): string  $labelResolver
     */
    public static function rotateAction(string $logPrefix, callable $defaultUsernameResolver, callable $labelResolver): Action
    {
        return Action::make('rotateSharedCredential')
            ->label('Generate Kredensial')
            ->icon(Heroicon::OutlinedKey)
            ->color('warning')
            ->visible(fn () => AdminPusatAccess::check())
            ->authorize(fn (): bool => AdminPusatAccess::check())
            ->requiresConfirmation()
            ->modalHeading(fn (Model $record) => 'Generate kredensial '.$labelResolver($record).'?')
            ->modalDescription('Membuat atau memutar password bersama baru. Username yang sudah ada dipertahankan, atau diisi otomatis jika masih kosong.')
            ->action(function (Model $record) use ($logPrefix, $defaultUsernameResolver, $labelResolver): void {
                $password = $record->rotateSharedCredential($defaultUsernameResolver($record));

                ActivityLogger::log(
                    "{$logPrefix}.shared_credential_rotated",
                    'Memutar kredensial bersama '.$labelResolver($record),
                    $record,
                    ['shared_username' => $record->shared_username]
                );

                Notification::make()
                    ->title('Kredensial bersama '.$labelResolver($record))
                    ->body("Username: {$record->shared_username} | Password: {$password} — catat sekarang, tidak ditampilkan lagi.")
                    ->success()
                    ->persistent()
                    ->send();
            });
    }
}
