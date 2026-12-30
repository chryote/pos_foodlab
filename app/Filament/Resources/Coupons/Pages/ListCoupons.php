<?php

namespace App\Filament\Resources\Coupons\Pages;

use App\Filament\Resources\Coupons\CouponResource;
use App\Filament\Resources\Coupons\Schemas\CouponForm;
use App\Filament\Support\CompanyRoleAccess;
use App\Services\Pos\CouponService;
use Filament\Actions\Action;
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
                ->modalDescription('Kupon menggantikan penuh total transaksi sesuai kuota pakai dan batas menu yang ditanggung. Kirim kodenya ke penerima lewat WhatsApp.')
                ->schema(CouponForm::fields(isEdit: false))
                ->modalSubmitActionLabel('Buat')
                ->action(function (array $data, CouponService $service) {
                    $isDaily = (bool) ($data['is_daily'] ?? false);
                    $usageLimit = filled($data['usage_limit'] ?? null) ? (int) $data['usage_limit'] : null;
                    $maxItems = filled($data['max_items'] ?? null) ? (int) $data['max_items'] : null;
                    $days = $isDaily ? null : (int) ($data['days'] ?? CouponService::DEFAULT_VALID_DAYS);
                    $employeeId = filled($data['employee_id'] ?? null) ? (int) $data['employee_id'] : null;
                    $isActive = array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true;

                    try {
                        $coupons = $service->generate(
                            1,
                            auth()->user(),
                            $days,
                            filled($data['outlet_id'] ?? null) ? (int) $data['outlet_id'] : null,
                            $data['note'] ?? null,
                            $usageLimit,
                            $maxItems,
                            $isDaily,
                            $employeeId,
                            $data['code'] ?? null,
                            $isActive,
                        );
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
