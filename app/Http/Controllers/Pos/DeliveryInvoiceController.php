<?php

namespace App\Http\Controllers\Pos;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Pos\Concerns\ResolvesCurrentOutlet;
use App\Models\DeliveryInvoice;
use App\Services\DocumentService;
use App\Services\Pos\DeliveryInvoiceService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * Sisi kasir untuk penerimaan barang: konfirmasi jumlah yang diterima (`store`) dan koreksi setelah Pusat meminta
 * cek ulang (`correct`). Aturan (acuan jumlah kirim dari paket, selisih wajib alasan + foto, sah otomatis bila
 * tanpa selisih) ada di `DeliveryInvoiceService`; validasi Pusat ada di Filament DeliveryInvoiceResource.
 */
class DeliveryInvoiceController extends Controller
{
    use ResolvesCurrentOutlet;

    public function store(Request $request, DeliveryInvoiceService $service, DocumentService $documents)
    {
        $data = $request->validate([
            'invoice_no' => ['required', 'string', 'max:100'],
            'shipment_id' => ['nullable', 'exists:shipments,id'],
            'note' => ['nullable', 'string', 'max:500'],
            'items' => ['required', 'array', 'min:1', 'max:60'],
            'items.*.ingredient_id' => ['required', 'exists:ingredients,id'],
            'items.*.qty_real' => ['required', 'numeric', 'min:0'],
            'items.*.variance_reason' => ['nullable', Rule::in(array_keys(DeliveryInvoiceService::VARIANCE_REASONS))],
            'photos' => ['nullable', 'array', 'max:'.config('penerimaan.max_photos')],
            'photos.*' => ['image', 'max:5120'],
        ], [
            'photos.max' => 'Foto bukti maksimal '.config('penerimaan.max_photos').' lembar.',
            'photos.*.image' => 'Foto bukti harus berupa gambar.',
        ]);

        $uploaded = $documents->uploadMany(
            $request->file('photos', []),
            directory: 'receiving',
            disk: $documents->publicDisk(),
            uploadedBy: Auth::user(),
            collection: 'receiving',
        );
        $paths = $uploaded->pluck('path')->all();

        try {
            $invoice = $service->submit(
                $this->currentOutlet(),
                Auth::user(),
                $data['invoice_no'],
                $data['shipment_id'] ?? null,
                $data['items'],
                $paths,
                $data['note'] ?? null
            );
            $documents->attachTo($uploaded, $invoice);
        } catch (RuntimeException $e) {
            $documents->delete($uploaded);   // ditolak: jangan sisakan foto yatim

            return back()->withErrors(['invoice' => $e->getMessage()]);
        }

        return back()->with('success', $invoice->validation === 'otomatis'
            ? 'Penerimaan dikonfirmasi — jumlah sesuai, stok outlet sudah bertambah.'
            : 'Penerimaan tercatat dan menunggu validasi Pusat.');
    }

    /** Koreksi invoice yang diminta cek ulang oleh Pusat. */
    public function correct(Request $request, DeliveryInvoice $invoice, DeliveryInvoiceService $service, DocumentService $documents)
    {
        abort_unless($invoice->outlet_id === $this->currentOutlet()->id, 403);

        $data = $request->validate([
            'note' => ['nullable', 'string', 'max:500'],
            'items' => ['required', 'array', 'min:1', 'max:60'],
            'items.*.ingredient_id' => ['required', 'exists:ingredients,id'],
            'items.*.qty_real' => ['required', 'numeric', 'min:0'],
            'items.*.variance_reason' => ['nullable', Rule::in(array_keys(DeliveryInvoiceService::VARIANCE_REASONS))],
            'photos' => ['nullable', 'array', 'max:'.config('penerimaan.max_photos')],
            'photos.*' => ['image', 'max:5120'],
        ]);

        $uploaded = $documents->uploadMany(
            $request->file('photos', []),
            directory: 'receiving',
            disk: $documents->publicDisk(),
            uploadedBy: Auth::user(),
            collection: 'receiving',
        );
        $paths = $uploaded->pluck('path')->all();

        try {
            $updated = $service->correct($invoice, Auth::user(), $data['items'], $paths, $data['note'] ?? null);
            $documents->attachTo($uploaded, $updated);
        } catch (RuntimeException $e) {
            $documents->delete($uploaded);

            return back()->withErrors(['invoice' => $e->getMessage()]);
        }

        return back()->with('success', $updated->validation === 'otomatis'
            ? 'Koreksi diterima — jumlah sesuai, penerimaan disahkan otomatis.'
            : 'Koreksi terkirim, menunggu validasi Pusat.');
    }
}
