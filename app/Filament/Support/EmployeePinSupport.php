<?php

namespace App\Filament\Support;

use App\Models\User;
use App\Services\Sdm\EmployeePinService;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Checkbox;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use RuntimeException;

/**
 * Shared Filament UI helpers for daily attendance PIN visibility and generation
 * across Manajemen Pegawai (/admin/employees) and Akun Pengguna (/admin/akun-pengguna).
 */
class EmployeePinSupport
{
    public static function pinColumn(): TextColumn
    {
        return TextColumn::make('todayPin.pin')
            ->label('PIN Hari Ini')
            ->fontFamily('mono')
            ->badge()
            ->color(fn (?string $state): string => filled($state) ? 'success' : 'gray')
            ->placeholder('Belum dibuat')
            ->copyable()
            ->copyMessage('PIN disalin')
            ->tooltip(fn (Model $record): string => $record->todayPin?->generated_at
                ? 'Dibuat '.$record->todayPin->generated_at->format('d M Y H:i')
                : 'Belum ada PIN untuk hari ini');
    }

    /**
     * @param  callable(Model): ?User  $userResolver
     * @param  callable(Model): bool  $visibilityResolver
     */
    public static function generatePinAction(callable $userResolver, callable $visibilityResolver): Action
    {
        return Action::make('generatePin')
            ->label(fn (Model $record): string => $record->todayPin ? 'Putar PIN' : 'Generate PIN')
            ->icon(Heroicon::OutlinedShieldCheck)
            ->color(fn (Model $record): string => $record->todayPin ? 'warning' : 'primary')
            ->visible(fn (Model $record): bool => AdminPusatAccess::check() && $visibilityResolver($record))
            ->authorize(fn (Model $record): bool => AdminPusatAccess::check() && $visibilityResolver($record))
            ->requiresConfirmation()
            ->modalHeading(fn (Model $record): string => ($record->todayPin ? 'Putar PIN absensi ' : 'Generate PIN absensi ').($userResolver($record)?->name ?? 'Pengguna').'?')
            ->modalDescription(fn (Model $record): string => $record->todayPin
                ? 'PIN absensi hari ini akan diganti dengan PIN 6 digit baru. PIN lama tidak berlaku lagi.'
                : 'Membuat PIN absensi 6 digit baru yang berlaku untuk hari ini.')
            ->action(function (Model $record, EmployeePinService $pinService) use ($userResolver): void {
                $user = $userResolver($record);

                if (! $user) {
                    Notification::make()->title('Akun pengguna tidak ditemukan.')->danger()->send();

                    return;
                }

                try {
                    ['pin' => $pin] = $pinService->generateForUser($user, Auth::user(), 'manual');
                } catch (RuntimeException $e) {
                    Notification::make()->title($e->getMessage())->danger()->send();

                    return;
                }

                Notification::make()
                    ->title('PIN harian untuk '.$user->name)
                    ->body("PIN: {$pin} — berlaku hari ini dan dicatat di Log Aktivitas.")
                    ->success()
                    ->persistent()
                    ->send();
            });
    }

    /**
     * @param  callable(Model): ?User  $userResolver
     */
    public static function generateSelectedPinsBulkAction(callable $userResolver): BulkAction
    {
        return BulkAction::make('generateSelectedPins')
            ->label('Generate / Putar PIN')
            ->icon(Heroicon::OutlinedShieldCheck)
            ->color('warning')
            ->visible(fn (): bool => AdminPusatAccess::check())
            ->authorize(fn (): bool => AdminPusatAccess::check())
            ->requiresConfirmation()
            ->modalHeading('Generate / Putar PIN Terpilih?')
            ->modalDescription('Membuat PIN 6 digit baru untuk hari ini bagi seluruh akun/pegawai aktif yang dipilih.')
            ->action(function (Collection $records, EmployeePinService $pinService) use ($userResolver): void {
                $generated = 0;
                $skipped = 0;

                foreach ($records as $record) {
                    $user = $userResolver($record);

                    if (! $user) {
                        $skipped++;

                        continue;
                    }

                    try {
                        $pinService->generateForUser($user, Auth::user(), 'manual');
                        $generated++;
                    } catch (RuntimeException) {
                        $skipped++;
                    }
                }

                Notification::make()
                    ->title("PIN dibuat untuk {$generated} pengguna".($skipped > 0 ? " ({$skipped} dilewati karena nonaktif)" : '.'))
                    ->success()
                    ->send();
            });
    }

    public static function generateAllPinsHeaderAction(): Action
    {
        return Action::make('generateAllPins')
            ->label('Generate PIN Harian')
            ->icon(Heroicon::OutlinedShieldCheck)
            ->color('warning')
            ->visible(fn (): bool => AdminPusatAccess::check())
            ->authorize(fn (): bool => AdminPusatAccess::check())
            ->modalHeading('Generate PIN Absensi Hari Ini')
            ->modalDescription('Membuat PIN 6 digit untuk hari ini bagi seluruh pegawai dan akun outlet aktif. PIN yang dibuat dapat langsung dilihat pada kolom "PIN Hari Ini" dan dicatat di Log Aktivitas.')
            ->schema([
                Checkbox::make('overwrite')
                    ->label('Timpa PIN yang sudah dibuat hari ini (putar ulang semua)')
                    ->default(false),
            ])
            ->modalSubmitActionLabel('Generate PIN')
            ->action(function (array $data, EmployeePinService $pinService): void {
                $result = $pinService->generateDailyForAllActive(
                    actor: Auth::user(),
                    overwriteExisting: (bool) ($data['overwrite'] ?? false),
                    source: 'manual',
                );

                Notification::make()
                    ->title("PIN harian dibuat untuk {$result['generated']} pengguna")
                    ->body($result['skipped'] > 0 ? "{$result['skipped']} pengguna dilewati karena sudah memiliki PIN hari ini." : 'Seluruh pegawai dan akun outlet aktif kini memiliki PIN untuk hari ini.')
                    ->success()
                    ->send();
            });
    }
}
