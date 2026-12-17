<?php

namespace App\Http\Controllers\Pos;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Pos\Concerns\ResolvesCurrentOutlet;
use App\Models\Shift;
use App\Services\Kas\ExpenseService;
use App\Support\QcPhotos;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * Pengeluaran dibayar dari laci kasir (konsep kas disetujui 2026-10-02): foto nota wajib, dibatasi per transaksi dan per shift.
 *  - store()         : pengeluaran lain (gas, kebersihan, transport, lain-lain), tanpa stok.
 *  - storePurchase() : belanja bahan (2026-10-04) — nota + foto barang wajib, satu nominal total untuk banyak bahan, stok ikut bertambah.
 * Foto disimpan di disk privat (dikompres); aturan batas dan penambahan stok ada di ExpenseService.
 */
class ExpenseController extends Controller
{
    use ResolvesCurrentOutlet;

    public function store(Request $request, ExpenseService $service)
    {
        $data = $request->validate([
            'category' => ['required', Rule::in(config('kas.expense_categories_manual'))],
            'nominal' => ['required', 'numeric', 'min:1'],
            'note' => ['nullable', 'string', 'max:255'],
            'photo' => ['required', 'image', 'max:5120'],
        ], [
            'category.required' => 'Pilih kategori pengeluaran.',
            'category.in' => 'Kategori tidak dikenal. Untuk membeli bahan pakai "Belanja bahan".',
            'photo.required' => 'Foto bukti nota wajib dilampirkan.',
        ]);

        $shift = $this->openShift();

        if (! $shift) {
            return back()->withErrors(['nominal' => 'Shift belum dibuka.']);
        }

        $photo = QcPhotos::compress([$request->file('photo')->store('expenses', QcPhotos::DISK)])[0];

        try {
            $service->record($this->currentOutlet(), Auth::user(), $shift, $data['category'], (float) $data['nominal'], $data['note'] ?? null, $photo);
        } catch (RuntimeException $e) {
            QcPhotos::delete([$photo]);

            return back()->withErrors(['nominal' => $e->getMessage()]);
        }

        return back()->with('success', 'Pengeluaran tercatat.');
    }

    public function storePurchase(Request $request, ExpenseService $service)
    {
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.ingredient_id' => ['required', 'integer', 'exists:ingredients,id'],
            'items.*.qty' => ['required', 'numeric', 'min:0.01'],
            'items.*.expiry_date' => ['nullable', 'date'],
            'nominal' => ['required', 'numeric', 'min:1'],
            'note' => ['nullable', 'string', 'max:255'],
            'photo_nota' => ['required', 'image', 'max:5120'],
            'photo_goods' => ['required', 'image', 'max:5120'],
        ], [
            'items.required' => 'Pilih minimal satu bahan yang dibeli.',
            'items.*.qty.min' => 'Jumlah tiap bahan harus lebih dari 0.',
            'photo_nota.required' => 'Foto nota wajib dilampirkan.',
            'photo_goods.required' => 'Foto barang yang dibeli wajib dilampirkan.',
        ]);

        $shift = $this->openShift();

        if (! $shift) {
            return back()->withErrors(['nominal' => 'Shift belum dibuka.']);
        }

        [$nota, $goods] = QcPhotos::compress([
            $request->file('photo_nota')->store('expenses', QcPhotos::DISK),
            $request->file('photo_goods')->store('expenses', QcPhotos::DISK),
        ]);

        try {
            $service->recordPurchase($this->currentOutlet(), Auth::user(), $shift, (float) $data['nominal'], $data['items'], $data['note'] ?? null, $nota, $goods);
        } catch (RuntimeException $e) {
            QcPhotos::delete([$nota, $goods]);

            return back()->withErrors(['purchase' => $e->getMessage()]);
        }

        return back()->with('success', 'Belanja bahan tercatat dan stok bertambah.');
    }

    private function openShift(): ?Shift
    {
        return Shift::where('outlet_id', $this->currentOutlet()->id)
            ->where('kasir_id', Auth::id())
            ->where('status', 'berjalan')
            ->first();
    }
}
