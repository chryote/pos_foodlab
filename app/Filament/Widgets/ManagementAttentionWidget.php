<?php

namespace App\Filament\Widgets;

use App\Filament\Pages\LaporanKeuangan;
use App\Filament\Pages\LaporanPacking;
use App\Filament\Pages\LaporanPengiriman;
use App\Filament\Pages\LaporanRegion;
use App\Filament\Pages\PantauScm;
use App\Filament\Resources\CancellationRequests\CancellationRequestResource;
use App\Filament\Resources\StockCorrectionRequests\StockCorrectionRequestResource;
use App\Filament\Support\AdminPusatAccess;
use App\Filament\Support\CompanyRoleAccess;
use App\Models\CashHandover;
use App\Services\Dsh\TaskInboxService;
use Filament\Widgets\Widget;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;

/**
 * Manajer Holding / Owner — daftar "Perlu perhatian" di dasbor: peringatan (stok kosong, QC gagal, selisih kas besar) dan
 * antrean kerja yang TERTAHAN (setoran, penerimaan, tagihan, gaji, PO/retur menunggu SPV Regional).
 * Hanya untuk dilihat: tiap baris menaut ke halaman laporan yang menjelaskannya, bukan ke halaman aksi.
 */
class ManagementAttentionWidget extends Widget
{
    protected string $view = 'filament.widgets.management-attention-widget';

    protected ?string $pollingInterval = '30s';

    protected static ?int $sort = -9;

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return CompanyRoleAccess::check(['owner']) && ! AdminPusatAccess::check();
    }

    private function urlFor(string $key): ?string
    {
        return match ($key) {
            'stock_correction_approval' => StockCorrectionRequestResource::getUrl('index'),
            'cancellation_approval' => CancellationRequestResource::getUrl('index'),
            'invoice_approval', 'claim_open' => LaporanPengiriman::getUrl(),
            'handover_confirm', 'po_approval', 'return_approval', 'alert_selisih_kas', 'outlet_tanpa_spv' => LaporanRegion::getUrl(),
            'payroll_finalize', 'payroll_pay' => LaporanKeuangan::getUrl(),
            'alert_stok_kosong', 'alert_stok_gudang' => PantauScm::getUrl(),
            'alert_qc_gagal' => LaporanPacking::getUrl(),
            default => null,
        };
    }

    /** @return Collection<int, array{label:string, count:int, note:?string, overdue:bool, url:?string}> */
    public function getItems(): Collection
    {
        $inbox = app(TaskInboxService::class);
        $handoverSum = (float) CashHandover::where('status', 'disetor')->sum('total_kas_fisik');

        $queues = $inbox->managementQueues()->map(function ($t) use ($handoverSum) {
            $note = $t['age_label'] ? 'tertua '.$t['age_label'].($t['overdue'] ? ' · lewat batas' : '') : null;
            if ($t['key'] === 'handover_confirm') {
                $note = trim(($note ? $note.' · ' : '').'Rp'.number_format($handoverSum, 0, ',', '.'));
            }

            return ['label' => $t['label'], 'count' => $t['count'], 'note' => $note, 'overdue' => (bool) $t['overdue'], 'url' => $this->urlFor($t['key'])];
        });

        $alerts = collect($inbox->forUser(Auth::user())['alerts'])->map(fn ($a) => [
            'label' => $a['label'], 'count' => $a['count'], 'note' => $a['detail'] ?? null, 'overdue' => false, 'url' => $this->urlFor($a['key']),
        ]);

        return $queues->concat($alerts)
            ->sortBy([fn ($a, $b) => (int) $b['overdue'] <=> (int) $a['overdue']])->values();
    }
}
