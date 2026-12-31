<?php

namespace App\Filament\Resources\CashHandovers\Tables;

use App\Filament\Resources\CashHandovers\CashHandoverResource;
use App\Filament\Support\AdminPusatAccess;
use App\Filament\Support\FileUploadCopy;
use App\Filament\Support\Idr;
use App\Models\CashHandover;
use App\Services\DocumentService;
use App\Services\Dsh\TaskInboxService;
use App\Services\Kas\CashHandoverService;
use App\Support\QcPhotos;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\RecordActionsPosition;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use RuntimeException;

class CashHandoversTable
{
    private const STATUS_LABELS = ['diambil' => 'Diambil', 'disetor' => 'Disetor', 'lunas' => 'Lunas'];

    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['outlet', 'spv'])->withCount('shifts'))
            ->columns([
                TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => self::STATUS_LABELS[$state] ?? $state)
                    ->color(fn (string $state) => match ($state) {
                        'lunas' => 'success',
                        'disetor' => 'warning',
                        default => 'gray',
                    })
                    ->description(fn (CashHandover $record) => $record->status === 'disetor' && $record->deposited_at
                        ? 'menunggu konfirmasi '.TaskInboxService::ageLabel($record->deposited_at)
                        : null),
                TextColumn::make('outlet.name')
                    ->label('Outlet')
                    ->searchable()
                    ->sortable()
                    ->weight('semibold')
                    ->description(fn (CashHandover $record) => $record->spv
                        ? 'SPV '.$record->spv->name.' · '.$record->shifts_count.' shift'
                        : $record->shifts_count.' shift'),
                TextColumn::make('total_kas_fisik')
                    ->label('Diambil')
                    ->formatStateUsing(fn ($state) => Idr::format($state))
                    ->alignEnd()
                    ->sortable(),
                TextColumn::make('received_amount')
                    ->label('Diterima')
                    ->formatStateUsing(fn ($state) => Idr::format($state))
                    ->placeholder('—')
                    ->alignEnd()
                    ->description(fn (CashHandover $record) => ($v = $record->variance()) !== null && $v != 0 ? 'selisih '.Idr::format($v) : null)
                    ->color(fn (CashHandover $record) => ($record->variance() ?? 0) != 0 ? 'danger' : null),
                TextColumn::make('deposited_at')
                    ->label('Disetor')
                    ->dateTime('d M Y H:i')
                    ->placeholder('—')
                    ->visibleFrom('lg'),
                TextColumn::make('confirmed_at')
                    ->label('Dikonfirmasi')
                    ->dateTime('d M Y H:i')
                    ->placeholder('—')
                    ->visibleFrom('xl'),
            ])
            // Yang menunggu konfirmasi lunas (disetor, terlama dulu) di atas, lalu diambil, lalu lunas (terbaru dulu).
            ->defaultSort(fn ($query) => $query
                ->orderByRaw("case cash_handovers.status when 'disetor' then 1 when 'diambil' then 2 else 3 end")
                ->orderByRaw("case when cash_handovers.status = 'disetor' then cash_handovers.deposited_at end asc")
                ->orderByDesc('cash_handovers.id'))
            ->recordUrl(fn ($record) => CashHandoverResource::getUrl('view', ['record' => $record]))
            ->persistFiltersInSession(false)
            ->filters([
                Filter::make('perlu_tindakan')
                    ->label('Perlu tindakan saya (menunggu konfirmasi lunas)')
                    ->toggle()
                    ->query(fn ($query) => $query->where('cash_handovers.status', 'disetor')),
                SelectFilter::make('status')->options(self::STATUS_LABELS),
                SelectFilter::make('outlet_id')->label('Outlet')->relationship('outlet', 'name'),
            ])
            ->emptyStateIcon(Heroicon::OutlinedBanknotes)
            ->emptyStateHeading('Belum ada setoran kas')
            ->emptyStateDescription('Setoran kas dari shift yang ditutup di outlet akan muncul di sini.')
            ->recordActions([
                ViewAction::make()->iconButton(),
                self::confirmAction(),
            ], position: RecordActionsPosition::BeforeCells)
            ->recordActionsAlignment('start');
    }

    public static function confirmAction(): Action
    {
        return Action::make('confirmLunas')
            ->label('Konfirmasi Lunas')
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('success')
            ->authorize(fn (): bool => AdminPusatAccess::check())
            ->visible(fn ($record) => $record->status === 'disetor')
            ->modalHeading(fn ($record) => 'Konfirmasi setoran '.$record->outlet?->name.' lunas')
            ->modalDescription(fn ($record) => 'Jumlah setoran: '.Idr::format($record->total_kas_fisik)
                .($record->expected_amount !== null ? ' (menurut sistem '.Idr::format($record->expected_amount).')' : '')
                .($record->taken_note ? '. Catatan: '.$record->taken_note : '')
                .'. Isi jumlah yang benar-benar diterima. Bila berbeda, catatan alasan wajib diisi dan selisih tercatat.')
            ->modalSubmitActionLabel('Ya, Konfirmasi Lunas')
            ->modalCancelActionLabel('Batal')
            ->schema(fn ($record) => [
                TextInput::make('received')
                    ->label('Jumlah diterima (Rp)')
                    ->numeric()
                    ->minValue(0)
                    ->default((float) $record->total_kas_fisik)
                    ->live(onBlur: true)
                    ->required()
                    ->helperText(fn (Get $get) => ($d = round((float) ($get('received') ?? 0) - (float) $record->total_kas_fisik, 2)) == 0
                        ? 'Sesuai dengan jumlah diambil.'
                        : 'Selisih '.Idr::format($d).($d < 0 ? ' (kurang)' : ' (lebih)').' — catatan wajib diisi.'),
                Textarea::make('note')
                    ->label('Catatan (wajib bila jumlah berbeda)')
                    ->maxLength(500)
                    ->rows(2)
                    ->required(fn (Get $get) => abs((float) ($get('received') ?? 0) - (float) $record->total_kas_fisik) > 0.5),
                FileUpload::make('proof')
                    ->label('Foto bukti setor / mutasi bank (opsional)')
                    ->placeholder(FileUploadCopy::placeholder('foto bukti setor / mutasi bank'))
                    ->image()
                    ->maxSize(5120)
                    ->disk(QcPhotos::DISK)
                    ->directory('setoran')
                    ->visibility('private')
                    ->imageResizeMode('contain')
                    ->imageResizeTargetWidth((string) QcPhotos::MAX_SIDE)
                    ->imageResizeTargetHeight((string) QcPhotos::MAX_SIDE)
                    ->imageResizeUpscale(false),
            ])
            ->action(function (array $data, $record, CashHandoverService $service, DocumentService $documents) {
                $doc = ! empty($data['proof'])
                    ? $documents->registerExisting(
                        path: $data['proof'],
                        disk: QcPhotos::DISK,
                        visibility: 'private',
                        documentable: $record,
                        uploadedBy: Auth::user(),
                        collection: 'setoran',
                        compressImage: true,
                    )
                    : null;

                try {
                    $service->confirmLunas($record, Auth::user(), (float) $data['received'], $data['note'] ?? null, $doc?->path);
                } catch (RuntimeException $e) {
                    $documents->delete($doc);
                    Notification::make()->title($e->getMessage())->danger()->send();

                    return;
                }

                Notification::make()->title('Setoran dikonfirmasi lunas.')->success()->send();
            });
    }
}
