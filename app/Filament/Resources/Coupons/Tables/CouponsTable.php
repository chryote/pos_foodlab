<?php

namespace App\Filament\Resources\Coupons\Tables;

use App\Filament\Resources\Coupons\Schemas\CouponForm;
use App\Filament\Support\CompanyRoleAccess;
use App\Models\Coupon;
use App\Models\Employee;
use App\Models\Outlet;
use App\Services\ActivityLogger;
use App\Services\Pos\CouponService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Enums\RecordActionsPosition;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use RuntimeException;

class CouponsTable
{
    public const DISPLAY_STATUSES = [
        'aktif' => 'Aktif',
        'nonaktif' => 'Nonaktif',
        'terpakai' => 'Terpakai',
        'kedaluwarsa' => 'Kedaluwarsa',
        'dibatalkan' => 'Dibatalkan',
    ];

    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with([
                'outlet',
                'employee',
                'creator',
                'order',
                'orders' => fn ($q) => $q->select(['id', 'coupon_id', 'invoice_no'])->where('status', '!=', 'dibatalkan'),
                'usedOutlet',
            ])
                ->withCount([
                    'orders as today_used_count' => fn ($q) => $q
                        ->where('status', '!=', 'dibatalkan')
                        ->whereDate('created_at', today()),
                ])
                // Yang masih bisa dipakai di atas (harian + kedaluwarsa paling dekat dulu), lalu nonaktif/terpakai/batal terbaru.
                ->orderByRaw("CASE WHEN status = 'aktif' AND is_active = 1 AND (is_daily = 1 OR expires_on >= CURDATE()) THEN 0 ELSE 1 END")
                ->orderByRaw("CASE WHEN status = 'aktif' AND is_active = 1 AND (is_daily = 1 OR expires_on >= CURDATE()) THEN COALESCE(expires_on, '9999-12-31') END ASC")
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
                        'aktif' => 'success', 'nonaktif', 'terpakai' => 'gray', 'kedaluwarsa' => 'warning', default => 'danger'
                    }),
                ToggleColumn::make('is_active')
                    ->label('Aktif')
                    ->authorize(fn (): bool => CompanyRoleAccess::check(['admin_pusat']))
                    ->disabled(fn (Coupon $record): bool => $record->status !== 'aktif' || ! CompanyRoleAccess::check(['admin_pusat']))
                    ->afterStateUpdated(function (Coupon $record, bool $state): void {
                        ActivityLogger::log(
                            'coupon.toggled',
                            ($state ? 'Mengaktifkan' : 'Menonaktifkan')." kupon {$record->displayCode()}",
                            $record,
                            ['is_active' => $state],
                            auth()->user(),
                        );
                    }),
                TextColumn::make('expires_on')
                    ->label('Berlaku s.d.')
                    ->state(fn (Coupon $record): string => $record->is_daily
                        ? 'Tiap Hari'
                        : ($record->expires_on?->translatedFormat('d M Y') ?? '—')),
                TextColumn::make('outlet.name')->label('Outlet')->placeholder('Semua outlet'),
                TextColumn::make('employee.name')->label('Karyawan')->placeholder('—')->searchable(),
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
                Filter::make('masih_berlaku')->label('Belum kedaluwarsa / habis')
                    ->query(fn ($query) => $query
                        ->where('status', 'aktif')
                        ->where(fn ($q) => $q
                            ->where('is_daily', true)
                            ->orWhere(fn ($nonDaily) => $nonDaily
                                ->whereDate('expires_on', '>=', today())
                                ->where(fn ($quota) => $quota
                                    ->whereNull('usage_limit')
                                    ->orWhereColumn('used_count', '<', 'usage_limit')))))
                    ->default(),
                SelectFilter::make('status')->label('Status')->options(self::DISPLAY_STATUSES)
                    ->query(fn ($query, array $data) => match ($data['value'] ?? null) {
                        'nonaktif' => $query->where('status', 'aktif')->where('is_active', false),
                        'kedaluwarsa' => $query->where('status', 'aktif')->where('is_active', true)->where('is_daily', false)->whereDate('expires_on', '<', today()),
                        'aktif' => $query->where('status', 'aktif')->where('is_active', true)->where(fn ($q) => $q->where('is_daily', true)->orWhereDate('expires_on', '>=', today())),
                        null, '' => $query,
                        default => $query->where('status', $data['value']),
                    }),
                TernaryFilter::make('is_active')
                    ->label('Aktif')
                    ->trueLabel('Aktif')
                    ->falseLabel('Nonaktif'),
                SelectFilter::make('outlet_id')->label('Outlet')->options(fn () => Outlet::orderBy('name')->pluck('name', 'id')),
                SelectFilter::make('employee_id')
                    ->label('Karyawan')
                    ->options(fn () => Employee::query()
                        ->whereIn('employee_type', ['office', 'outlet'])
                        ->whereNotNull('name')
                        ->orderBy('name')
                        ->get(['id', 'name', 'employee_type'])
                        ->mapWithKeys(fn (Employee $employee): array => [
                            $employee->id => $employee->name.' ('.ucfirst((string) $employee->employee_type).')',
                        ])
                        ->all())
                    ->searchable(),
            ])
            ->recordActions([
                Action::make('detail')
                    ->label('Detail')
                    ->icon(Heroicon::OutlinedEye)
                    ->color('gray')
                    ->modalHeading(fn (Coupon $record): string => 'Detail Pemakaian Kupon '.$record->displayCode())
                    ->modalWidth('4xl')
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Tutup')
                    ->modalContent(function (Coupon $record) {
                        $record->loadMissing(['outlet', 'employee', 'creator', 'usedOutlet']);
                        $orders = $record->orders()
                            ->with(['outlet:id,name', 'kasir:id,name', 'items.product:id,name'])
                            ->orderByDesc('created_at')
                            ->orderByDesc('id')
                            ->get();

                        $dailySummary = $orders
                            ->groupBy(fn ($order): string => $order->created_at?->toDateString() ?? 'unknown')
                            ->map(function ($dayOrders, string $date) use ($record): array {
                                $activeOrders = $dayOrders->where('status', '!=', 'dibatalkan');
                                $firstCreatedAt = $dayOrders->first()?->created_at;

                                return [
                                    'date' => $date,
                                    'date_label' => $firstCreatedAt ? $firstCreatedAt->translatedFormat('d M Y') : $date,
                                    'used_count' => $activeOrders->count(),
                                    'cancelled_count' => $dayOrders->where('status', 'dibatalkan')->count(),
                                    'quota' => $record->usage_limit,
                                    'total_nominal' => (float) $activeOrders->sum('total'),
                                    'orders' => $dayOrders,
                                ];
                            })
                            ->values();

                        return view('filament.resources.coupons.detail-modal', [
                            'coupon' => $record,
                            'orders' => $orders,
                            'dailySummary' => $dailySummary,
                        ]);
                    }),
                Action::make('edit')
                    ->label('Edit')
                    ->icon(Heroicon::OutlinedPencilSquare)
                    ->color('primary')
                    ->visible(fn (Coupon $record): bool => $record->status !== 'dibatalkan' && CompanyRoleAccess::check(['admin_pusat']))
                    ->authorize(fn (Coupon $record): bool => $record->status !== 'dibatalkan' && CompanyRoleAccess::check(['admin_pusat']))
                    ->modalHeading(fn (Coupon $record): string => 'Edit Kupon '.$record->displayCode())
                    ->fillForm(fn (Coupon $record): array => [
                        'code' => $record->code,
                        'usage_limit' => $record->usage_limit,
                        'max_items' => $record->max_items,
                        'is_daily' => (bool) $record->is_daily,
                        'expires_on' => $record->expires_on?->toDateString() ?? now()->addDays(CouponService::DEFAULT_VALID_DAYS)->toDateString(),
                        'outlet_id' => $record->outlet_id,
                        'employee_id' => $record->employee_id,
                        'is_active' => (bool) $record->is_active,
                        'note' => $record->note,
                    ])
                    ->schema(CouponForm::fields(isEdit: true))
                    ->modalSubmitActionLabel('Simpan')
                    ->action(function (Coupon $record, array $data, CouponService $service): void {
                        try {
                            $service->update($record, $data, auth()->user());
                        } catch (RuntimeException $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()->title('Kupon diperbarui.')->success()->send();
                    }),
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
