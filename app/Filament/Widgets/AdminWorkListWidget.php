<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\CancellationRequests\CancellationRequestResource;
use App\Filament\Resources\CashHandovers\CashHandoverResource;
use App\Filament\Resources\DeliveryInvoices\DeliveryInvoiceResource;
use App\Filament\Resources\Feedbacks\FeedbackResource;
use App\Filament\Resources\PayrollPeriods\PayrollPeriodResource;
use App\Filament\Resources\ReceivingClaims\ReceivingClaimResource;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Support\CompanyRoleAccess;
use App\Services\Dsh\TaskInboxService;
use App\Services\Sdm\UserAdministrationService;
use Filament\Widgets\Widget;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;

/**
 * Admin Pusat — daftar kerja di paling atas dasbor: penerimaan menunggu validasi, setoran menunggu konfirmasi lunas, tagihan
 * selisih terbuka, periode gaji belum final, dan masukan baru. Sumber angkanya sama dengan lonceng (`TaskInboxService`),
 * jadi keduanya selalu konsisten; tiap baris membuka daftar yang sudah tersaring.
 */
class AdminWorkListWidget extends Widget
{
    protected string $view = 'filament.widgets.admin-work-list-widget';

    protected ?string $pollingInterval = '15s';

    protected static ?int $sort = -9;

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return CompanyRoleAccess::check(['admin_pusat']);
    }

    /** Tautan daftar yang sudah tersaring ke pekerjaan yang dimaksud. */
    private function urlFor(string $key, string $fallback): string
    {
        return match ($key) {
            'cancellation_approval' => CancellationRequestResource::getUrl('index').'?filters[perlu_tindakan][isActive]=true',
            'invoice_approval' => DeliveryInvoiceResource::getUrl('index').'?filters[status][value]=menunggu_approval',
            'handover_confirm' => CashHandoverResource::getUrl('index').'?filters[perlu_tindakan][isActive]=true',
            'claim_open' => ReceivingClaimResource::getUrl('index').'?filters[status][value]=ditagihkan',
            'payroll_finalize', 'payroll_pay' => PayrollPeriodResource::getUrl('index').'?filters[perlu_tindakan][isActive]=true',
            'feedback_baru' => FeedbackResource::getUrl('index'),
            default => $fallback,
        };
    }

    /** @return Collection<int, array<string, mixed>> */
    public function getItems(): Collection
    {
        $keys = ['cancellation_approval', 'invoice_approval', 'handover_confirm', 'claim_open', 'payroll_finalize', 'payroll_pay', 'feedback_baru', 'outlet_tanpa_spv'];

        // Outlet tanpa SPV Regional aktif: pengajuan PO/returnya tidak ada yang menyetujui.
        $orphans = UserAdministrationService::outletsWithoutRegional();
        $extra = $orphans->isEmpty() ? [] : [[
            'key' => 'outlet_tanpa_spv', 'count' => $orphans->count(), 'overdue' => true, 'age_label' => null,
            'label' => 'Outlet belum punya SPV Regional aktif ('.$orphans->pluck('name')->implode(', ').')',
            'url' => UserResource::getUrl('index'),
        ]];

        return collect(array_merge(app(TaskInboxService::class)->forUser(Auth::user())['tasks'], $extra))
            ->filter(fn ($t) => in_array($t['key'], $keys, true))
            ->map(fn ($t) => $t + ['link' => $this->urlFor($t['key'], $t['url'])])
            ->sortBy([['overdue', 'desc'], fn ($a, $b) => array_search($a['key'], $keys) <=> array_search($b['key'], $keys)])
            ->values();
    }
}
