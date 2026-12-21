<?php

namespace App\Filament\Pages;

use App\Filament\Support\CompanyRoleAccess;
use App\Models\PurchaseOrder;
use App\Services\Dsh\PoTimelineService;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;

/** Lacak PO (Fase 3E): linimasa PO dari diajukan sampai diterima outlet, dengan durasi tiap tahap. Read-only. */
class LacakPo extends Page
{
    protected string $view = 'filament.pages.lacak-po';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMapPin;

    protected static ?string $navigationLabel = 'Lacak PO';

    protected static ?string $title = 'Lacak PO';

    protected static ?string $slug = 'lacak-po';

    protected static ?int $navigationSort = -1;

    public string $search = '';

    public static function getNavigationGroup(): ?string
    {
        return 'Pantau SCM';
    }

    public static function canAccess(): bool
    {
        return CompanyRoleAccess::management();
    }

    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    /** @return list<array{po: PurchaseOrder, steps: list<array{label:string, at:?Carbon, note:?string}>, total:?int}> */
    public function getResults(): array
    {
        $term = trim($this->search);

        $query = PurchaseOrder::with(['outlet', 'items.ingredient', 'productionBatches.packingOrder.shipment.deliveryInvoice', 'parentPo'])->latest('id');

        if ($term !== '') {
            $query->where(fn ($q) => $q->where('po_no', 'like', "%{$term}%")->orWhereHas('outlet', fn ($o) => $o->where('name', 'like', "%{$term}%")));
        }

        return $query->limit(8)->get()->map(fn (PurchaseOrder $po) => $this->timeline($po))->all();
    }

    private function timeline(PurchaseOrder $po): array
    {
        $steps = collect(app(PoTimelineService::class)->steps($po))
            ->where('state', 'done')
            ->map(fn ($s) => ['label' => $s['label'], 'at' => $s['at'], 'note' => collect([$s['by'], $s['note']])->filter()->implode(' · ') ?: null])
            ->values()
            ->all();

        $first = $steps[0]['at'] ?? null;
        $last = collect($steps)->pluck('at')->filter()->max();

        return ['po' => $po, 'steps' => $steps, 'total' => $first && $last ? (int) $first->diffInHours($last) : null];
    }
}
