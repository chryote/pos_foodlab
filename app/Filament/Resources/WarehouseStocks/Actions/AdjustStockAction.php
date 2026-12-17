<?php

namespace App\Filament\Resources\WarehouseStocks\Actions;

use App\Services\Scm\WarehouseStockService;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Text;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use RuntimeException;

/** Koreksi stok (stock opname) — dipakai di daftar dan halaman detail Stok Gudang. */
class AdjustStockAction
{
    /** Stok bertambah untuk bahan yang mencatat kedaluwarsa → lot koreksi baru butuh tanggal kedaluwarsa. */
    private static function needsExpiry($record, Get $get): bool
    {
        return (bool) $record->ingredient->track_expiry
            && (float) ($get('counted') ?? 0) > (float) $record->current_stock + 1e-9;
    }

    /** Rincian konflik cadangan untuk jumlah hitung fisik yang sedang diketik (null bila aman). */
    private static function conflict($record, Get $get): ?array
    {
        $counted = $get('counted');

        if ($counted === null || $counted === '' || ! is_numeric($counted) || (float) $counted < 0) {
            return null;
        }

        return app(WarehouseStockService::class)->adjustConflict($record->ingredient, (float) $counted);
    }

    public static function make(): Action
    {
        return Action::make('adjust')
            ->label('Koreksi Stok')
            ->icon(Heroicon::OutlinedAdjustmentsHorizontal)
            ->color('warning')
            ->visible(fn () => \App\Filament\Support\CompanyRoleAccess::check(['spv_produksi']))
            ->modalHeading(fn ($record) => 'Koreksi Stok — '.$record->ingredient->name)
            ->modalDescription(fn ($record) => 'Stok sistem saat ini '.rtrim(rtrim(number_format((float) $record->current_stock, 4, ',', '.'), '0'), ',').' '.$record->ingredient->unit.'. Masukkan jumlah hasil hitung fisik — selisihnya dicatat sebagai penyesuaian.')
            ->fillForm(fn ($record) => ['counted' => (float) $record->current_stock])
            ->schema(fn ($record) => [
                TextInput::make('counted')
                    ->label('Stok fisik hasil hitung')
                    ->numeric()
                    ->minValue(0)
                    ->required()
                    ->live(onBlur: true),
                DatePicker::make('expiry_date')
                    ->label('Kedaluwarsa stok yang ditambahkan')
                    ->minDate(now()->startOfDay())
                    ->default($record->ingredient->shelf_life_days ? now()->addDays($record->ingredient->shelf_life_days)->toDateString() : null)
                    ->helperText('Terisi dari masa simpan bahan; ubah sesuai tanggal di kemasan.')
                    ->visible(fn (Get $get) => self::needsExpiry($record, $get))
                    ->required(fn (Get $get) => self::needsExpiry($record, $get)),
                Text::make(fn (Get $get) => ($c = self::conflict($record, $get))
                    ? 'Perhatian: stok layak kemas setelah koreksi ('.rtrim(rtrim(number_format($c['after'], 4, ',', '.'), '0'), ',').') lebih kecil dari yang dicadangkan untuk batch yang belum dikemas: '
                        .collect($c['batches'])->map(fn ($b) => $b['batch_no'].' ('.rtrim(rtrim(number_format($b['qty'], 4, ',', '.'), '0'), ',').')')->implode(', ')
                        .'. Batch itu tidak akan bisa dikemas sampai dilepas (menu Batch Produksi → Lepas Batch) atau stok ditambah.'
                    : '')
                    ->color('danger')
                    ->visible(fn (Get $get) => self::conflict($record, $get) !== null),
                Checkbox::make('confirm_reserved')
                    ->label('Saya mengerti dan tetap lakukan koreksi ini')
                    ->accepted(fn (Get $get) => self::conflict($record, $get) !== null)
                    ->visible(fn (Get $get) => self::conflict($record, $get) !== null),
                Select::make('reason')
                    ->label('Alasan')
                    ->options(WarehouseStockService::REASONS)
                    ->required()
                    ->live(),
                Textarea::make('note')
                    ->label('Keterangan')
                    ->rows(2)
                    ->maxLength(200)
                    ->required(fn ($get) => $get('reason') === 'lainnya')
                    ->helperText('Wajib jika alasan "Lainnya".'),
            ])
            ->modalSubmitActionLabel('Simpan Koreksi')
            ->modalCancelActionLabel('Batal')
            ->action(function (array $data, $record, WarehouseStockService $service) {
                try {
                    $movement = $service->adjust(
                        $record->ingredient,
                        (float) $data['counted'],
                        $data['reason'],
                        $data['note'] ?? null,
                        Auth::user(),
                        ! empty($data['expiry_date']) ? \Carbon\Carbon::parse($data['expiry_date']) : null,
                        (bool) ($data['confirm_reserved'] ?? false),
                    );
                } catch (RuntimeException $e) {
                    Notification::make()->title($e->getMessage())->danger()->send();

                    return;
                }

                $sign = (float) $movement->qty > 0 ? '+' : '';
                Notification::make()
                    ->title('Stok dikoreksi ('.$sign.rtrim(rtrim(number_format((float) $movement->qty, 4, ',', '.'), '0'), ',').' '.$record->ingredient->unit.').')
                    ->success()
                    ->send();
            });
    }
}
