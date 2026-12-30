<?php

namespace App\Filament\Resources\AttendanceLogs\Tables;

use App\Models\AttendanceLog;
use App\Models\Outlet;
use App\Services\ActivityLogger;
use App\Services\DocumentService;
use App\Services\Erp\ErpAttendanceSyncService;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\RecordActionsPosition;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

class AttendanceLogsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('verified_at', 'desc')
            ->persistFiltersInSession(false)
            ->columns([
                TextColumn::make('verified_at')
                    ->label('Waktu Check-In')
                    ->dateTime('d M Y H:i')
                    ->sortable(),
                TextColumn::make('checked_out_at')
                    ->label('Waktu Check-Out')
                    ->dateTime('d M Y H:i')
                    ->placeholder('Belum check-out')
                    ->sortable(),
                TextColumn::make('user.name')
                    ->label('Nama')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('lokasi')
                    ->label('Outlet / Unit')
                    ->state(fn (AttendanceLog $record) => $record->outlet?->name ?? $record->company?->name ?? '—'),
                ImageColumn::make('photo_path')
                    ->label('Foto Check-In')
                    ->disk(fn (AttendanceLog $record) => $record->documents->firstWhere('path', $record->photo_path)?->disk ?? app(DocumentService::class)->defaultDisk())
                    ->visibility(fn (AttendanceLog $record) => $record->documents->firstWhere('path', $record->photo_path)?->visibility ?? 'private')
                    ->imageHeight(56)
                    ->square(),
                ImageColumn::make('checkout_photo_path')
                    ->label('Foto Check-Out')
                    ->disk(fn (AttendanceLog $record) => $record->documents->firstWhere('path', $record->checkout_photo_path)?->disk ?? app(DocumentService::class)->defaultDisk())
                    ->visibility(fn (AttendanceLog $record) => $record->documents->firstWhere('path', $record->checkout_photo_path)?->visibility ?? 'private')
                    ->imageHeight(56)
                    ->square()
                    ->placeholder('—')
                    ->toggleable(),
                ImageColumn::make('reference_photo')
                    ->label('Foto Daftar Wajah')
                    ->getStateUsing(fn (AttendanceLog $record) => $record->user?->latestFaceEnrollment?->photo_path)
                    ->disk(fn (AttendanceLog $record) => $record->user?->latestFaceEnrollment?->documents->first()?->disk ?? app(DocumentService::class)->defaultDisk())
                    ->visibility(fn (AttendanceLog $record) => $record->user?->latestFaceEnrollment?->documents->first()?->visibility ?? 'private')
                    ->imageHeight(56)
                    ->square()
                    ->placeholder('—'),
                TextColumn::make('verification_status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => AttendanceLog::STATUS_LABELS[$state] ?? $state)
                    ->color(fn (string $state) => AttendanceLog::STATUS_COLORS[$state] ?? 'gray'),
                TextColumn::make('verifier.name')
                    ->label('Diperiksa Oleh')
                    ->placeholder('—')
                    ->toggleable(),
            ])
            ->filters([
                Filter::make('hari_ini')
                    ->label('Hari ini')
                    ->toggle()
                    ->query(fn ($query) => $query->whereDate('verified_at', today())),
                SelectFilter::make('outlet_id')
                    ->label('Outlet')
                    ->options(fn () => Outlet::orderBy('name')->pluck('name', 'id')),
                SelectFilter::make('verification_status')
                    ->label('Status')
                    ->options(AttendanceLog::STATUS_LABELS),
                TernaryFilter::make('checked_out')
                    ->label('Status Check-Out')
                    ->placeholder('Semua')
                    ->trueLabel('Sudah Check-Out')
                    ->falseLabel('Belum Check-Out')
                    ->queries(
                        true: fn ($query) => $query->whereNotNull('checked_out_at'),
                        false: fn ($query) => $query->whereNull('checked_out_at'),
                    ),
                Filter::make('tanggal')
                    ->label('Tanggal')
                    ->schema([
                        DatePicker::make('from')->label('Dari')->native(false),
                        DatePicker::make('until')->label('Sampai')->native(false),
                    ])
                    ->query(fn ($query, array $data) => $query
                        ->when($data['from'] ?? null, fn ($q, $d) => $q->whereDate('verified_at', '>=', $d))
                        ->when($data['until'] ?? null, fn ($q, $d) => $q->whereDate('verified_at', '<=', $d))),
            ])
            ->recordActions([
                ViewAction::make()->label('Periksa'),
                Action::make('recordCheckout')
                    ->label(fn (AttendanceLog $record): string => $record->checked_out_at ? 'Ubah Check-Out' : 'Catat Check-Out')
                    ->icon(Heroicon::OutlinedArrowRightStartOnRectangle)
                    ->color('info')
                    ->modalHeading(fn (AttendanceLog $record): string => 'Catat Check-Out — '.$record->user?->name)
                    ->schema([
                        DateTimePicker::make('checked_out_at')
                            ->label('Waktu Check-Out')
                            ->required()
                            ->seconds(false)
                            ->native(false)
                            ->minDate(fn (AttendanceLog $record) => $record->verified_at)
                            ->default(fn (AttendanceLog $record) => $record->checked_out_at ?? now()),
                    ])
                    ->action(function (AttendanceLog $record, array $data): void {
                        $checkoutAt = Carbon::parse($data['checked_out_at']);

                        if ($checkoutAt->lt($record->verified_at)) {
                            Notification::make()
                                ->title('Waktu check-out tidak boleh lebih awal dari waktu check-in.')
                                ->danger()
                                ->send();

                            return;
                        }

                        $record->update(['checked_out_at' => $checkoutAt]);
                        app(ErpAttendanceSyncService::class)->queueLog($record);

                        ActivityLogger::log(
                            'attendance.checkout_admin',
                            'Mencatat waktu check-out '.$record->user?->name.' menjadi '.$checkoutAt->format('d M Y H:i'),
                            $record,
                            ['checked_out_at' => $checkoutAt->toIso8601String()],
                        );
                        Notification::make()->title('Waktu check-out berhasil diperbarui.')->success()->send();
                    }),
                Action::make('approve')
                    ->label('Sesuai')
                    ->icon(Heroicon::OutlinedCheckCircle)
                    ->color('success')
                    ->visible(fn (AttendanceLog $record) => $record->verification_status !== 'sesuai')
                    ->action(function (AttendanceLog $record): void {
                        $record->update([
                            'verification_status' => 'sesuai',
                            'verified_by' => Auth::id(),
                            'reviewed_at' => now(),
                            'review_note' => null,
                        ]);
                        app(ErpAttendanceSyncService::class)->queueLog($record);

                        ActivityLogger::log('attendance.verified', 'Memverifikasi absensi sesuai untuk '.$record->user?->name, $record);
                        Notification::make()->title('Absensi ditandai sesuai.')->success()->send();
                    }),
                Action::make('flag')
                    ->label('Tidak Sesuai')
                    ->icon(Heroicon::OutlinedXCircle)
                    ->color('danger')
                    ->visible(fn (AttendanceLog $record) => $record->verification_status !== 'tidak_sesuai')
                    ->modalHeading(fn (AttendanceLog $record) => 'Tandai Tidak Sesuai — '.$record->user?->name)
                    ->schema([
                        Textarea::make('review_note')
                            ->label('Alasan / Catatan')
                            ->required()
                            ->maxLength(500)
                            ->rows(3),
                    ])
                    ->action(function (AttendanceLog $record, array $data): void {
                        $record->update([
                            'verification_status' => 'tidak_sesuai',
                            'verified_by' => Auth::id(),
                            'reviewed_at' => now(),
                            'review_note' => $data['review_note'],
                        ]);
                        app(ErpAttendanceSyncService::class)->queueLog($record);

                        ActivityLogger::log('attendance.flagged', 'Menandai absensi tidak sesuai untuk '.$record->user?->name, $record, ['note' => $data['review_note']]);
                        Notification::make()->title('Absensi ditandai tidak sesuai.')->warning()->send();
                    }),
            ], position: RecordActionsPosition::BeforeCells)
            ->recordActionsAlignment('start')
            ->toolbarActions([
                BulkAction::make('approveSelected')
                    ->label('Tandai Sesuai')
                    ->icon(Heroicon::OutlinedCheckCircle)
                    ->color('success')
                    ->requiresConfirmation()
                    ->action(function (Collection $records): void {
                        $records->each(function (AttendanceLog $record): void {
                            $record->update([
                                'verification_status' => 'sesuai',
                                'verified_by' => Auth::id(),
                                'reviewed_at' => now(),
                                'review_note' => null,
                            ]);
                            app(ErpAttendanceSyncService::class)->queueLog($record);
                        });

                        Notification::make()->title($records->count().' absensi ditandai sesuai.')->success()->send();
                    }),
            ])
            ->emptyStateIcon(Heroicon::OutlinedCamera)
            ->emptyStateHeading('Belum ada catatan absensi')
            ->emptyStateDescription('Foto check-in dari kasir outlet maupun staf akan muncul di sini untuk diperiksa.');
    }
}
