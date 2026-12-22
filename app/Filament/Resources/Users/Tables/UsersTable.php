<?php

namespace App\Filament\Resources\Users\Tables;

use App\Filament\Support\EmployeePinSupport;
use App\Models\User;
use App\Services\DocumentService;
use App\Services\Sdm\UserAdministrationService as Svc;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\RecordActionsPosition;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use RuntimeException;

class UsersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label('Nama')->searchable()->sortable(),
                TextColumn::make('username')->label('Username')->searchable()->fontFamily('mono'),
                TextColumn::make('peran')
                    ->label('Peran')
                    ->state(function (User $record) {
                        // Array biasa (bukan Eloquent Collection): menggabungkan koleksi berisi string lewat
                        // ->merge() memanggil getKey() pada string dan error untuk akun yang punya peran
                        // panel SEKALIGUS peran outlet (mis. SPV Regional).
                        $company = $record->companyRoles->where('is_active', true)
                            ->map(fn ($r) => (Svc::COMPANY_ROLES[$r->role] ?? $r->role).' · '.$r->company->name)
                            ->values()->all();
                        $outlet = $record->outletRoles->where('is_active', true)
                            ->map(fn ($r) => (Svc::OUTLET_ROLES[$r->role] ?? $r->role).' · '.$r->outlet->name)
                            ->values()->all();

                        return array_merge($company, $outlet);
                    })
                    ->listWithLineBreaks()
                    ->bulleted()
                    ->wrap(),
                IconColumn::make('is_active')->label('Aktif')->boolean(),
                ImageColumn::make('face_photo')
                    ->label('Foto Wajah')
                    ->getStateUsing(fn (User $record) => $record->latestFaceEnrollment?->photo_path)
                    ->disk(fn (User $record) => $record->latestFaceEnrollment?->documents->first()?->disk ?? app(DocumentService::class)->defaultDisk())
                    ->visibility(fn (User $record) => $record->latestFaceEnrollment?->documents->first()?->visibility ?? 'private')
                    ->circular()
                    ->imageHeight(36)
                    ->placeholder('—'),
                IconColumn::make('has_face')->label('Wajah')->boolean()
                    ->state(fn ($record) => (bool) $record->has_face)
                    ->tooltip('Foto wajah terdaftar sebagai referensi absensi'),
                IconColumn::make('pegawai')->label('Pegawai')->boolean()
                    ->state(fn ($record) => (bool) $record->employee)
                    ->tooltip('Sudah punya data kepegawaian'),
                EmployeePinSupport::pinColumn(),
                TextColumn::make('last_login_at')->label('Login terakhir')
                    ->formatStateUsing(fn ($state) => $state ? Carbon::parse($state)->format('d M Y H:i') : '—'),
            ])
            ->defaultSort('name')
            ->filters([
                SelectFilter::make('is_active')->label('Status')->options(['1' => 'Aktif', '0' => 'Nonaktif']),
                SelectFilter::make('role')->label('Peran panel')
                    ->options(Svc::COMPANY_ROLES)
                    ->query(fn ($query, array $data) => filled($data['value'] ?? null)
                        ? $query->whereHas('companyRoles', fn ($q) => $q->where('role', $data['value'])->where('is_active', true))
                        : $query),
            ])
            ->recordActions([
                EditAction::make(),
                Action::make('toggleActive')
                    ->label(fn (User $record) => $record->is_active ? 'Nonaktifkan' : 'Aktifkan')
                    ->icon(fn (User $record) => $record->is_active ? Heroicon::OutlinedNoSymbol : Heroicon::OutlinedCheckCircle)
                    ->color(fn (User $record) => $record->is_active ? 'danger' : 'success')
                    ->requiresConfirmation()
                    ->modalHeading(fn (User $record) => ($record->is_active ? 'Nonaktifkan ' : 'Aktifkan ').$record->name.'?')
                    ->modalDescription(fn (User $record) => $record->is_active
                        ? 'Akun tidak bisa login lagi dan sesi yang sedang berjalan diakhiri pada permintaan berikutnya. Data dan riwayat tetap tersimpan.'
                        : 'Akun bisa login kembali dengan password yang berlaku.')
                    ->action(function (User $record, Svc $service) {
                        try {
                            $service->setActive($record, ! $record->is_active, Auth::user());
                        } catch (RuntimeException $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()->title('Status akun diperbarui.')->success()->send();
                    }),
                Action::make('resetPassword')
                    ->label('Reset password')
                    ->icon(Heroicon::OutlinedKey)
                    ->color('warning')
                    ->requiresConfirmation()
                    ->modalHeading(fn (User $record) => 'Reset password '.$record->name.'?')
                    ->modalDescription('Dibuat password sementara baru. Pengguna wajib menggantinya saat login berikutnya. Password lama tidak berlaku lagi.')
                    ->action(function (User $record, Svc $service) {
                        $password = $service->resetPassword($record, Auth::user());

                        Notification::make()
                            ->title('Password sementara untuk '.$record->username)
                            ->body($password.'  — catat sekarang, tidak ditampilkan lagi. Pengguna wajib menggantinya saat login.')
                            ->success()
                            ->persistent()
                            ->send();
                    }),
                Action::make('daftarWajah')
                    ->label('Daftar Wajah')
                    ->icon(Heroicon::OutlinedFaceSmile)
                    ->color('gray')
                    ->url(fn (User $record) => route('pos.dev.enroll-face', ['user_id' => $record->id, 'return' => '/admin/akun-pengguna'])),
                EmployeePinSupport::generatePinAction(
                    userResolver: fn (User $record): User => $record,
                    visibilityResolver: fn (User $record): bool => (bool) $record->is_active && ($record->employee?->status ?? 'aktif') === 'aktif',
                ),
            ], position: RecordActionsPosition::BeforeCells)
            ->recordActionsAlignment('start')
            ->toolbarActions([
                BulkActionGroup::make([
                    EmployeePinSupport::generateSelectedPinsBulkAction(fn (User $record): User => $record),
                ]),
            ])
            ->emptyStateIcon(Heroicon::OutlinedKey)
            ->emptyStateHeading('Belum ada akun')
            ->emptyStateDescription('Klik "Buat" untuk menambahkan akun login pertama.');
    }
}
