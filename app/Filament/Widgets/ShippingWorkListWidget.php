<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\Shipments\ShipmentResource;
use App\Filament\Support\CompanyRoleAccess;
use App\Models\PackingOrder;
use App\Models\Shipment;
use Filament\Widgets\Widget;
use Illuminate\Support\Collection;

/**
 * SPV Pengiriman — daftar kerja: paket yang siap diambil dari Packing dan pengiriman yang masih di jalan
 * (yang paling lama menunggu di atas, yang lewat batas waktu ditandai merah).
 */
class ShippingWorkListWidget extends Widget
{
    protected string $view = 'filament.widgets.shipping-work-list-widget';

    protected ?string $pollingInterval = '15s';

    protected static ?int $sort = 2;

    protected int|string|array $columnSpan = 'full';

    private const LIMIT = 8;

    public static function canView(): bool
    {
        return CompanyRoleAccess::check(['spv_pengiriman']);
    }

    /** @return Collection<int, array{kind: string, title: string, sub: string, since: \Illuminate\Support\Carbon, late: bool, url: string}> */
    public function getItems(): Collection
    {
        $ready = PackingOrder::where('status', 'qc_lolos')->whereDoesntHave('shipment')
            ->with('productionBatch.purchaseOrder.outlet')->orderBy('qc_passed_at')->limit(self::LIMIT)->get()
            ->map(fn ($p) => [
                'kind' => 'siap',
                'title' => $p->productionBatch->batch_no,
                'sub' => ($p->productionBatch->purchaseOrder?->outlet?->name ?? '—').' · ambil dari Packing'.($p->box_count ? " · {$p->box_count} kardus" : ''),
                'since' => $p->qc_passed_at ?? $p->updated_at,
                'late' => $p->isOverdue(),
                'url' => ShipmentResource::getUrl('index'),
            ]);

        $road = Shipment::where('status', 'dalam_perjalanan')
            ->with('outlet', 'packingOrder.productionBatch')->orderBy('shipped_at')->limit(self::LIMIT)->get()
            ->map(fn ($s) => [
                'kind' => 'jalan',
                'title' => $s->packingOrder->productionBatch->batch_no,
                'sub' => ($s->outlet?->name ?? '—').' · konfirmasi tiba'.($s->vendor_logistik ? " · {$s->vendor_logistik}" : ''),
                'since' => $s->shipped_at,
                'late' => $s->isLate(),
                'url' => ShipmentResource::getUrl('view', ['record' => $s]),
            ]);

        return $road->concat($ready)->sortBy([['late', 'desc'], ['since', 'asc']])->values()->take(self::LIMIT);
    }

    public function getTotal(): int
    {
        return PackingOrder::where('status', 'qc_lolos')->whereDoesntHave('shipment')->count() + Shipment::where('status', 'dalam_perjalanan')->count();
    }

    public function listUrl(): string
    {
        return ShipmentResource::getUrl('index').'?filters[perlu_tindakan][isActive]=true';
    }
}
