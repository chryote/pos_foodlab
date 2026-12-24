<?php

namespace App\Filament\Resources\Coupons\Pages;

use App\Filament\Resources\Coupons\CouponResource;
use App\Filament\Support\CompanyRoleAccess;
use App\Models\Outlet;
use App\Services\Pos\CouponService;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;
use RuntimeException;

class ListCoupons extends ListRecords
{
    protected static string $resource = CouponResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('generate')
                ->label('Buat Kupon')
                ->icon(Heroicon::OutlinedPlus)
                ->visible(fn () => CompanyRoleAccess::check(['admin_pusat']))
                ->modalHeading('Buat Kupon')
                ->modalDescription('Kupon berlaku untuk semua produk dan menggantikan penuh total satu transaksi. Siapa yang berhak diinformasikan lewat WhatsApp; kirim kodenya ke penerima.')
                ->schema([
                    TextInput::make('count')->label('Jumlah kupon')->numeric()->default(1)->minValue(1)->maxValue(100)->required(),
                    TextInput::make('nominal')->label('Nominal')->prefix('Rp')->numeric()->minValue(0)->placeholder('Opsional (mis. 15000)'),
                    TextInput::make('days')->label('Berlaku (hari)')->numeric()->default(CouponService::DEFAULT_VALID_DAYS)->minValue(1)->maxValue(365)->required(),
                    Select::make('outlet_id')->label('Outlet')->options(fn () => Outlet::orderBy('name')->pluck('name', 'id'))->placeholder('Semua outlet')->native(false),
                    Textarea::make('note')->label('Catatan (mis. penerima / alasan)')->rows(2)->maxLength(200),
                ])
                ->modalSubmitActionLabel('Buat')
                ->action(function (array $data, CouponService $service) {
                    $nominal = filled($data['nominal'] ?? null) ? (float) $data['nominal'] : null;

                    try {
                        $coupons = $service->generate((int) $data['count'], auth()->user(), (int) $data['days'], $data['outlet_id'] ?: null, $data['note'] ?? null, $nominal);
                    } catch (RuntimeException $e) {
                        Notification::make()->title($e->getMessage())->danger()->send();

                        return;
                    }

                    $codes = collect($coupons)->map(fn ($c) => $c->displayCode());

                    Notification::make()
                        ->title($codes->count().' kupon dibuat')
                        ->body($codes->take(20)->implode(', ').($codes->count() > 20 ? ' … (selengkapnya di daftar)' : ''))
                        ->success()->persistent()->send();
                }),
        ];
    }
}
