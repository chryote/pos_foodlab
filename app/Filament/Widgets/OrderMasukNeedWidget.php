<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\ProductionOrders\ProductionOrderResource;
use App\Filament\Support\CompanyRoleAccess;
use App\Models\Company;
use App\Models\WarehouseStock;
use Filament\Widgets\Widget;

/**
 * Header halaman Order Masuk: total kebutuhan per bahan dari SEMUA order yang
 * sedang menunggu produksi, dibanding stok gudang saat ini. Tidak tampil di dasbor.
 */
class OrderMasukNeedWidget extends Widget
{
    protected static bool $isDiscovered = false;

    protected string $view = 'filament.widgets.order-masuk-need-widget';

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return CompanyRoleAccess::check(['spv_produksi']);
    }

    /** @return list<array{name:string, unit:string, need:float, stock:float, orders:int}> */
    public function getRows(): array
    {
        $produksiId = Company::where('type', 'produksi')->value('id');
        $stocks = WarehouseStock::where('company_id', $produksiId)->pluck('current_stock', 'ingredient_id');

        $rows = [];
        foreach (ProductionOrderResource::getEloquentQuery()->get() as $po) {
            foreach ($po->items as $item) {
                $key = $item->ingredient_id;
                $rows[$key] ??= ['name' => $item->ingredient->name, 'unit' => $item->ingredient->unit, 'need' => 0.0, 'stock' => (float) ($stocks[$key] ?? 0), 'orders' => 0];
                $rows[$key]['need'] += (float) ($item->qty_disetujui ?? $item->qty_diminta);
                $rows[$key]['orders']++;
            }
        }

        usort($rows, fn ($a, $b) => $b['need'] <=> $a['need']);

        return $rows;
    }
}
