<?php

namespace App\Services\Dsh;

use App\Filament\Resources\CancellationRequests\CancellationRequestResource;
use App\Filament\Resources\CashHandovers\CashHandoverResource;
use App\Filament\Resources\DeliveryInvoices\DeliveryInvoiceResource;
use App\Filament\Resources\Feedbacks\FeedbackResource;
use App\Filament\Resources\PackingOrders\PackingOrderResource;
use App\Filament\Resources\PayrollPeriods\PayrollPeriodResource;
use App\Filament\Resources\ProductionBatches\ProductionBatchResource;
use App\Filament\Resources\ProductionOrders\ProductionOrderResource;
use App\Filament\Resources\PurchaseOrders\PurchaseOrderResource;
use App\Filament\Resources\ReceivingClaims\ReceivingClaimResource;
use App\Filament\Resources\ReturnRequests\ReturnRequestResource;
use App\Filament\Resources\Shipments\ShipmentResource;
use App\Filament\Resources\WarehouseStocks\WarehouseStockResource;
use App\Models\CancellationRequest;
use App\Models\CashHandover;
use App\Models\ClosingStock;
use App\Models\DeliveryInvoice;
use App\Models\Feedback;
use App\Models\OutletStockLot;
use App\Models\PackingOrder;
use App\Models\PayrollPeriod;
use App\Models\ProductionBatch;
use App\Models\PurchaseOrder;
use App\Models\ReceivingClaim;
use App\Models\ReturnRequest;
use App\Models\Shift;
use App\Models\Shipment;
use App\Models\TaskRead;
use App\Models\User;
use App\Models\WarehouseStockLot;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Daftar tugas (belum dijalankan) & peringatan per pengguna untuk lonceng di
 * topbar. Dihitung LANGSUNG dari data setiap kali (bukan notifikasi tersimpan)
 * — selalu akurat dan hilang sendiri begitu tugasnya selesai.
 *
 *  - tugas    : pekerjaan yang menunggu tindakan role tersebut, punya batas SLA
 *               (config/tasks.php); lewat batas = terlambat.
 *  - peringatan: hal yang perlu perhatian tapi bukan tugas eksekusi (stok gudang
 *               kosong, selisih kas besar) — untuk role manajemen.
 */
class TaskInboxService
{
    /**
     * @return array{tasks: list<array>, alerts: list<array>, total: int, overdue: int}
     */
    public function forUser(User $user): array
    {
        $roles = $user->companyRoles()->where('is_active', true)->pluck('role')->all();

        $tasks = collect();
        $alerts = collect();

        foreach ($roles as $role) {
            match ($role) {
                'spv_regional' => [$tasks, $alerts] = [$tasks->merge($this->regionalTasks($user)), $alerts->merge($this->outletExpiryAlert($user->regionOutletIds()))->merge($this->closingLossAlert($user->regionOutletIds()))],
                'spv_produksi' => [$tasks, $alerts] = [$tasks->merge($this->productionTasks()), $alerts->merge($this->warehouseAlert())],
                'spv_packing' => $tasks = $tasks->merge($this->packingTasks())->merge($this->ptClaimTasks('packing')),
                'spv_pengiriman' => $tasks = $tasks->merge($this->shippingTasks())->merge($this->ptClaimTasks('pengiriman')),
                'admin_pusat' => $tasks = $tasks->merge($this->adminTasks()),
                default => null,
            };
        }

        if (array_intersect($roles, ['admin_pusat', 'manajer_holding', 'owner'])) {
            $alerts = $alerts->merge($this->managementAlerts());
        }

        // Status "sudah dibaca": cocokkan tanda tangan kondisi saat ini dengan yang tersimpan
        // saat dibaca. Kondisi berubah (tugas baru / jadi terlambat) → otomatis belum dibaca lagi.
        $reads = TaskRead::where('user_id', $user->id)->pluck('signature', 'task_key');

        $tasks = $tasks->unique('key')->map(function ($t) use ($reads) {
            $t['signature'] = self::signature($t['key'], $t['count'], $t['marker'], $t['overdue'] ? '1' : '0');
            $t['read'] = ($reads[$t['key']] ?? null) === $t['signature'];

            return $t;
        })->sortBy(fn ($t) => [$t['read'] ? 1 : 0, $t['overdue'] ? 0 : 1, -$t['count']])->values();

        $alerts = $alerts->unique('key')->map(function ($a) use ($reads) {
            $a['signature'] = self::signature($a['key'], $a['count'], $a['detail']);
            $a['read'] = ($reads[$a['key']] ?? null) === $a['signature'];

            return $a;
        })->sortBy(fn ($a) => $a['read'] ? 1 : 0)->values();

        return [
            'tasks' => $tasks->all(),
            'alerts' => $alerts->all(),
            'total' => (int) $tasks->sum('count'),
            'overdue' => $tasks->where('overdue', true)->count(),
            // Badge lonceng: hanya yang BELUM dibaca (tugas yang sudah dibaca tetap tampil sampai selesai).
            'unread' => (int) $tasks->where('read', false)->sum('count') + (int) $alerts->where('read', false)->sum('count'),
            'unread_overdue' => $tasks->where('read', false)->where('overdue', true)->count(),
        ];
    }

    /** Tandai satu tugas/peringatan sudah dibaca (menyimpan tanda tangan kondisinya SAAT INI). */
    public function markRead(User $user, string $key): bool
    {
        $inbox = $this->forUser($user);
        $item = collect($inbox['tasks'])->merge($inbox['alerts'])->firstWhere('key', $key);

        if (! $item) {
            return false;
        }

        TaskRead::updateOrCreate(
            ['user_id' => $user->id, 'task_key' => $key],
            ['signature' => $item['signature'], 'read_at' => now()]
        );

        return true;
    }

    /** Tandai semua tugas & peringatan yang sedang tampil sudah dibaca. */
    public function markAllRead(User $user): int
    {
        $inbox = $this->forUser($user);
        $items = collect($inbox['tasks'])->merge($inbox['alerts'])->where('read', false);

        foreach ($items as $item) {
            TaskRead::updateOrCreate(
                ['user_id' => $user->id, 'task_key' => $item['key']],
                ['signature' => $item['signature'], 'read_at' => now()]
            );
        }

        return $items->count();
    }

    /** Sidik kondisi tugas: berubah bila jumlah, item terbaru, atau status terlambatnya berubah. */
    private static function signature(string ...$parts): string
    {
        return substr(sha1(implode('|', $parts)), 0, 40);
    }

    // ------------------------------------------------------------------
    // Per role
    // ------------------------------------------------------------------

    private function regionalTasks(User $user): Collection
    {
        $outletIds = $user->regionOutletIds();

        return collect([
            $this->fromQuery('po_approval', 'Order bahan menunggu persetujuan', 'clipboard-document-check',
                PurchaseOrder::whereIn('outlet_id', $outletIds)->where('status', 'menunggu_approval_spv'), 'created_at', PurchaseOrderResource::getUrl('index')),
            $this->fromQuery('return_approval', 'Retur menunggu persetujuan', 'arrow-uturn-left',
                ReturnRequest::whereIn('outlet_id', $outletIds)->where('status', 'diajukan'), 'created_at', ReturnRequestResource::getUrl('index')),
        ])->filter();
    }

    private function productionTasks(): Collection
    {
        return collect([
            $this->fromQuery('po_rework', 'Produksi ulang (QC gagal) menunggu', 'arrow-path',
                PurchaseOrder::where('status', 'disetujui_spv')->whereDoesntHave('productionBatch')
                    ->whereNotIn('source', ['retur', 'susulan'])
                    ->whereHas('productionBatches', fn ($q) => $q->where('status', 'dimusnahkan')), 'updated_at', ProductionOrderResource::getUrl('index')),
            $this->fromQuery('po_retur', 'Penggantian retur menunggu diproduksi', 'arrow-uturn-left',
                PurchaseOrder::where('status', 'disetujui_spv')->whereDoesntHave('productionBatch')
                    ->where('source', 'retur'), 'approved_at', ProductionOrderResource::getUrl('index')),
            $this->fromQuery('po_susulan', 'PO susulan (kekurangan produksi) menunggu', 'plus-circle',
                PurchaseOrder::where('status', 'disetujui_spv')->whereDoesntHave('productionBatch')
                    ->where('source', 'susulan'), 'approved_at', ProductionOrderResource::getUrl('index')),
            $this->fromQuery('po_produksi', 'Order masuk menunggu diproduksi', 'clipboard-document-check',
                PurchaseOrder::where('status', 'disetujui_spv')->whereDoesntHave('productionBatch')
                    ->whereNotIn('source', ['retur', 'susulan'])
                    ->whereDoesntHave('productionBatches', fn ($q) => $q->where('status', 'dimusnahkan')), 'approved_at', ProductionOrderResource::getUrl('index')),
            $this->fromQuery('batch_finish', 'Batch produksi belum diselesaikan', 'building-office-2',
                ProductionBatch::where('status', 'diproses'), 'started_at', ProductionBatchResource::getUrl('index')),
            $this->fromQuery('return_rusak', 'Retur barang rusak perlu diputuskan', 'arrow-uturn-left',
                ReturnRequest::where('type', 'barang_rusak')->where('status', 'disetujui_spv'), 'updated_at', ReturnRequestResource::getUrl('index')),
            $this->fromQuery('return_inspect', 'Retur kelebihan stok perlu diperiksa', 'clipboard-document-check',
                ReturnRequest::where('type', 'kelebihan_stok')->where('status', 'diambil_pengiriman'), 'updated_at', ReturnRequestResource::getUrl('index')),
        ])->filter();
    }

    private function packingTasks(): Collection
    {
        $batches = ProductionBatch::awaitingPacking();
        $waiting = PackingOrder::where('status', 'menunggu');

        $count = (clone $batches)->count() + (clone $waiting)->count();
        $oldest = collect([(clone $batches)->min('finished_at'), (clone $waiting)->min('created_at')])->filter()->map(fn ($d) => Carbon::parse($d))->min();

        return collect([
            $this->make('pack_pending', 'Batch menunggu dikemas', 'archive-box', $count, $oldest, PackingOrderResource::getUrl('index'),
                (clone $batches)->max('id').'-'.(clone $waiting)->max('id')),
            $this->fromQuery('qc_pending', 'Packing menunggu QC', 'clipboard-document-check',
                PackingOrder::where('status', 'dikemas'), 'packed_at', PackingOrderResource::getUrl('index')),
            $this->fromQuery('qc_failed', 'QC gagal: kemas ulang atau musnahkan', 'exclamation-triangle',
                PackingOrder::where('status', 'qc_gagal'), 'qc_failed_at', PackingOrderResource::getUrl('index')),
        ])->filter();
    }

    private function shippingTasks(): Collection
    {
        return collect([
            $this->fromQuery('ship_ready', 'Paket siap dikirim', 'archive-box',
                PackingOrder::where('status', 'qc_lolos')->whereDoesntHave('shipment'), 'qc_passed_at', ShipmentResource::getUrl('index')),
            $this->fromQuery('ship_deliver', 'Pengiriman belum dikonfirmasi tiba', 'truck',
                Shipment::where('status', 'dalam_perjalanan'), 'shipped_at', ShipmentResource::getUrl('index')),
            $this->fromQuery('return_pickup', 'Retur menunggu diambil', 'arrow-uturn-left',
                ReturnRequest::where('type', 'kelebihan_stok')->where('status', 'disetujui_spv'), 'updated_at', ReturnRequestResource::getUrl('index')),
        ])->filter();
    }

    /** Tagihan selisih penerimaan yang dibebankan ke PT (packing / pengiriman) dan belum diselesaikan. */
    private function ptClaimTasks(string $responsible): Collection
    {
        return collect([
            $this->fromQuery('claim_pt_'.$responsible, 'Tagihan selisih dibebankan ke PT Anda', 'receipt-percent',
                ReceivingClaim::where('responsible', $responsible)->where('status', 'ditagihkan'), 'created_at',
                ReceivingClaimResource::getUrl('index')),
        ])->filter();
    }

    private function adminTasks(): Collection
    {
        $draftPast = PayrollPeriod::where('status', 'draft')->where('period_month', '<', now()->startOfMonth()->toDateString());

        $finalUnpaid = PayrollPeriod::where('status', 'final');

        return collect([
            $this->fromQuery('cancellation_approval', 'Pengajuan pembatalan pesanan menunggu persetujuan', 'x-circle',
                CancellationRequest::where('status', 'menunggu'), 'requested_at', CancellationRequestResource::getUrl('index')),
            $this->fromQuery('invoice_approval', 'Penerimaan outlet dengan selisih menunggu validasi', 'document-text',
                DeliveryInvoice::where('status', 'menunggu_approval'), 'created_at', DeliveryInvoiceResource::getUrl('index')),
            $this->fromQuery('claim_open', 'Tagihan selisih belum diselesaikan', 'receipt-percent',
                ReceivingClaim::where('status', 'ditagihkan'), 'created_at', ReceivingClaimResource::getUrl('index')),
            $this->fromQuery('feedback_baru', 'Masukan baru dari pengguna', 'chat-bubble-left-ellipsis',
                Feedback::where('status', 'baru'), 'created_at', FeedbackResource::getUrl('index')),
            $this->fromQuery('handover_confirm', 'Setoran menunggu konfirmasi lunas', 'banknotes',
                CashHandover::where('status', 'disetor'), 'deposited_at', CashHandoverResource::getUrl('index')),
            $this->make('payroll_finalize', 'Periode gaji belum difinalkan', 'wallet', (clone $draftPast)->count(),
                ($min = (clone $draftPast)->min('period_month')) ? Carbon::parse($min)->endOfMonth() : null, PayrollPeriodResource::getUrl('index'),
                (string) (clone $draftPast)->max('id')),
            $this->make('payroll_pay', 'Gaji final belum ditandai dibayar', 'banknotes', (clone $finalUnpaid)->count(),
                ($min = (clone $finalUnpaid)->min('updated_at')) ? Carbon::parse($min) : null, PayrollPeriodResource::getUrl('index'),
                (string) (clone $finalUnpaid)->max('id')),
        ])->filter();
    }

    // ------------------------------------------------------------------
    // Peringatan (bukan tugas eksekusi)
    // ------------------------------------------------------------------

    /** Lot gudang yang sudah lewat / segera kedaluwarsa (sisa > 0). */
    private function expiryAlert(?string $url): Collection
    {
        $lots = WarehouseStockLot::where('qty_remaining', '>', 0)->whereNotNull('expiry_date')
            ->where('expiry_date', '<=', now()->addDays((int) config('tasks.expiry_warning_days'))->toDateString());

        $count = (clone $lots)->count();

        if ($count === 0) {
            return collect();
        }

        $expired = (clone $lots)->where('expiry_date', '<', now()->toDateString())->count();

        return collect([[
            'key' => 'alert_kedaluwarsa',
            'label' => 'Lot gudang segera kedaluwarsa',
            'count' => $count,
            'detail' => $expired.' sudah lewat, '.($count - $expired).' ≤ '.config('tasks.expiry_warning_days').' hari',
            'icon' => 'clock',
            'url' => $url,
        ]]);
    }

    /** Lot di OUTLET yang sudah lewat / segera kedaluwarsa (null = semua outlet). */
    private function outletExpiryAlert($outletIds): Collection
    {
        $lots = OutletStockLot::where('qty_remaining', '>', 0)->whereNotNull('expiry_date')
            ->where('expiry_date', '<=', now()->addDays((int) config('tasks.outlet_expiry_warning_days'))->toDateString())
            ->when($outletIds !== null, fn ($q) => $q->whereIn('outlet_id', collect($outletIds)->all()));

        $count = (clone $lots)->count();

        if ($count === 0) {
            return collect();
        }

        $expired = (clone $lots)->where('expiry_date', '<', now()->toDateString())->count();

        return collect([[
            'key' => 'alert_kedaluwarsa_outlet',
            'label' => 'Lot outlet segera kedaluwarsa',
            'count' => $count,
            'detail' => $expired.' sudah lewat, '.($count - $expired).' ≤ '.config('tasks.outlet_expiry_warning_days').' hari',
            'icon' => 'clock',
            'url' => null,
        ]]);
    }

    /** Closing stock outlet yang mencatat stok kurang (kerugian) dalam beberapa hari terakhir (null = semua outlet). */
    private function closingLossAlert($outletIds): Collection
    {
        $days = (int) config('tasks.closing_loss_days');
        $rows = ClosingStock::where('has_kerugian', true)->where('created_at', '>=', now()->subDays($days)->startOfDay())
            ->when($outletIds !== null, fn ($q) => $q->whereIn('outlet_id', collect($outletIds)->all()));

        $count = (clone $rows)->count();

        if ($count === 0) {
            return collect();
        }

        $value = (float) (clone $rows)->sum('kerugian_nilai');

        return collect([[
            'key' => 'alert_kerugian_stok',
            'label' => 'Kerugian stok di outlet (closing stock)',
            'count' => $count,
            'detail' => 'perkiraan Rp'.number_format($value, 0, ',', '.').' dalam '.$days.' hari',
            'icon' => 'exclamation-triangle',
            'url' => null,
        ]]);
    }

    private function warehouseAlert(): Collection
    {
        $expiry = $this->expiryAlert(WarehouseStockResource::getUrl('index').'?filters[segera_kedaluwarsa][value]=1');
        $bad = collect(app(ScmInsightsService::class)->warehouseStock())->where('status', '!=', 'aman');

        if ($bad->isEmpty()) {
            return $expiry;
        }

        $kosong = $bad->where('status', 'kosong')->count();

        return $expiry->merge(collect([[
            'key' => 'alert_stok_gudang',
            'label' => 'Stok gudang kosong/menipis',
            'count' => $bad->count(),
            'detail' => $kosong.' kosong, '.($bad->count() - $kosong).' menipis',
            'icon' => 'cube',
            'url' => WarehouseStockResource::getUrl('index'),
        ]]));
    }

    private function managementAlerts(): Collection
    {
        $alerts = collect();

        $kosong = collect(app(ScmInsightsService::class)->warehouseStock())->where('status', 'kosong')->count();
        if ($kosong > 0) {
            $alerts->push(['key' => 'alert_stok_kosong', 'label' => 'Stok gudang produksi kosong', 'count' => $kosong, 'detail' => 'bahan perlu diproduksi', 'icon' => 'cube', 'url' => null]);
        }

        $alerts = $alerts->merge($this->expiryAlert(null))->merge($this->outletExpiryAlert(null))->merge($this->closingLossAlert(null));

        $qcFailed = PackingOrder::where('status', 'qc_gagal')->count();
        if ($qcFailed > 0) {
            $alerts->push(['key' => 'alert_qc_gagal', 'label' => 'QC packing gagal', 'count' => $qcFailed, 'detail' => 'belum ditindaklanjuti', 'icon' => 'exclamation-triangle', 'url' => null]);
        }

        $threshold = (int) config('tasks.cash_variance_alert');
        $variance = Shift::where('status', 'ditutup')
            ->where('closed_at', '>=', now()->subDays((int) config('tasks.cash_variance_days')))
            ->whereRaw('ABS(selisih) >= ?', [$threshold])
            ->count();
        if ($variance > 0) {
            $alerts->push(['key' => 'alert_selisih_kas', 'label' => 'Selisih kas shift besar', 'count' => $variance, 'detail' => '≥ Rp'.number_format($threshold, 0, ',', '.').' dalam '.config('tasks.cash_variance_days').' hari', 'icon' => 'banknotes', 'url' => null]);
        }

        return $alerts;
    }

    /**
     * Antrean kerja Admin Pusat yang TERTAHAN (untuk dilihat manajemen, bukan dieksekusi): penerimaan menunggu validasi, tagihan
     * selisih, setoran, gaji, dan PO/retur yang menunggu persetujuan SPV Regional. Hanya yang punya batas SLA; urut lewat-batas dulu.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function managementQueues(): Collection
    {
        $keys = ['cancellation_approval', 'invoice_approval', 'claim_open', 'handover_confirm', 'payroll_finalize', 'payroll_pay'];

        $po = PurchaseOrder::where('status', 'menunggu_approval_spv');
        $retur = ReturnRequest::where('status', 'diajukan');

        return $this->adminTasks()->filter(fn ($t) => in_array($t['key'], $keys, true))
            ->push($this->fromQuery('po_approval', 'PO outlet menunggu persetujuan SPV Regional', 'clipboard-document-check', $po, 'created_at', ''))
            ->push($this->fromQuery('return_approval', 'Retur outlet menunggu persetujuan SPV Regional', 'arrow-uturn-left', $retur, 'created_at', ''))
            ->filter()
            ->sortBy([['overdue', 'desc'], ['count', 'desc']])
            ->values();
    }

    // ------------------------------------------------------------------
    // Pembantu
    // ------------------------------------------------------------------

    private function fromQuery(string $key, string $label, string $icon, $query, string $oldestColumn, string $url): ?array
    {
        $count = (clone $query)->count();
        $oldest = $count > 0 ? (clone $query)->min($oldestColumn) : null;
        // Item terbaru (id terbesar) — membedakan "ada tugas baru" dari jumlah yang kebetulan sama.
        $marker = $count > 0 ? (string) (clone $query)->max('id') : '';

        return $this->make($key, $label, $icon, $count, $oldest ? Carbon::parse($oldest) : null, $url, $marker);
    }

    private function make(string $key, string $label, string $icon, int $count, ?Carbon $oldest, string $url, string $marker = ''): ?array
    {
        if ($count <= 0) {
            return null;
        }

        $sla = (int) (config("tasks.sla_hours.$key") ?? 24);
        $ageHours = $oldest ? (int) $oldest->diffInHours(now(), false) : 0;

        return [
            'key' => $key,
            'label' => $label,
            'count' => $count,
            'icon' => $icon,
            'url' => $url,
            'oldest' => $oldest,
            'marker' => $marker !== '' ? $marker : ($oldest ? $oldest->toDateString() : ''),
            'age_label' => $oldest ? self::ageLabel($oldest) : null,
            'sla_hours' => $sla,
            'overdue' => $oldest !== null && $ageHours >= $sla,
        ];
    }

    public static function ageLabel(Carbon $since): string
    {
        $minutes = max(0, (int) $since->diffInMinutes(now(), false));

        return match (true) {
            $minutes < 60 => max(1, $minutes).' menit',
            $minutes < 60 * 24 => intdiv($minutes, 60).' jam',
            default => intdiv($minutes, 60 * 24).' hari',
        };
    }
}
