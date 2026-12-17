<?php

namespace App\Services\Scm;

use App\Models\PackingOrder;
use App\Models\Shipment;
use App\Models\ShipmentIncident;
use App\Models\User;
use App\Services\ActivityLogger;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class ShipmentService
{
    /** Alasan menolak paket saat serah terima dari Packing (paket kembali ke antrean QC Packing). */
    public const REJECT_REASONS = [
        'kemasan_rusak' => 'Kemasan rusak / tidak rapi',
        'label_salah' => 'Label / tujuan salah',
        'kardus_tidak_sesuai' => 'Jumlah kardus tidak sesuai',
        'tidak_sesuai_packing_list' => 'Isi tidak sesuai Packing List',
        'lainnya' => 'Lainnya',
    ];

    /** Jenis kendala yang bisa dilaporkan setelah paket diambil. */
    public const INCIDENT_TYPES = [
        'rusak' => 'Paket rusak di jalan',
        'hilang' => 'Paket / kardus hilang',
        'ditunda' => 'Pengiriman tertunda',
        'ditolak_outlet' => 'Ditolak / tidak diterima outlet',
        'lainnya' => 'Lainnya',
    ];

    /** Kendala yang wajib berfoto sebagai bukti. */
    private const PHOTO_REQUIRED = ['rusak'];

    /**
     * SPV Pengiriman mencatat pengiriman pada saat yang sama dengan pengambilan fisik dari Packing, jadi pengiriman
     * langsung berstatus `dalam_perjalanan`. Paket → `handover_pengiriman`, PO → `dikirim`. Jumlah kardus yang diambil
     * disalin dari yang dicatat Packing (SPV sudah mencocokkannya secara fisik di layar).
     */
    public function dispatch(PackingOrder $packingOrder, User $shippedBy, ?string $vendorLogistik, ?string $trackingNo = null): Shipment
    {
        if ($packingOrder->status !== 'qc_lolos') {
            throw new RuntimeException('Packing order ini belum lolos QC, belum bisa dikirim.');
        }

        if ($packingOrder->shipment()->exists()) {
            throw new RuntimeException('Packing order ini sudah punya pengiriman.');
        }

        $outlet = $packingOrder->productionBatch->purchaseOrder?->outlet;

        if (! $outlet) {
            throw new RuntimeException('PO/outlet tujuan tidak ditemukan untuk packing order ini.');
        }

        $vendorLogistik = $vendorLogistik !== null && trim($vendorLogistik) !== '' ? trim($vendorLogistik) : null;
        $trackingNo = $trackingNo !== null && trim($trackingNo) !== '' ? trim($trackingNo) : null;

        $shipment = DB::transaction(function () use ($packingOrder, $shippedBy, $vendorLogistik, $trackingNo, $outlet) {
            // Kunci paket dan periksa ulang — dobel klik "Mulai Pengiriman" tidak boleh membuat dua pengiriman.
            $locked = PackingOrder::whereKey($packingOrder->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'qc_lolos' || $locked->shipment()->exists()) {
                throw new RuntimeException('Packing order ini sudah punya pengiriman.');
            }

            $shipment = Shipment::create([
                'packing_order_id' => $packingOrder->id,
                'outlet_id' => $outlet->id,
                'vendor_logistik' => $vendorLogistik,
                'tracking_no' => $trackingNo,
                'boxes_picked' => $locked->box_count,
                'status' => 'dalam_perjalanan',
                'shipped_by' => $shippedBy->id,
                'shipped_at' => now(),
            ]);

            $packingOrder->update(['status' => 'handover_pengiriman']);
            $packingOrder->productionBatch->purchaseOrder?->update(['status' => 'dikirim']);

            return $shipment;
        });

        ActivityLogger::log('shipment.dispatched', "Mengirim batch {$packingOrder->productionBatch->batch_no} ke {$outlet->name}", $shipment, [
            'vendor' => $vendorLogistik, 'resi' => $trackingNo, 'kardus' => $shipment->boxes_picked,
        ], $shippedBy);

        return $shipment;
    }

    /**
     * Mulai beberapa pengiriman sekaligus (satu ekspedisi membawa beberapa paket). Tiap paket berdiri sendiri: yang
     * gagal (mis. sudah diambil orang lain) tidak membatalkan yang berhasil.
     *
     * @param  array<int, int>  $packingOrderIds
     * @return array{shipments: list<Shipment>, failed: array<int, string>}
     */
    public function dispatchMany(array $packingOrderIds, User $shippedBy, ?string $vendorLogistik, ?string $trackingNo = null): array
    {
        $shipments = [];
        $failed = [];

        foreach (array_unique($packingOrderIds) as $id) {
            try {
                $shipments[] = $this->dispatch(PackingOrder::findOrFail($id), $shippedBy, $vendorLogistik, $trackingNo);
            } catch (RuntimeException $e) {
                $failed[$id] = $e->getMessage();
            }
        }

        return ['shipments' => $shipments, 'failed' => $failed];
    }

    /**
     * Tolak paket saat serah terima dari Packing (sebelum diambil): paket kembali ke antrean QC Packing lewat
     * `PackingOrderService::recall` dengan alasan "Ditolak PT Pengiriman"; keputusan lolos sebelumnya masuk riwayat.
     */
    public function reject(PackingOrder $packingOrder, User $by, string $reason, ?string $note = null): PackingOrder
    {
        if (! array_key_exists($reason, self::REJECT_REASONS)) {
            throw new RuntimeException('Alasan penolakan wajib dipilih.');
        }

        if ($reason === 'lainnya' && trim((string) $note) === '') {
            throw new RuntimeException('Catatan wajib diisi untuk alasan "Lainnya".');
        }

        $detail = self::REJECT_REASONS[$reason].(trim((string) $note) !== '' ? ' — '.trim((string) $note) : '');
        $recalled = app(PackingOrderService::class)->recall($packingOrder, $by, 'ditolak_pengiriman', $detail);

        ActivityLogger::log('shipment.rejected', "Menolak paket batch {$packingOrder->productionBatch->batch_no} saat serah terima: {$detail}", $packingOrder, [
            'batch_no' => $packingOrder->productionBatch->batch_no, 'alasan' => $reason,
        ], $by);

        return $recalled;
    }

    /**
     * Lapor kendala pengiriman (hanya menambah): rusak (foto wajib), hilang, tertunda, ditolak outlet, lainnya.
     * Hanya untuk pengiriman yang sedang di jalan, atau sudah tiba tetapi belum ada invoice penerimaan.
     *
     * @param  array<int, string>  $photoPaths
     */
    public function reportIncident(Shipment $shipment, User $by, string $type, string $note, array $photoPaths = []): ShipmentIncident
    {
        if (! array_key_exists($type, self::INCIDENT_TYPES)) {
            throw new RuntimeException('Jenis kendala wajib dipilih.');
        }

        if (trim($note) === '') {
            throw new RuntimeException('Keterangan kendala wajib diisi.');
        }

        $photoPaths = array_values(array_filter($photoPaths));

        if (in_array($type, self::PHOTO_REQUIRED, true) && $photoPaths === []) {
            throw new RuntimeException('Foto bukti wajib untuk kendala "'.self::INCIDENT_TYPES[$type].'".');
        }

        if (count($photoPaths) > (int) config('qc.max_photos')) {
            throw new RuntimeException('Foto bukti maksimal '.config('qc.max_photos').' lembar.');
        }

        $incident = DB::transaction(function () use ($shipment, $by, $type, $note, $photoPaths) {
            $current = Shipment::whereKey($shipment->id)->lockForUpdate()->firstOrFail();

            if ($current->status === 'terkirim' && $current->deliveryInvoice()->exists()) {
                throw new RuntimeException('Pengiriman ini sudah punya invoice penerimaan; kendala dilaporkan lewat Pusat.');
            }

            return ShipmentIncident::create([
                'shipment_id' => $shipment->id, 'type' => $type, 'note' => trim($note),
                'photo_paths' => $photoPaths ?: null, 'reported_by' => $by->id,
            ]);
        });

        $batchNo = $shipment->packingOrder?->productionBatch?->batch_no;
        ActivityLogger::log('shipment.incident', "Melaporkan kendala pengiriman {$batchNo}: ".self::INCIDENT_TYPES[$type].' — '.trim($note), $shipment, [
            'jenis' => $type, 'foto' => count($photoPaths),
        ], $by);

        return $incident;
    }

    /**
     * Barang tiba di outlet: pengiriman `terkirim`, PO `tiba` (menunggu konfirmasi penerimaan kasir). Dikonfirmasi
     * SPV Pengiriman, atau otomatis oleh kasir outlet saat ia mengonfirmasi penerimaan (`$source` = 'outlet').
     *
     * @param  array<int, string>  $photoPaths
     */
    public function markDelivered(Shipment $shipment, ?User $by = null, ?string $note = null, array $photoPaths = [], string $source = 'spv_pengiriman'): Shipment
    {
        if ($shipment->status !== 'dalam_perjalanan') {
            throw new RuntimeException('Pengiriman ini bukan sedang dalam perjalanan.');
        }

        DB::transaction(function () use ($shipment, $by, $note, $photoPaths, $source) {
            $status = Shipment::whereKey($shipment->id)->lockForUpdate()->value('status');

            if ($status !== 'dalam_perjalanan') {
                throw new RuntimeException('Pengiriman ini bukan sedang dalam perjalanan.');
            }

            $shipment->update([
                'status' => 'terkirim',
                'delivered_at' => now(),
                'delivered_by' => $by?->id,
                'delivered_source' => $source,
                'delivered_note' => $note !== null && trim($note) !== '' ? trim($note) : null,
                'delivered_photo_paths' => array_values(array_filter($photoPaths)) ?: null,
            ]);
            $shipment->packingOrder?->productionBatch?->purchaseOrder?->update(['status' => 'tiba']);
        });

        ActivityLogger::log('shipment.delivered', 'Pengiriman ke '.($shipment->outlet?->name ?? 'outlet').($source === 'outlet' ? ' dikonfirmasi tiba oleh kasir outlet (saat menerima barang)' : ' dikonfirmasi tiba'), $shipment, [
            'sumber' => $source,
        ], $by);

        return $shipment;
    }
}
