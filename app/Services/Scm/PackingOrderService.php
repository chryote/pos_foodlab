<?php

namespace App\Services\Scm;

use App\Models\Company;
use App\Models\PackingOrder;
use App\Models\ProductionBatch;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Models\WarehouseStockMovement;
use App\Services\ActivityLogger;
use App\Support\QcChecklist;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class PackingOrderService
{
    public const MAX_BOXES = 30;

    public const QC_FAIL_REASONS = [
        'kemasan_rusak' => 'Kemasan rusak / bocor',
        'jumlah_tidak_sesuai' => 'Jumlah tidak sesuai',
        'label_salah' => 'Label / tanggal salah',
        'produk_cacat' => 'Produk cacat / tidak layak',
        'lainnya' => 'Lainnya',
    ];

    /** Alasan menarik paket yang sudah lolos QC kembali ke antrean QC. */
    public const RECALL_REASONS = [
        'label_salah' => 'Label / tanggal salah',
        'kemasan_rusak' => 'Kemasan rusak / tidak rapi',
        'jumlah_tidak_sesuai' => 'Jumlah / isi tidak sesuai',
        'ditolak_pengiriman' => 'Ditolak PT Pengiriman saat serah terima',
        'lainnya' => 'Lainnya',
    ];

    /** Alasan jumlah kemas di bawah hasil produksi batch (wajib bila ada bahan yang dikemas kurang). */
    public const SHORTFALL_REASONS = [
        'kemasan_kurang' => 'Kemasan / bahan kemas kurang',
        'barang_rusak' => 'Sebagian barang rusak / tidak layak kemas',
        'salah_hitung' => 'Selisih hitung dengan hasil produksi',
        'lainnya' => 'Lainnya',
    ];

    /** Kemas ulang paling banyak 2x - setelah itu wajib dimusnahkan dan diproduksi ulang. */
    public const MAX_REPACK = 2;

    public function __construct(private WarehouseLotService $lots) {}

    /**
     * Paket menunggu dikemas dibuat OTOMATIS begitu batch pesanan / dari-stok selesai (dipanggil `ProductionBatchService`),
     * tanpa pengemas — `packed_by` baru diisi saat hasil kemas dicatat. Idempoten: sudah ada → dikembalikan apa adanya;
     * batch produksi stok tidak pernah dikemas (null).
     */
    public function ensureFor(ProductionBatch $batch): ?PackingOrder
    {
        if ($batch->kind === 'stok') {
            return null;
        }

        $packing = DB::transaction(function () use ($batch) {
            // Kunci batch lalu periksa ulang — dua pemanggil bersamaan tidak boleh membuat dua paket.
            $locked = ProductionBatch::whereKey($batch->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'selesai') {
                throw new RuntimeException('Batch produksi belum selesai, belum bisa dikemas.');
            }

            if ($existing = $locked->packingOrder()->first()) {
                return $existing;
            }

            $created = PackingOrder::create(['production_batch_id' => $batch->id, 'status' => 'menunggu']);
            $created->wasRecentlyCreated = true;

            return $created;
        });

        if ($packing->wasRecentlyCreated) {
            ActivityLogger::log('packing.created', "Paket batch {$batch->batch_no} dibuat otomatis (menunggu dikemas)", $packing, ['batch_no' => $batch->batch_no]);
        }

        return $packing;
    }

    /**
     * Daftar ambil paket MENUNGGU: jumlah per bahan yang akan dikemas (terkecil dari hasil batch dan pesanan PO) beserta
     * lot yang akan terpakai menurut FEFO — pratinjau, stok tidak berubah. Petugas mengambil fisik dari lot yang sama.
     *
     * @return list<array{ingredient_id: int, name: string, code: ?string, unit: string, qty: float, lots: list<array{lot_no: string, expiry: ?string, qty: float}>, short: float}>
     */
    public function pickList(PackingOrder $packing): array
    {
        $batch = $packing->productionBatch->loadMissing('items.ingredient', 'purchaseOrder.items');
        $produksi = Company::firstForOperationalRole('produksi');
        $ordered = $batch->purchaseOrder?->items->mapWithKeys(fn ($i) => [$i->ingredient_id => (float) ($i->qty_disetujui ?? $i->qty_diminta)]);

        return $batch->items->groupBy('ingredient_id')->map(function ($rows) use ($ordered, $produksi) {
            $first = $rows->first();
            $produced = (float) $rows->sum('qty_dihasilkan');
            $qty = $ordered && $ordered->has($first->ingredient_id) ? min($produced, $ordered[$first->ingredient_id]) : $produced;
            $preview = $produksi ? $this->lots->previewConsume($produksi->id, $first->ingredient_id, $qty) : ['rows' => [], 'short' => $qty];

            return [
                'ingredient_id' => $first->ingredient_id,
                'name' => $first->ingredient->name,
                'code' => $first->ingredient->code,
                'unit' => $first->ingredient->unit,
                'qty' => $qty,
                'lots' => $preview['rows'],
                'short' => $preview['short'],
            ];
        })->values()->all();
    }

    /**
     * Kompatibilitas: paket kini dibuat otomatis, jadi ini hanya memastikan paketnya ada dan mengembalikannya
     * (tidak lagi gagal bila sudah ada). Tidak mencatat pengemas — itu diisi saat `pack()`.
     */
    public function start(ProductionBatch $batch, ?User $by = null): PackingOrder
    {
        if ($batch->status !== 'selesai') {
            throw new RuntimeException('Batch produksi belum selesai, belum bisa dikemas.');
        }

        if ($batch->kind === 'stok') {
            throw new RuntimeException('Batch produksi stok masuk ke gudang dan tidak dikemas — kemas dari PO.');
        }

        return $this->ensureFor($batch);
    }

    /**
     * Catat hasil kemas. Aturan: hanya bahan hasil batch; jumlah 0 s.d. hasil batch DAN ≤ pesanan PO; minimal satu
     * bahan > 0. Bila ada bahan yang dikemas KURANG dari hasil batch (termasuk yang tidak dikemas), alasan wajib dan
     * — secara bawaan — PO susulan dibuat otomatis untuk selisihnya (sisa barang tetap di gudang sebagai stok bebas).
     *
     * @param  array<int, array{ingredient_id: int, qty_dikemas: float|int|string}>  $itemsPacked
     * @param  ?User  $by  pengemas yang mencatat (bawaan: pembuat paket)
     * @param  ?string  $shortfallReason  wajib bila ada bahan dikemas kurang dari hasil batch
     * @param  bool  $createBackorder  buat PO susulan otomatis untuk kekurangannya
     */
    public function pack(PackingOrder $packingOrder, array $itemsPacked, ?User $by = null, ?string $shortfallReason = null, bool $createBackorder = true, ?string $shortfallNote = null): PackingOrder
    {
        if ($packingOrder->status !== 'menunggu') {
            throw new RuntimeException('Packing order ini sudah dikemas sebelumnya.');
        }

        if (empty($itemsPacked)) {
            throw new RuntimeException('Minimal 1 item hasil kemas harus diisi.');
        }

        $companyProduksi = Company::firstForOperationalRole('produksi');

        if (! $companyProduksi) {
            throw new RuntimeException('PT Produksi belum terdaftar di sistem (companies.type=produksi).');
        }

        $batch = $packingOrder->productionBatch->load('items.ingredient');
        $po = $batch->purchaseOrder;

        // Hasil batch per bahan = batas atas jumlah kemas.
        $produced = [];
        $names = [];

        foreach ($batch->items as $bi) {
            $produced[$bi->ingredient_id] = ($produced[$bi->ingredient_id] ?? 0) + (float) $bi->qty_dihasilkan;
            $names[$bi->ingredient_id] = $bi->ingredient->name;
        }

        $ordered = $po
            ? $po->items->load('ingredient')->mapWithKeys(fn ($i) => [$i->ingredient_id => ['qty' => (float) ($i->qty_disetujui ?? $i->qty_diminta), 'name' => $i->ingredient->name]])
            : collect();

        $packed = [];

        foreach ($itemsPacked as $item) {
            $id = (int) ($item['ingredient_id'] ?? 0);
            $qty = $item['qty_dikemas'] ?? null;
            $name = $names[$id] ?? $ordered[$id]['name'] ?? "#{$id}";

            if (! is_numeric($qty) || (float) $qty < 0) {
                throw new RuntimeException("Jumlah kemas {$name} harus berupa angka 0 atau lebih.");
            }

            if ($po && ! $ordered->has($id)) {
                throw new RuntimeException('Bahan yang dikemas tidak ada di PO '.$po->po_no.'.');
            }

            if (! array_key_exists($id, $produced)) {
                throw new RuntimeException("{$name} bukan hasil batch {$batch->batch_no}, tidak bisa dikemas dari paket ini.");
            }

            $packed[$id] = ($packed[$id] ?? 0) + (float) $qty;

            if ($po && $packed[$id] > $ordered[$id]['qty'] + 1e-9) {
                throw new RuntimeException("Jumlah kemas {$name} melebihi pesanan (maksimal ".$this->fmt($ordered[$id]['qty']).').');
            }

            if ($packed[$id] > $produced[$id] + 1e-9) {
                throw new RuntimeException("Jumlah kemas {$name} melebihi hasil produksi batch (maksimal ".$this->fmt($produced[$id]).').');
            }
        }

        if (array_sum($packed) <= 0) {
            throw new RuntimeException('Minimal satu bahan harus dikemas lebih dari 0.');
        }

        // Kurang dari hasil batch = kekurangan kemas (bahan yang tidak disebut dihitung 0).
        $shortfalls = [];

        foreach ($produced as $id => $made) {
            $short = round($made - ($packed[$id] ?? 0), 4);

            if ($short > 0.0001) {
                $shortfalls[$id] = $short;
            }
        }

        $shortfallNote = trim((string) $shortfallNote);

        if ($shortfalls !== []) {
            if (! $shortfallReason || ! array_key_exists($shortfallReason, self::SHORTFALL_REASONS)) {
                throw new RuntimeException('Ada bahan yang dikemas kurang dari hasil produksi — pilih alasan kekurangan.');
            }

            if ($shortfallReason === 'lainnya' && $shortfallNote === '') {
                throw new RuntimeException('Keterangan wajib diisi untuk alasan "Lainnya".');
            }
        }

        $backorder = null;

        DB::transaction(function () use ($packingOrder, $packed, $shortfalls, $shortfallReason, $shortfallNote, $createBackorder, $by, $companyProduksi, $po, &$backorder) {
            // Kunci paket dan periksa ulang — dobel klik / halaman basi tidak boleh memotong stok dua kali.
            $status = PackingOrder::whereKey($packingOrder->id)->lockForUpdate()->value('status');

            if ($status !== 'menunggu') {
                throw new RuntimeException('Packing order ini sudah dikemas sebelumnya.');
            }

            foreach ($packed as $ingredientId => $qty) {
                if ($qty <= 0) {
                    continue;
                }

                $item = $packingOrder->items()->create(['ingredient_id' => $ingredientId, 'qty_dikemas' => $qty]);

                // Bahan jadi yang dikemas keluar dari gudang PT Produksi secara FEFO
                // (kedaluwarsa terdekat dulu); lot yang terpakai dicatat per item
                // supaya tanggal kedaluwarsa ikut ke dokumen pengiriman.
                foreach ($this->lots->consume($companyProduksi->id, $ingredientId, $qty, false, $packingOrder->production_batch_id) as $alloc) {
                    $item->lots()->create([
                        'warehouse_stock_lot_id' => $alloc['lot']->id,
                        'qty' => $alloc['qty'],
                        'expiry_date' => $alloc['lot']->expiry_date,
                    ]);
                }

                WarehouseStockMovement::create([
                    'company_id' => $companyProduksi->id,
                    'ingredient_id' => $ingredientId,
                    'type' => 'keluar_ke_packing',
                    'qty' => -$qty,
                    'ref_type' => 'packing_orders',
                    'ref_id' => $packingOrder->id,
                    'created_at' => now(),
                ]);
            }

            $packingOrder->update([
                'status' => 'dikemas',
                'packed_at' => now(),
                'packed_by' => $by?->id ?? $packingOrder->packed_by,
                'shortfall_reason' => $shortfalls ? $shortfallReason : null,
                'shortfall_note' => $shortfalls && $shortfallNote !== '' ? $shortfallNote : null,
            ]);

            if ($shortfalls && $createBackorder && $po) {
                $backorder = PurchaseOrder::create([
                    'outlet_id' => $po->outlet_id,
                    'po_no' => PurchaseOrder::generatePoNo(),
                    'status' => 'disetujui_spv',   // kelanjutan PO yang sudah disetujui — tanpa approval Regional ulang
                    'source' => 'susulan',
                    'parent_po_id' => $po->id,
                    'approved_by' => $by?->id ?? $packingOrder->packed_by,
                    'approved_at' => now(),
                ]);

                foreach ($shortfalls as $ingredientId => $short) {
                    $backorder->items()->create([
                        'ingredient_id' => $ingredientId,
                        'qty_diminta' => $short,
                        'qty_disetujui' => $short,
                        'unit_price' => $po->items->firstWhere('ingredient_id', $ingredientId)?->unit_price,   // harga PO asal
                    ]);
                }
            }
        });

        ActivityLogger::log('packing.packed', 'Mengemas batch '.$batch->batch_no, $packingOrder, [
            'items' => count(array_filter($packed, fn ($q) => $q > 0)),
            'kekurangan' => $shortfalls ? self::SHORTFALL_REASONS[$shortfallReason] : null,
        ], $by);

        if ($backorder) {
            ActivityLogger::log('packing.backorder', "Membuat PO susulan {$backorder->po_no} untuk kekurangan kemas {$batch->batch_no}", $backorder, ['po_asal' => $po->po_no], $by);
        }

        return $packingOrder->fresh('items.ingredient');
    }

    /**
     * QC lolos memajukan status PO induk ke 'dikemas' (paket resmi siap serah
     * terima ke PT Pengiriman - lihat Fase 5). QC gagal masuk karantina: alasan
     * wajib, lalu SPV Packing memutuskan kemas ulang atau musnahkan
     * (`repack()` / `destroy()`).
     */
    public function qc(PackingOrder $packingOrder, User $qcBy, bool $passed, ?string $note, ?string $failReason = null, array $photoPaths = [], array $checklist = [], ?string $handoverNote = null, ?int $boxCount = null): PackingOrder
    {
        if ($packingOrder->status !== 'dikemas') {
            throw new RuntimeException('Packing order ini belum dikemas, belum bisa di-QC.');
        }

        if (! $passed) {
            if (! $failReason || ! array_key_exists($failReason, self::QC_FAIL_REASONS)) {
                throw new RuntimeException('Alasan QC gagal wajib dipilih.');
            }

            if ($failReason === 'lainnya' && trim((string) $note) === '') {
                throw new RuntimeException('Catatan wajib diisi untuk alasan "Lainnya".');
            }
        }

        // Bukti QC: setiap keputusan wajib berfoto; QC lolos wajib mencentang SEMUA poin daftar periksa.
        $photoPaths = array_values(array_filter($photoPaths));

        if ($photoPaths === []) {
            throw new RuntimeException('Foto bukti QC wajib dilampirkan (minimal 1).');
        }

        if (count($photoPaths) > (int) config('qc.max_photos')) {
            throw new RuntimeException('Foto bukti QC maksimal '.config('qc.max_photos').' lembar.');
        }

        if ($passed && QcChecklist::missing($checklist) !== []) {
            throw new RuntimeException('Semua poin daftar periksa QC harus dicentang sebelum paket dinyatakan lolos.');
        }

        if ($passed && $boxCount !== null && ($boxCount < 1 || $boxCount > self::MAX_BOXES)) {
            throw new RuntimeException('Jumlah kardus harus antara 1 dan '.self::MAX_BOXES.'.');
        }

        $handoverNote = $passed && trim((string) $handoverNote) !== '' ? trim((string) $handoverNote) : null;

        DB::transaction(function () use ($packingOrder, $qcBy, $passed, $note, $failReason, $photoPaths, $checklist, $handoverNote, $boxCount) {
            $this->lockStatus($packingOrder, 'dikemas', 'Paket ini sudah di-QC atau berubah status — muat ulang halaman.');

            $packingOrder->update([
                'status' => $passed ? 'qc_lolos' : 'qc_gagal',
                'qc_by' => $qcBy->id,
                'qc_note' => $note,
                'qc_fail_reason' => $passed ? $packingOrder->qc_fail_reason : $failReason,
                'qc_failed_at' => $passed ? $packingOrder->qc_failed_at : now(),
                'qc_passed_at' => $passed ? now() : $packingOrder->qc_passed_at,
                'qc_checklist' => $passed ? array_values($checklist) : $packingOrder->qc_checklist,
                'qc_photo_paths' => $photoPaths,
                'qc_fail_photo_paths' => $passed ? $packingOrder->qc_fail_photo_paths : $photoPaths,
                'handover_note' => $passed ? $handoverNote : $packingOrder->handover_note,
                'box_count' => $passed ? ($boxCount ?? $packingOrder->box_count) : $packingOrder->box_count,
                'qc_addenda' => $passed ? null : $packingOrder->qc_addenda,   // QC baru = bukti baru; tambahan lama sudah masuk riwayat bila ditarik
            ]);

            if ($passed) {
                $packingOrder->productionBatch->purchaseOrder?->update(['status' => 'dikemas']);
            }
        });

        $batchNo = $packingOrder->productionBatch->batch_no;
        ActivityLogger::log(
            $passed ? 'packing.qc_passed' : 'packing.qc_failed',
            ($passed ? 'QC lolos' : 'QC gagal')." batch {$batchNo}".(! $passed ? ' ('.self::QC_FAIL_REASONS[$failReason].')' : '').($note ? ": {$note}" : ''),
            $packingOrder,
            ['batch_no' => $batchNo, 'catatan' => $note, 'alasan' => $failReason],
            $qcBy
        );

        return $packingOrder->fresh();
    }

    /**
     * Tambah foto dan/atau catatan koreksi pada paket yang sudah LOLOS QC dan belum diambil Pengiriman. Hanya
     * MENAMBAH (bukti lama tidak dihapus/ditimpa); tiap tambahan tercatat waktu dan pelakunya.
     *
     * @param  array<int, string>  $photoPaths
     */
    public function addEvidence(PackingOrder $packingOrder, User $by, array $photoPaths = [], ?string $note = null): PackingOrder
    {
        $photoPaths = array_values(array_filter($photoPaths));
        $note = trim((string) $note);

        if ($photoPaths === [] && $note === '') {
            throw new RuntimeException('Isi catatan atau lampirkan minimal satu foto.');
        }

        if (count($photoPaths) > (int) config('qc.max_photos')) {
            throw new RuntimeException('Maksimal '.config('qc.max_photos').' foto per tambahan.');
        }

        DB::transaction(function () use ($packingOrder, $by, $photoPaths, $note) {
            $current = $this->lockStatus($packingOrder, 'qc_lolos', 'Paket ini tidak lagi berstatus lolos QC — muat ulang halaman.');

            if ($current->shipment()->exists()) {
                throw new RuntimeException('Paket sudah diambil PT Pengiriman, bukti tidak bisa ditambah lagi.');
            }

            $existing = count($current->qc_photo_paths ?? []) + array_sum(array_map(fn ($a) => count($a['photos'] ?? []), $current->qc_addenda ?? []));

            if ($existing + count($photoPaths) > (int) config('qc.max_total_photos')) {
                throw new RuntimeException('Total foto paket ini maksimal '.config('qc.max_total_photos').' lembar.');
            }

            $addenda = $current->qc_addenda ?? [];
            $addenda[] = ['at' => now()->toIso8601String(), 'by' => $by->id, 'note' => $note !== '' ? $note : null, 'photos' => $photoPaths];
            $packingOrder->update(['qc_addenda' => $addenda]);
        });

        $batchNo = $packingOrder->productionBatch->batch_no;
        ActivityLogger::log('packing.evidence_added', "Menambah bukti QC batch {$batchNo}".($note !== '' ? ": {$note}" : '').($photoPaths ? ' ('.count($photoPaths).' foto)' : ''), $packingOrder, ['batch_no' => $batchNo, 'foto' => count($photoPaths)], $by);

        return $packingOrder->fresh();
    }

    /**
     * Tarik paket yang sudah LOLOS QC kembali ke antrean QC (label salah, ketahuan rusak, dst.) — hanya selama
     * belum diambil Pengiriman. Stok tidak berubah; PO kembali ke 'diproses_produksi'; hasil QC lolos dibatalkan
     * (QC ulang wajib berfoto lagi). Alasan tercatat di log aktivitas dan catatan QC.
     */
    public function recall(PackingOrder $packingOrder, User $by, string $reason, ?string $note = null): PackingOrder
    {
        if (! array_key_exists($reason, self::RECALL_REASONS)) {
            throw new RuntimeException('Alasan penarikan wajib dipilih.');
        }

        if ($reason === 'lainnya' && trim((string) $note) === '') {
            throw new RuntimeException('Catatan wajib diisi untuk alasan "Lainnya".');
        }

        DB::transaction(function () use ($packingOrder, $by, $reason, $note) {
            // Pengiriman mengunci baris paket yang sama saat mengambil — salah satu pasti menang.
            $current = $this->lockStatus($packingOrder, 'qc_lolos', 'Paket ini tidak lagi berstatus lolos QC (mungkin sudah diambil Pengiriman) — muat ulang halaman.');

            if ($current->shipment()->exists()) {
                throw new RuntimeException('Paket sudah diambil PT Pengiriman, tidak bisa ditarik.');
            }

            $history = $current->qc_history ?? [];
            $history[] = [
                'at' => now()->toIso8601String(), 'by' => $by->id, 'reason' => $reason, 'note' => trim((string) $note) !== '' ? trim((string) $note) : null,
                'photos' => array_values(array_merge($current->qc_photo_paths ?? [], ...array_column($current->qc_addenda ?? [], 'photos'))),
                'box_count' => $current->box_count, 'checklist' => $current->qc_checklist,
            ];

            $packingOrder->update([
                'status' => 'dikemas',
                'qc_history' => $history,
                'qc_addenda' => null,
                'qc_passed_at' => null,
                'qc_checklist' => null,
                'handover_note' => null,
                'qc_note' => 'Ditarik kembali ke QC: '.self::RECALL_REASONS[$reason].(trim((string) $note) !== '' ? ' — '.trim((string) $note) : ''),
                'packed_at' => now(),   // antrean QC ulang dihitung dari sekarang
            ]);

            $packingOrder->productionBatch->purchaseOrder?->update(['status' => 'diproses_produksi']);
        });

        $batchNo = $packingOrder->productionBatch->batch_no;
        ActivityLogger::log('packing.recalled', "Menarik paket batch {$batchNo} kembali ke QC: ".self::RECALL_REASONS[$reason].($note ? " — {$note}" : ''), $packingOrder, ['batch_no' => $batchNo, 'alasan' => $reason], $by);

        return $packingOrder->fresh();
    }

    /**
     * Kemas ulang paket QC gagal (maks. 2x). Stok gudang TIDAK dipotong lagi -
     * barang sudah keluar saat kemas pertama; paket kembali ke antrean QC.
     */
    public function repack(PackingOrder $packingOrder, User $by, ?string $note = null): PackingOrder
    {
        if ($packingOrder->status !== 'qc_gagal') {
            throw new RuntimeException('Hanya paket QC gagal yang bisa dikemas ulang.');
        }

        if ($packingOrder->repack_count >= self::MAX_REPACK) {
            throw new RuntimeException('Sudah dikemas ulang '.self::MAX_REPACK.'x. Paket ini harus dimusnahkan dan diproduksi ulang.');
        }

        DB::transaction(function () use ($packingOrder, $by, $note) {
            $current = $this->lockStatus($packingOrder, 'qc_gagal', 'Paket ini sudah ditindaklanjuti atau berubah status — muat ulang halaman.');

            if ($current->repack_count >= self::MAX_REPACK) {
                throw new RuntimeException('Sudah dikemas ulang '.self::MAX_REPACK.'x. Paket ini harus dimusnahkan dan diproduksi ulang.');
            }

            $packingOrder->update([
                'status' => 'dikemas',
                'repack_count' => $current->repack_count + 1,
                'disposition' => 'kemas_ulang',
                'disposition_by' => $by->id,
                'disposition_at' => now(),
                'disposition_note' => $note ?: null,
                'packed_at' => now(),
            ]);
        });

        $batchNo = $packingOrder->productionBatch->batch_no;
        ActivityLogger::log('packing.repacked', "Kemas ulang batch {$batchNo} (ke-{$packingOrder->repack_count})".($note ? ": {$note}" : ''), $packingOrder, ['batch_no' => $batchNo], $by);

        return $packingOrder->fresh();
    }

    /**
     * Musnahkan paket QC gagal: batch ditandai dimusnahkan dan PO kembali ke
     * Order Masuk (produksi ulang, tanpa approval ulang SPV Regional). Stok
     * gudang tidak berubah - barang sudah keluar saat dikemas.
     */
    public function destroy(PackingOrder $packingOrder, User $by, string $note): PackingOrder
    {
        if ($packingOrder->status !== 'qc_gagal') {
            throw new RuntimeException('Hanya paket QC gagal yang bisa dimusnahkan.');
        }

        if (trim($note) === '') {
            throw new RuntimeException('Keterangan pemusnahan wajib diisi.');
        }

        DB::transaction(function () use ($packingOrder, $by, $note) {
            $this->lockStatus($packingOrder, 'qc_gagal', 'Paket ini sudah ditindaklanjuti atau berubah status — muat ulang halaman.');

            $packingOrder->update([
                'status' => 'dimusnahkan',
                'disposition' => 'dimusnahkan',
                'disposition_by' => $by->id,
                'disposition_at' => now(),
                'disposition_note' => $note,
            ]);

            $batch = $packingOrder->productionBatch;
            $batch->update(['status' => 'dimusnahkan', 'cancelled_at' => now(), 'cancelled_by' => $by->id, 'cancel_reason' => 'qc_gagal']);
            $batch->purchaseOrder?->update(['status' => 'disetujui_spv']);
        });

        $batchNo = $packingOrder->productionBatch->batch_no;
        ActivityLogger::log('packing.destroyed', "Memusnahkan paket batch {$batchNo}, PO diproduksi ulang: {$note}", $packingOrder, ['batch_no' => $batchNo], $by);

        return $packingOrder->fresh();
    }

    /** Kunci baris paket dan pastikan statusnya masih `$expected`; kembalikan baris terkini. */
    private function lockStatus(PackingOrder $packingOrder, string $expected, string $message): PackingOrder
    {
        $current = PackingOrder::whereKey($packingOrder->id)->lockForUpdate()->firstOrFail();

        if ($current->status !== $expected) {
            throw new RuntimeException($message);
        }

        return $current;
    }

    private function fmt(float $v): string
    {
        return rtrim(rtrim(number_format($v, 4, ',', '.'), '0'), ',');
    }
}
