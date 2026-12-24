<?php

namespace App\Filament\Resources\Coupons\Tables;

use App\Filament\Support\CompanyRoleAccess;
use App\Models\Coupon;
use App\Models\Outlet;
use App\Services\Pos\CouponService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\RecordActionsPosition;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use RuntimeException;

class CouponsTable
{
    public const DISPLAY_STATUSES = ['aktif' => 'Aktif', 'terpakai' => 'Terpakai', 'kedaluwarsa' => 'Kedaluwarsa', 'dibatalkan' => 'Dibatalkan'];

    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with([
                'outlet',
                'creator',
                'order',
                'orders' => fn ($q) => $q->select(['id', 'coupon_id', 'invoice_no'])->where('status', '!=', 'dibatalkan'),
                'usedOutlet',
            ])
                // Yang masih bisa dipakai di atas (kedaluwarsa paling dekat dulu), lalu terpakai/batal terbaru.
                ->orderByRaw("CASE WHEN status = 'aktif' AND expires_on >= CURDATE() THEN 0 ELSE 1 END")
                ->orderByRaw("CASE WHEN status = 'aktif' AND expires_on >= CURDATE() THEN expires_on END ASC")
                ->orderByDesc('id'))
            ->persistFiltersInSession(false)
            ->columns([
                TextColumn::make('code')->label('Kode')->formatStateUsing(fn ($state, $record) => $record->displayCode())->copyable()->copyableState(fn ($record) => $record->displayCode())->searchable()->weight('bold'),
                TextColumn::make('usage')->label('Kuota pakai')->state(fn (Coupon $record): string => $record->displayUsage()),
                TextColumn::make('max_items')->label('Maks. menu')->formatStateUsing(fn ($state): ?string => $state !== null ? $state.' menu' : null)->placeholder('Tanpa batas'),
                TextColumn::make('status')->label('Status')->badge()
                    ->state(fn ($record) => $record->displayStatus())
                    ->formatStateUsing(fn ($state) => self::DISPLAY_STATUSES[$state] ?? $state)
                    ->color(fn ($state) => match ($state) {
                        'aktif' => 'success', 'terpakai' => 'gray', 'kedaluwarsa' => 'warning', default => 'danger'
                    }),
                TextColumn::make('expires_on')->label('Berlaku s.d.')->date('d M Y'),
                TextColumn::make('outlet.name')->label('Outlet')->placeholder('Semua outlet'),
                TextColumn::make('note')->label('Catatan')->limit(40)->placeholder('—')->tooltip(fn ($record) => $record->note),
                TextColumn::make('used_at')->label('Terakhir dipakai')->dateTime('d M Y H:i')->placeholder('—'),
                TextColumn::make('usedOutlet.name')->label('Dipakai di')->placeholder('—'),
                TextColumn::make('invoices')
                    ->label('Invoice')
                    ->state(function (Coupon $record): ?string {
                        $invoices = $record->orders->pluck('invoice_no')->filter()->values();
                        if ($invoices->isEmpty() && $record->order?->invoice_no) {
                            return $record->order->invoice_no;
                        }

                        return $invoices->isNotEmpty() ? $invoices->implode(', ') : null;
                    })
                    ->limit(30)
                    ->tooltip(fn (Coupon $record): ?string => $record->orders->pluck('invoice_no')->filter()->implode(', ') ?: $record->order?->invoice_no)
                    ->placeholder('—'),
                TextColumn::make('creator.name')->label('Dibuat oleh')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')->label('Dibuat')->dateTime('d M Y H:i')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Filter::make('masih_berlaku')->label('Masih bisa dipakai')
                    ->query(fn ($query) => $query
                        ->where('status', 'aktif')
                        ->whereDate('expires_on', '>=', today())
                        ->where(fn ($q) => $q->whereNull('usage_limit')->orWhereColumn('used_count', '<', 'usage_limit')))
                    ->default(),
                SelectFilter::make('status')->label('Status')->options(self::DISPLAY_STATUSES)
                    ->query(fn ($query, array $data) => match ($data['value'] ?? null) {
                        'kedaluwarsa' => $query->where('status', 'aktif')->whereDate('expires_on', '<', today()),
                        'aktif' => $query->where('status', 'aktif')->whereDate('expires_on', '>=', today()),
                        null, '' => $query,
                        default => $query->where('status', $data['value']),
                    }),
                SelectFilter::make('outlet_id')->label('Outlet')->options(fn () => Outlet::orderBy('name')->pluck('name', 'id')),
            ])
            ->recordActions([
                Action::make('cancel')
                    ->label('Batalkan')
                    ->icon(Heroicon::OutlinedXCircle)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading(fn (Coupon $record) => 'Batalkan kupon '.$record->displayCode().'?')
                    ->modalDescription('Kupon yang dibatalkan tidak bisa dipakai lagi.')
                    ->visible(fn (Coupon $record) => $record->status === 'aktif' && CompanyRoleAccess::check(['admin_pusat']))
                    ->action(function (Coupon $record, CouponService $service) {
                        try {
                            $service->cancel($record, auth()->user());
                        } catch (RuntimeException $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()->title('Kupon dibatalkan.')->success()->send();
                    }),
            ], position: RecordActionsPosition::BeforeCells)
            ->recordActionsAlignment('start')
            ->emptyStateIcon(Heroicon::OutlinedTicket)
            ->emptyStateHeading('Tidak ada kupon yang cocok')
            ->emptyStateDescription('Admin Pusat membuat kupon lewat tombol "Buat Kupon". Hapus filter untuk melihat kupon yang sudah terpakai atau kedaluwarsa.');
    }
}
