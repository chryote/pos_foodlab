<?php

namespace App\Http\Controllers\Pos;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Pos\Concerns\ResolvesCurrentOutlet;
use App\Models\ExpenseCategory;
use App\Models\Shift;
use App\Services\DocumentService;
use App\Services\Kas\ExpenseService;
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

    public function store(Request $request, ExpenseService $service, DocumentService $documents)
    {
        $data = $request->validate([
            'category' => ['required', 'string', 'max:30', Rule::notIn(ExpenseCategory::RESERVED_KEYS), Rule::exists('expense_categories', 'key')->where('is_active', true)],
            'nominal' => ['required', 'numeric', 'min:1'],
            'note' => ['nullable', 'string', 'max:255'],
            'photo' => ['required', 'image', 'max:5120'],
            'needs' => ['nullable', 'array', 'min:1'],
            'needs.*.outlet_need_id' => ['required_with:needs', 'integer', 'exists:outlet_needs,id'],
            'needs.*.qty' => ['required_with:needs', 'numeric', 'min:0.01'],
        ], [
            'category.required' => 'Pilih kategori pengeluaran.',
            'category.in' => 'Kategori tidak dikenal. Untuk membeli bahan pakai "Belanja bahan".',
            'category.not_in' => 'Kategori tidak dikenal. Untuk membeli bahan pakai "Belanja bahan".',
            'category.exists' => 'Kategori tidak dikenal. Untuk membeli bahan pakai "Belanja bahan".',
            'photo.required' => 'Foto bukti nota wajib dilampirkan.',
            'needs.*.qty.min' => 'Jumlah tiap kebutuhan harus lebih dari 0.',
        ]);

        $shift = $this->openShift();

        if (! $shift) {
            return back()->withErrors(['nominal' => 'Shift belum dibuka.']);
        }

        $document = $documents->upload(
            $request->file('photo'),
            directory: 'expenses',
            uploadedBy: Auth::user(),
            collection: 'expenses',
            compressImage: true,
        );

        try {
            $expense = $service->record($this->currentOutlet(), Auth::user(), $shift, $data['category'], (float) $data['nominal'], $data['note'] ?? null, $document->path, $data['needs'] ?? []);
            $documents->attachTo([$document], $expense);
        } catch (RuntimeException $e) {
            $documents->delete($document);

            return back()->withErrors(['nominal' => $e->getMessage()]);
        }

        return back()->with('success', 'Pengeluaran tercatat.');
    }

    public function storePurchase(Request $request, ExpenseService $service, DocumentService $documents)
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

        $uploaded = $documents->uploadMany(
            [$request->file('photo_nota'), $request->file('photo_goods')],
            directory: 'expenses',
            uploadedBy: Auth::user(),
            collection: 'expenses',
            compressImage: true,
        );
        [$notaDoc, $goodsDoc] = [$uploaded[0], $uploaded[1]];

        try {
            $expense = $service->recordPurchase($this->currentOutlet(), Auth::user(), $shift, (float) $data['nominal'], $data['items'], $data['note'] ?? null, $notaDoc->path, $goodsDoc->path);
            $documents->attachTo($uploaded, $expense);
        } catch (RuntimeException $e) {
            $documents->delete($uploaded);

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
