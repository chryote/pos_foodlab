<?php

namespace App\Http\Controllers\Pos;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Pos\Concerns\ResolvesCurrentOutlet;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Shift;
use App\Services\DocumentService;
use App\Services\IdempotencyConflictException;
use App\Services\IdempotencyService;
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

    public function store(Request $request, ExpenseService $service, DocumentService $documents, IdempotencyService $idempotency)
    {
        $data = $request->validate([
            'idempotency_key' => ['nullable', 'string', 'max:100'],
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

        $outlet = $this->currentOutlet();
        $idempotencyKey = $idempotency->extractKey($request);
        $scope = "pos.expenses.store:outlet:{$outlet->id}";
        $payload = [
            'category' => $data['category'],
            'nominal' => (float) $data['nominal'],
            'note' => $data['note'] ?? null,
            'needs' => collect($data['needs'] ?? [])->map(fn (array $row): array => [
                'outlet_need_id' => (int) $row['outlet_need_id'],
                'qty' => (float) $row['qty'],
            ])->values()->all(),
        ];

        try {
            if ($completed = $idempotency->findCompleted($scope, $idempotencyKey, $payload)) {
                return back()->with('success', $completed['response']['message'] ?? 'Pengeluaran tercatat.');
            }
        } catch (IdempotencyConflictException $e) {
            return back()->withErrors(['nominal' => $e->getMessage()]);
        }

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
            $outcome = $idempotency->run($scope, $idempotencyKey, $payload, function () use ($service, $documents, $outlet, $shift, $data, $document) {
                $expense = $service->record($outlet, Auth::user(), $shift, $data['category'], (float) $data['nominal'], $data['note'] ?? null, $document->path, $data['needs'] ?? []);
                $documents->attachTo([$document], $expense);

                return [
                    'result' => $expense,
                    'resource_type' => Expense::class,
                    'resource_id' => $expense->id,
                    'response' => ['message' => 'Pengeluaran tercatat.'],
                ];
            });
        } catch (IdempotencyConflictException|RuntimeException $e) {
            $documents->delete($document);

            return back()->withErrors(['nominal' => $e->getMessage()]);
        }

        if ($outcome['replayed']) {
            $documents->delete($document);
        }

        return back()->with('success', $outcome['response']['message'] ?? 'Pengeluaran tercatat.');
    }

    public function storePurchase(Request $request, ExpenseService $service, DocumentService $documents, IdempotencyService $idempotency)
    {
        $data = $request->validate([
            'idempotency_key' => ['nullable', 'string', 'max:100'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.ingredient_id' => ['required', 'integer', 'exists:ingredients,id'],
            'items.*.qty' => ['required', 'numeric', 'min:0.01'],
            'items.*.unit_cost' => ['required', 'numeric', 'min:0.01'],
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

        $outlet = $this->currentOutlet();
        $idempotencyKey = $idempotency->extractKey($request);
        $scope = "pos.purchases.store:outlet:{$outlet->id}";
        $payload = [
            'items' => collect($data['items'])->map(fn (array $row): array => [
                'ingredient_id' => (int) $row['ingredient_id'],
                'qty' => (float) $row['qty'],
                'unit_cost' => (float) $row['unit_cost'],
                'expiry_date' => $row['expiry_date'] ?? null,
            ])->values()->all(),
            'nominal' => (float) $data['nominal'],
            'note' => $data['note'] ?? null,
        ];

        try {
            if ($completed = $idempotency->findCompleted($scope, $idempotencyKey, $payload)) {
                return back()->with('success', $completed['response']['message'] ?? 'Belanja bahan tercatat dan stok bertambah.');
            }
        } catch (IdempotencyConflictException $e) {
            return back()->withErrors(['purchase' => $e->getMessage()]);
        }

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
            $outcome = $idempotency->run($scope, $idempotencyKey, $payload, function () use ($service, $documents, $uploaded, $outlet, $shift, $data, $notaDoc, $goodsDoc) {
                $expense = $service->recordPurchase($outlet, Auth::user(), $shift, (float) $data['nominal'], $data['items'], $data['note'] ?? null, $notaDoc->path, $goodsDoc->path);
                $documents->attachTo($uploaded, $expense);

                return [
                    'result' => $expense,
                    'resource_type' => Expense::class,
                    'resource_id' => $expense->id,
                    'response' => ['message' => 'Belanja bahan tercatat dan stok bertambah.'],
                ];
            });
        } catch (IdempotencyConflictException|RuntimeException $e) {
            $documents->delete($uploaded);

            return back()->withErrors(['purchase' => $e->getMessage()]);
        }

        if ($outcome['replayed']) {
            $documents->delete($uploaded);
        }

        return back()->with('success', $outcome['response']['message'] ?? 'Belanja bahan tercatat dan stok bertambah.');
    }

    private function openShift(): ?Shift
    {
        return Shift::where('outlet_id', $this->currentOutlet()->id)
            ->where('kasir_id', Auth::id())
            ->where('status', 'berjalan')
            ->first();
    }
}
