<?php

namespace App\Filament\Resources\ReceivingClaims\Tables;

use App\Filament\Resources\DeliveryInvoices\DeliveryInvoiceResource;
use App\Models\ReceivingClaim;
use App\Services\Pos\DeliveryInvoiceService;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use RuntimeException;

class ReceivingClaimsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['deliveryInvoice.outlet', 'deliveryInvoice.items.ingredient', 'company', 'settledBy']))
            ->columns([
                TextColumn::make('deliveryInvoice.invoice_no')
                    ->label('Invoice')
                    ->searchable()
                    ->url(fn (ReceivingClaim $record) => \App\Filament\Support\AdminPusatAccess::check() ? DeliveryInvoiceResource::getUrl('view', ['record' => $record->delivery_invoice_id]) : null)
                    ->weight('bold'),
                TextColumn::make('deliveryInvoice.outlet.name')->label('Outlet')->searchable(),
                TextColumn::make('amount')
                    ->label('Nilai')
                    ->formatStateUsing(fn ($state) => \App\Filament\Support\Idr::format($state))
                    ->alignEnd()
                    ->sortable(),
                TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => ReceivingClaim::STATUS_LABELS[$state] ?? $state)
                    ->color(fn (string $state) => ReceivingClaim::STATUS_COLORS[$state] ?? 'gray'),
                TextColumn::make('kekurangan')
                    ->label('Barang kurang')
                    ->state(fn (ReceivingClaim $record) => $record->deliveryInvoice->varianceItems()
                        ->filter(fn ($i) => $i->variance() < 0)
                        ->map(fn ($i) => $i->ingredient->name.' '.rtrim(rtrim(number_format(abs($i->variance()), 4, ',', '.'), '0'), ',').' '.$i->ingredient->unit)
                        ->all())
                    ->listWithLineBreaks()
                    ->limitList(2)
                    ->expandableLimitedList(),
                TextColumn::make('responsible')
                    ->label('Penanggung')
                    ->formatStateUsing(fn ($state) => DeliveryInvoiceService::RESPONSIBLE[$state] ?? $state)
                    ->description(fn (ReceivingClaim $record) => $record->status === 'ditanggung_outlet' ? 'Tidak ditagihkan' : 'Ditagih ke '.($record->company?->name ?? '—')),
                TextColumn::make('created_at')->label('Ditagihkan')->dateTime('d M Y H:i')->sortable(),
                TextColumn::make('settled_at')
                    ->label('Diselesaikan')
                    ->dateTime('d M Y H:i')
                    ->placeholder('—')
                    ->description(fn (ReceivingClaim $record) => $record->settledBy?->name)
                    ->toggleable(),
                TextColumn::make('settle_note')->label('Catatan')->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort(fn ($query) => $query->orderByRaw("status = 'ditagihkan' desc")->orderByDesc('created_at'))
            ->filters([
                SelectFilter::make('status')->options(ReceivingClaim::STATUS_LABELS),
                SelectFilter::make('responsible')->label('Penanggung')->options(DeliveryInvoiceService::RESPONSIBLE),
            ])
            ->emptyStateIcon(Heroicon::OutlinedReceiptPercent)
            ->emptyStateHeading('Belum ada tagihan selisih')
            ->emptyStateDescription('Tagihan muncul saat Admin Pusat memvalidasi penerimaan yang ada barang kurang dan menetapkan penanggungnya.')
            ->recordActions([
                Action::make('detail')
                    ->label('Lihat Bukti')
                    ->icon(Heroicon::OutlinedEye)
                    ->color('gray')
                    ->modalHeading(fn (ReceivingClaim $record) => 'Tagihan '.($record->deliveryInvoice?->invoice_no ?? '#'.$record->id))
                    ->modalDescription(fn (ReceivingClaim $record) => \App\Filament\Support\Idr::format($record->amount).' — '.(ReceivingClaim::STATUS_LABELS[$record->status] ?? $record->status).'. Bukti kondisi paket saat diserahkan dan barang kurang di bawah ini.')
                    ->modalContent(fn (ReceivingClaim $record) => view('filament.partials.claim-detail', ['claim' => $record]))
                    ->modalWidth('3xl')
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Tutup'),
                Action::make('settle')
                    ->label('Tandai Diselesaikan')
                    ->icon(Heroicon::OutlinedCheckCircle)
                    ->color('success')
                    ->visible(fn (ReceivingClaim $record) => $record->status === 'ditagihkan' && \App\Filament\Support\AdminPusatAccess::check())
                    ->modalHeading(fn (ReceivingClaim $record) => 'Selesaikan tagihan '.\App\Filament\Support\Idr::format($record->amount))
                    ->modalDescription(fn (ReceivingClaim $record) => 'Tandai bahwa '.($record->company?->name ?? 'PT penanggung').' sudah membayar / memotong nilai kekurangan ini.')
                    ->modalSubmitActionLabel('Ya, Selesaikan')
                    ->modalCancelActionLabel('Batal')
                    ->schema([
                        Textarea::make('note')->label('Catatan (mis. nomor bukti pembayaran / potongan)')->maxLength(255)->rows(2),
                    ])
                    ->action(function (array $data, ReceivingClaim $record, DeliveryInvoiceService $service) {
                        try {
                            $service->settleClaim($record, Auth::user(), $data['note'] ?? null);
                        } catch (RuntimeException $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()->title('Tagihan ditandai diselesaikan.')->success()->send();
                    }),
            ], position: \Filament\Tables\Enums\RecordActionsPosition::BeforeCells);
    }
}
