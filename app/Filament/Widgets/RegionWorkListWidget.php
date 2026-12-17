<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\PurchaseOrders\PurchaseOrderResource;
use App\Filament\Resources\ReturnRequests\ReturnRequestResource;
use App\Filament\Support\CompanyRoleAccess;
use App\Models\PurchaseOrder;
use App\Models\ReturnRequest;
use Filament\Widgets\Widget;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;

/** SPV Regional — daftar kerja: order bahan dan retur outlet region yang menunggu keputusan (terlama dulu, lewat batas = merah). */
class RegionWorkListWidget extends Widget
{
    protected string $view = 'filament.widgets.region-work-list-widget';

    protected ?string $pollingInterval = '15s';

    protected static ?int $sort = 2;

    protected int|string|array $columnSpan = 'full';

    private const LIMIT = 8;

    public static function canView(): bool
    {
        return CompanyRoleAccess::check(['spv_regional']);
    }

    private function outletIds()
    {
        return Auth::user()->regionOutletIds();
    }

    /** @return Collection<int, array{kind: string, title: string, sub: string, since: \Illuminate\Support\Carbon, late: bool, url: string}> */
    public function getItems(): Collection
    {
        $po = PurchaseOrder::whereIn('outlet_id', $this->outletIds())->where('status', 'menunggu_approval_spv')
            ->with('outlet', 'items')->orderBy('created_at')->limit(self::LIMIT)->get()
            ->map(fn ($p) => [
                'kind' => 'po',
                'title' => $p->po_no,
                'sub' => ($p->outlet?->name ?? '—').' · '.$p->items->count().' bahan · '.\App\Filament\Support\Idr::format($p->estimatedValue()),
                'since' => $p->created_at,
                'late' => $p->created_at->diffInHours(now()) >= (int) config('tasks.sla_hours.po_approval'),
                'url' => PurchaseOrderResource::getUrl('view', ['record' => $p]),
            ]);

        $retur = ReturnRequest::whereIn('outlet_id', $this->outletIds())->where('status', 'diajukan')
            ->with('outlet')->orderBy('created_at')->limit(self::LIMIT)->get()
            ->map(fn ($r) => [
                'kind' => 'retur',
                'title' => 'Retur #'.str_pad((string) $r->id, 5, '0', STR_PAD_LEFT),
                'sub' => ($r->outlet?->name ?? '—').' · '.($r->type === 'barang_rusak' ? 'barang rusak' : 'kelebihan stok'),
                'since' => $r->created_at,
                'late' => $r->created_at->diffInHours(now()) >= (int) config('tasks.sla_hours.return_approval'),
                'url' => ReturnRequestResource::getUrl('view', ['record' => $r]),
            ]);

        return $po->concat($retur)->sortBy([['late', 'desc'], ['since', 'asc']])->values()->take(self::LIMIT);
    }

    public function getTotal(): int
    {
        return PurchaseOrder::whereIn('outlet_id', $this->outletIds())->where('status', 'menunggu_approval_spv')->count()
            + ReturnRequest::whereIn('outlet_id', $this->outletIds())->where('status', 'diajukan')->count();
    }
}
