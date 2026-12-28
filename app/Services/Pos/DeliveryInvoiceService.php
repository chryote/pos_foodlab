<?php

namespace App\Services\Pos;

use App\Models\Company;
use App\Models\DeliveryInvoice;
use App\Models\DeliveryInvoiceItem;
use App\Models\Ingredient;
use App\Models\Outlet;
use App\Models\PurchaseOrder;
use App\Models\ReceivingClaim;
use App\Models\Shipment;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\DocumentService;
use App\Services\Keu\LedgerPostingService;
use App\Services\Scm\ShipmentService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Penerimaan barang di outlet — persetujuan berdasarkan PENGECUALIAN (aturan sementara, lihat docs/Asumsi_Sementara.md):
 *
 *  - Kasir mengonfirmasi jumlah yang benar-benar diterima (`submit`). Jumlah dikirim (acuan) diambil dari isi paket
 *    pengiriman, bukan dari input kasir.
 *  - TANPA selisih → sah otomatis (`validation = otomatis`): stok langsung naik, PO `diterima`.
 *  - KURANG → stok naik sesuai yang ada; kasir wajib alasan + foto; PO `diterima_outlet`; Pusat menetapkan penyelesaian
 *    & penanggung (`approve`) — nilai kekurangan DITAGIHKAN ke PT penanggung (`ReceivingClaim`, diselesaikan lewat
 *    `settleClaim`; penanggung outlet = ditanggung sendiri) — atau meminta cek ulang (`requestRecheck` → kasir `correct`).
 *  - LEBIH → langsung diterima (stok naik penuh, invoice sah otomatis bila tak ada yang kurang); alasan + foto tetap
 *    wajib dan kelebihan ditandai sebagai pemberitahuan — tidak memblokir. Tindak lanjut bila keliru: retur kelebihan stok.
 *  - Invoice manual (tanpa pengiriman SCM) tak punya acuan jumlah → seluruhnya menunggu Pusat, seperti dulu.
 *
 * `delivery_invoice_items.qty_posted` = jumlah per baris yang SUDAH menambah stok outlet; setiap perubahan hanya
 * menerapkan selisih terhadap angka itu (`settleStock`), jadi koreksi tidak pernah menggandakan stok.
 */
class DeliveryInvoiceService
{
    public const VARIANCE_REASONS = [
        'hilang_di_jalan' => 'Kurang / hilang saat pengiriman',
        'rusak' => 'Rusak / pecah / tumpah',
        'kemasan_terbuka' => 'Kemasan terbuka / bocor',
        'salah_kirim' => 'Salah kirim / tidak sesuai surat jalan',
        'kelebihan_kirim' => 'Kelebihan kiriman',
        'lainnya' => 'Lainnya',
    ];

    /** Penanggung selisih kurang (diputuskan Pusat). */
    public const RESPONSIBLE = [
        'packing' => 'PT Packing (salah kemas)',
        'pengiriman' => 'PT Pengiriman (hilang / rusak di jalan)',
        'outlet' => 'Outlet (salah hitung / kehilangan di outlet)',
    ];

    /**
     * Isi paket yang dikirim ke outlet: ingredient_id => jumlah dikemas (acuan jumlah kirim).
     *
     * @return array<int, float>
     */
    public function expected(Shipment $shipment): array
    {
        $shipment->loadMissing('packingOrder.items');

        return $shipment->packingOrder->items->groupBy('ingredient_id')
            ->map(fn ($rows) => (float) $rows->sum('qty_dikemas'))->all();
    }

    /**
     * Kasir mengonfirmasi penerimaan.
     *
     * @param  array<int, array{ingredient_id: int, qty_real: float|int|string, variance_reason?: ?string}>  $items
     * @param  array<int, string>  $photoPaths  path foto bukti di disk `public`
     */
    public function submit(Outlet $outlet, User $by, string $invoiceNo, ?int $shipmentId, array $items, array $photoPaths = [], ?string $note = null): DeliveryInvoice
    {
        $shipment = null;
        $expected = null;

        if ($shipmentId) {
            $shipment = Shipment::find($shipmentId);

            if (! $shipment || $shipment->outlet_id !== $outlet->id) {
                throw new RuntimeException('Pengiriman tidak ditemukan untuk outlet ini.');
            }

            // Barang sudah di tangan kasir = bukti tiba terkuat: pengiriman yang masih 'dalam perjalanan' ikut ditandai tiba (di bawah).
            if (! in_array($shipment->status, ['terkirim', 'dalam_perjalanan'], true)) {
                throw new RuntimeException('Pengiriman ini tidak bisa dikonfirmasi penerimaannya.');
            }

            $expected = $this->expected($shipment);
        }

        $rows = $this->normalizeItems($items, $expected);

        if ($rows === []) {
            throw new RuntimeException('Isi jumlah yang diterima minimal untuk satu bahan.');
        }

        $this->assertVarianceEvidence($rows, $expected, $photoPaths, $note);

        $invoice = DB::transaction(function () use ($outlet, $by, $invoiceNo, $shipment, $rows, $expected, $photoPaths, $note) {
            if ($shipment) {
                // Kunci pengiriman: dua kiriman invoice bersamaan untuk satu pengiriman tidak boleh keduanya lolos.
                $locked = Shipment::whereKey($shipment->id)->lockForUpdate()->first();

                if (DeliveryInvoice::where('shipment_id', $shipment->id)->exists()) {
                    throw new RuntimeException('Pengiriman ini sudah punya invoice penerimaan.');
                }

                if ($locked->status === 'dalam_perjalanan') {
                    app(ShipmentService::class)->markDelivered($locked, $by, 'Ditandai tiba otomatis saat kasir outlet mengonfirmasi penerimaan', [], 'outlet');
                }
            }

            $invoice = DeliveryInvoice::create([
                'outlet_id' => $outlet->id,
                'shipment_id' => $shipment?->id,
                'invoice_no' => $invoiceNo,
                'tanggal' => today(),
                'status' => 'menunggu_approval',
                'photo_paths' => $photoPaths ?: null,
                'variance_note' => $note !== null && trim($note) !== '' ? trim($note) : null,
            ]);

            foreach ($rows as $ingredientId => $row) {
                DeliveryInvoiceItem::create([
                    'delivery_invoice_id' => $invoice->id,
                    'ingredient_id' => $ingredientId,
                    // Acuan kirim dari isi paket; tanpa pengiriman (manual) tidak ada acuan → sama dengan yang diterima.
                    'qty_kirim' => $expected[$ingredientId] ?? $row['qty_real'],
                    'qty_real' => $row['qty_real'],
                    'variance_reason' => $row['variance_reason'],
                ]);
            }

            $invoice->load('items', 'shipment');
            $this->resolveAfterSubmit($invoice);

            return $invoice;
        });

        $variance = $invoice->varianceItems();
        ActivityLogger::log(
            $invoice->validation === 'otomatis' ? 'invoice.auto_validated' : 'invoice.submitted',
            $invoice->validation === 'otomatis'
                ? "Penerimaan {$invoice->invoice_no} di {$outlet->name} sah otomatis (tanpa selisih, stok outlet bertambah)"
                : "Penerimaan {$invoice->invoice_no} di {$outlet->name} menunggu tinjauan Pusat".($variance->isNotEmpty() ? ' ('.$variance->count().' bahan selisih)' : ' (tanpa acuan pengiriman)'),
            $invoice,
            ['invoice_no' => $invoice->invoice_no, 'selisih' => $variance->map(fn ($i) => ['bahan' => $i->ingredient_id, 'selisih' => $i->variance()])->all()],
            $by
        );

        return $invoice;
    }

    /**
     * Pusat memvalidasi invoice yang butuh tinjauan: selisih diterima apa adanya (penanggung wajib bila ada yang
     * kurang → nilai kekurangan menjadi TAGIHAN ke PT penanggung), PO menjadi `diterima` (final).
     */
    public function approve(DeliveryInvoice $invoice, User $admin, ?string $responsible = null, ?string $note = null): void
    {
        if ($invoice->status === 'disetujui') {
            return;
        }

        if ($invoice->status === 'cek_ulang') {
            throw new RuntimeException('Invoice ini sedang menunggu cek ulang dari kasir outlet.');
        }

        $invoice->loadMissing('items', 'shipment');

        if ($invoice->hasShortage() && ! array_key_exists((string) $responsible, self::RESPONSIBLE)) {
            throw new RuntimeException('Pilih penanggung selisih kurang (Packing, Pengiriman, atau Outlet).');
        }

        DB::transaction(function () use ($invoice, $admin, $responsible, $note) {
            $this->lockStatus($invoice, 'menunggu_approval', 'Invoice ini sudah diproses atau berubah status — muat ulang halaman.');
            $invoice->load('items', 'shipment');

            if ($invoice->hasShortage() && ! array_key_exists((string) $responsible, self::RESPONSIBLE)) {
                throw new RuntimeException('Pilih penanggung selisih kurang (Packing, Pengiriman, atau Outlet).');
            }

            $invoice->update([
                'status' => 'disetujui',
                'validation' => 'pusat',
                'approved_by' => $admin->id,
                'approved_at' => now(),
                'responsible' => $invoice->hasShortage() ? $responsible : null,
                'resolution_note' => $note !== null && trim($note) !== '' ? trim($note) : null,
            ]);

            $this->settleStock($invoice);
            $this->poOf($invoice)?->update(['status' => 'diterima']);
            $this->createClaim($invoice, $admin);
            app(LedgerPostingService::class)->postDeliveryInvoice($invoice->fresh(['items.ingredient', 'outlet.company']));
        });

        ActivityLogger::log('invoice.approved', "Menyetujui penerimaan {$invoice->invoice_no} (stok outlet bertambah)".($invoice->responsible ? ' — penanggung selisih: '.self::RESPONSIBLE[$invoice->responsible] : ''), $invoice, [
            'invoice_no' => $invoice->invoice_no, 'penanggung' => $invoice->responsible,
        ], $admin);
    }

    /** Tandai tagihan selisih sudah diselesaikan (dibayar / dipotong oleh PT penanggung). */
    public function settleClaim(ReceivingClaim $claim, User $by, ?string $note = null): ReceivingClaim
    {
        DB::transaction(function () use ($claim, $by, $note) {
            $status = ReceivingClaim::whereKey($claim->id)->lockForUpdate()->value('status');

            if ($status !== 'ditagihkan') {
                throw new RuntimeException('Tagihan ini sudah diselesaikan atau tidak perlu ditagihkan.');
            }

            $claim->update(['status' => 'diselesaikan', 'settled_by' => $by->id, 'settled_at' => now(), 'settle_note' => $note !== null && trim($note) !== '' ? trim($note) : null]);
        });

        $claim->loadMissing('deliveryInvoice');
        ActivityLogger::log('claim.settled', "Tagihan selisih {$claim->deliveryInvoice->invoice_no} diselesaikan".($note ? ': '.trim($note) : ''), $claim, ['nilai' => (float) $claim->amount, 'penanggung' => $claim->responsible], $by);

        return $claim->fresh();
    }

    /** Pusat meminta kasir menghitung ulang dan mengoreksi. */
    public function requestRecheck(DeliveryInvoice $invoice, User $admin, string $note): void
    {
        if (trim($note) === '') {
            throw new RuntimeException('Catatan untuk kasir wajib diisi.');
        }

        DB::transaction(function () use ($invoice, $note) {
            $this->lockStatus($invoice, 'menunggu_approval', 'Invoice ini sudah diproses atau berubah status — muat ulang halaman.');

            $invoice->update(['status' => 'cek_ulang', 'recheck_note' => trim($note), 'recheck_at' => now()]);
        });

        ActivityLogger::log('invoice.recheck_requested', "Meminta cek ulang penerimaan {$invoice->invoice_no}: ".trim($note), $invoice, [], $admin);
    }

    /**
     * Kasir mengoreksi invoice yang diminta cek ulang. Bila setelah koreksi tidak ada selisih (dan ada acuan
     * pengiriman) invoice sah otomatis; jika tidak, kembali menunggu Pusat. Stok hanya diubah sebesar selisihnya.
     *
     * @param  array<int, array{ingredient_id: int, qty_real: float|int|string, variance_reason?: ?string}>  $items
     * @param  array<int, string>  $newPhotoPaths  foto tambahan
     */
    public function correct(DeliveryInvoice $invoice, User $by, array $items, array $newPhotoPaths = [], ?string $note = null): DeliveryInvoice
    {
        if ($invoice->status !== 'cek_ulang') {
            throw new RuntimeException('Hanya invoice yang diminta cek ulang yang bisa dikoreksi.');
        }

        $invoice->loadMissing('items', 'shipment.packingOrder.items');
        $expected = $invoice->shipment ? $this->expected($invoice->shipment) : null;
        $rows = $this->normalizeItems($items, $expected);

        if ($rows === []) {
            throw new RuntimeException('Isi jumlah yang diterima minimal untuk satu bahan.');
        }

        $photos = array_values(array_merge($invoice->photo_paths ?? [], $newPhotoPaths));
        $this->assertVarianceEvidence($rows, $expected, $photos, $note ?? $invoice->variance_note);

        DB::transaction(function () use ($invoice, $rows, $expected, $photos, $note) {
            $this->lockStatus($invoice, 'cek_ulang', 'Invoice ini sudah dikoreksi atau berubah status — muat ulang halaman.');

            foreach ($rows as $ingredientId => $row) {
                $item = $invoice->items->firstWhere('ingredient_id', $ingredientId);

                if ($item) {
                    $item->update(['qty_real' => $row['qty_real'], 'variance_reason' => $row['variance_reason']]);
                } else {
                    DeliveryInvoiceItem::create([
                        'delivery_invoice_id' => $invoice->id,
                        'ingredient_id' => $ingredientId,
                        'qty_kirim' => $expected[$ingredientId] ?? $row['qty_real'],
                        'qty_real' => $row['qty_real'],
                        'variance_reason' => $row['variance_reason'],
                    ]);
                }
            }

            $invoice->update([
                'photo_paths' => $photos ?: null,
                'variance_note' => $note !== null && trim($note) !== '' ? trim($note) : $invoice->variance_note,
            ]);

            $invoice->load('items');
            $this->resolveAfterSubmit($invoice);
        });

        ActivityLogger::log('invoice.corrected', "Kasir mengoreksi penerimaan {$invoice->invoice_no} setelah diminta cek ulang", $invoice, [
            'sah_otomatis' => $invoice->fresh()->validation === 'otomatis',
        ], $by);

        return $invoice->fresh('items');
    }

    /** Hapus foto bukti yatim bila pengiriman invoice ditolak (dipanggil controller). */
    public function discardPhotos(array $paths): void
    {
        $documents = app(DocumentService::class);
        $documents->delete($paths, $documents->publicDisk());
    }

    // ---- internal ---------------------------------------------------------

    /**
     * Rapikan input kasir menjadi [ingredient_id => ['qty_real', 'variance_reason']]. Dengan acuan pengiriman: hanya
     * bahan di paket yang boleh diisi, dan bahan yang tidak disebut dihitung 0 (tidak diterima). Tanpa acuan: hanya
     * bahan dengan jumlah > 0.
     *
     * @return array<int, array{qty_real: float, variance_reason: ?string}>
     */
    private function normalizeItems(array $items, ?array $expected): array
    {
        $rows = [];

        foreach ($items as $item) {
            $id = (int) ($item['ingredient_id'] ?? 0);
            $qty = $item['qty_real'] ?? null;

            if (! is_numeric($qty) || (float) $qty < 0) {
                throw new RuntimeException('Jumlah diterima harus berupa angka 0 atau lebih.');
            }

            if ($expected !== null && ! array_key_exists($id, $expected)) {
                throw new RuntimeException('Ada bahan yang tidak termasuk isi pengiriman ini.');
            }

            $reason = $item['variance_reason'] ?? null;
            $rows[$id] = [
                'qty_real' => (float) ($rows[$id]['qty_real'] ?? 0) + (float) $qty,
                'variance_reason' => $reason ?: ($rows[$id]['variance_reason'] ?? null),
            ];
        }

        if ($expected !== null) {
            foreach ($expected as $id => $qty) {
                $rows[$id] ??= ['qty_real' => 0.0, 'variance_reason' => null];
            }
        } else {
            $rows = array_filter($rows, fn ($r) => $r['qty_real'] > 0);
        }

        return $rows;
    }

    /** Selisih wajib beralasan (per bahan), berfoto (minimal 1), dan 'lainnya' wajib catatan. */
    private function assertVarianceEvidence(array $rows, ?array $expected, array $photos, ?string $note): void
    {
        if ($expected === null) {
            return;
        }

        $tolerance = (float) config('penerimaan.tolerance');
        $names = Ingredient::whereIn('id', array_keys($rows))->pluck('name', 'id');
        $any = false;
        $needsNote = false;

        foreach ($rows as $id => $row) {
            if (abs($row['qty_real'] - $expected[$id]) <= $tolerance + 1e-9) {
                continue;
            }

            $any = true;

            if (! array_key_exists((string) $row['variance_reason'], self::VARIANCE_REASONS)) {
                throw new RuntimeException('Pilih alasan selisih untuk '.($names[$id] ?? 'bahan').'.');
            }

            $needsNote = $needsNote || $row['variance_reason'] === 'lainnya';
        }

        if (! $any) {
            return;
        }

        if ($photos === []) {
            throw new RuntimeException('Ada selisih jumlah — lampirkan foto bukti (minimal 1).');
        }

        if (count($photos) > (int) config('penerimaan.max_photos')) {
            throw new RuntimeException('Foto bukti maksimal '.config('penerimaan.max_photos').' lembar.');
        }

        if ($needsNote && trim((string) $note) === '') {
            throw new RuntimeException('Catatan wajib diisi untuk alasan "Lainnya".');
        }
    }

    /** Setelah kasir mengirim / mengoreksi: sah otomatis bila tanpa pengecualian, jika tidak menunggu Pusat. */
    private function resolveAfterSubmit(DeliveryInvoice $invoice): void
    {
        if ($invoice->needsReview()) {
            $invoice->update(['status' => 'menunggu_approval', 'validation' => null, 'approved_at' => null]);
            $this->settleStock($invoice);
            $this->poOf($invoice)?->update(['status' => 'diterima_outlet']);

            return;
        }

        $invoice->update(['status' => 'disetujui', 'validation' => 'otomatis', 'approved_by' => null, 'approved_at' => now(), 'responsible' => null]);
        $this->settleStock($invoice);
        $this->poOf($invoice)?->update(['status' => 'diterima']);
    }

    /** Jumlah per baris yang seharusnya sudah masuk stok pada keadaan invoice saat ini. */
    private function targetPosted(DeliveryInvoice $invoice, DeliveryInvoiceItem $item): float
    {
        if ($invoice->status === 'disetujui') {
            return (float) $item->qty_real;
        }

        // Menunggu Pusat / cek ulang: barang yang benar-benar diterima sudah masuk stok (kurang maupun lebih).
        // Invoice manual tanpa acuan pengiriman: seluruhnya ditahan sampai Pusat menyetujui.
        return $invoice->shipment_id ? (float) $item->qty_real : 0.0;
    }

    /** Terapkan SELISIH antara jumlah yang seharusnya masuk stok dan `qty_posted` (naik: per lot; turun: koreksi). */
    private function settleStock(DeliveryInvoice $invoice): void
    {
        $lots = app(OutletLotService::class);
        $invoice->load('items', 'shipment.packingOrder.items.lots.lot');

        foreach ($invoice->items as $item) {
            $target = $this->targetPosted($invoice, $item);
            $delta = round($target - (float) $item->qty_posted, 4);

            if (abs($delta) < 0.0001) {
                continue;
            }

            if ($delta > 0) {
                if ($lots->isTracked($item->ingredient_id)) {
                    foreach ($lots->invoiceChunks($invoice, $item->ingredient_id, $delta) as $chunk) {
                        $lots->increase($invoice->outlet_id, $item->ingredient_id, $chunk['qty'], $chunk['lot_no'], 'pengiriman',
                            $chunk['expiry'] ? Carbon::parse($chunk['expiry']) : null, $chunk['warehouse_lot_id'], $invoice->id, now());
                    }
                } else {
                    $lots->increase($invoice->outlet_id, $item->ingredient_id, $delta);
                }
            } else {
                $lots->decrease($invoice->outlet_id, $item->ingredient_id, -$delta);
            }

            StockMovement::create([
                'outlet_id' => $invoice->outlet_id,
                'ingredient_id' => $item->ingredient_id,
                'type' => $delta > 0 ? 'masuk_invoice' : 'koreksi_invoice',
                'qty' => $delta,
                'ref_type' => 'delivery_invoices',
                'ref_id' => $invoice->id,
                'created_at' => now(),
            ]);

            $item->update(['qty_posted' => $target]);
        }

        if (! $invoice->stock_posted_at && $invoice->items->contains(fn ($i) => (float) $i->qty_posted > 0)) {
            $invoice->update(['stock_posted_at' => now()]);
        }
    }

    /**
     * Kekurangan bernilai → tagihan ke PT penanggung (packing / pengiriman). Penanggung outlet = ditanggung outlet
     * sendiri (status `ditanggung_outlet`, tidak ada yang ditagih). Tanpa kekurangan bernilai (mis. harga Rp0) → tanpa tagihan.
     */
    private function createClaim(DeliveryInvoice $invoice, User $admin): void
    {
        $amount = $invoice->shortageValue();

        if (! $invoice->responsible || $amount <= 0 || ReceivingClaim::where('delivery_invoice_id', $invoice->id)->exists()) {
            return;
        }

        $company = $invoice->responsible === 'outlet'
            ? $invoice->outlet?->company_id
            : Company::idForOperationalRole((string) $invoice->responsible);

        ReceivingClaim::create([
            'delivery_invoice_id' => $invoice->id,
            'responsible' => $invoice->responsible,
            'company_id' => $company,
            'amount' => $amount,
            'status' => $invoice->responsible === 'outlet' ? 'ditanggung_outlet' : 'ditagihkan',
            'created_by' => $admin->id,
        ]);
    }

    private function poOf(DeliveryInvoice $invoice): ?PurchaseOrder
    {
        $invoice->loadMissing('shipment.packingOrder.productionBatch.purchaseOrder');

        return $invoice->shipment?->packingOrder?->productionBatch?->purchaseOrder;
    }

    private function lockStatus(DeliveryInvoice $invoice, string $expected, string $message): void
    {
        $status = DeliveryInvoice::whereKey($invoice->id)->lockForUpdate()->value('status');

        if ($status !== $expected) {
            throw new RuntimeException($message);
        }
    }
}
