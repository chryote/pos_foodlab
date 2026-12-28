<?php

namespace App\Services\Keu;

use App\Models\CashHandover;
use App\Models\ClosingStock;
use App\Models\Company;
use App\Models\DeliveryInvoice;
use App\Models\Expense;
use App\Models\JournalEntry;
use App\Models\LedgerAccount;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\PayrollPeriod;
use App\Models\Product;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

class LedgerPostingService
{
    /**
     * @param  list<array{account:string,debit:int|float|string,credit:int|float|string,description?:?string}>  $lines
     */
    public function post(
        int $companyId,
        ?int $outletId,
        CarbonInterface|string $date,
        string $description,
        string $sourceType,
        ?int $sourceId,
        string $sourceKey,
        array $lines,
        ?int $createdBy = null,
        ?int $reversalOfId = null,
        bool $isComplete = true,
        ?string $incompleteReason = null,
    ): JournalEntry {
        Company::findOrFail($companyId);
        if ($outletId !== null && ! Outlet::whereKey($outletId)->where('company_id', $companyId)->exists()) {
            throw new InvalidArgumentException('Outlet jurnal tidak sesuai dengan PT yang dipilih.');
        }
        $dateString = $date instanceof CarbonInterface ? $date->toDateString() : Carbon::parse($date)->toDateString();

        if (count($lines) < 2) {
            throw new InvalidArgumentException('Jurnal harus memiliki minimal dua baris.');
        }

        $resolvedLines = [];
        $debitCents = 0;
        $creditCents = 0;

        foreach ($lines as $index => $line) {
            $debit = $this->toCents($line['debit']);
            $credit = $this->toCents($line['credit']);

            if (($debit > 0) === ($credit > 0)) {
                throw new InvalidArgumentException('Tiap baris jurnal harus memiliki debit atau kredit, tidak keduanya.');
            }

            $account = LedgerAccount::where('code', $line['account'])
                ->where('is_active', true)
                ->first();

            if (! $account) {
                throw new RuntimeException("Akun buku besar {$line['account']} tidak ditemukan atau tidak aktif.");
            }

            $debitCents += $debit;
            $creditCents += $credit;
            $resolvedLines[] = [
                'account' => $account,
                'debit' => $debit / 100,
                'credit' => $credit / 100,
                'description' => $line['description'] ?? null,
                'line_number' => $index + 1,
            ];
        }

        if ($debitCents !== $creditCents) {
            throw new InvalidArgumentException('Total debit dan kredit jurnal harus sama.');
        }

        if ($debitCents === 0) {
            throw new InvalidArgumentException('Jurnal tidak boleh bernilai nol.');
        }

        return DB::transaction(function () use ($companyId, $outletId, $dateString, $description, $sourceType, $sourceId, $sourceKey, $resolvedLines, $createdBy, $reversalOfId, $isComplete, $incompleteReason): JournalEntry {
            $existing = JournalEntry::where('source_key', $sourceKey)->first();

            if ($existing) {
                $existing->load('lines.account');
                $existingLines = $existing->lines->map(fn ($line): array => [
                    'account' => $line->account->code,
                    'debit' => $this->toCents($line->debit),
                    'credit' => $this->toCents($line->credit),
                    'description' => $line->description,
                ])->all();
                $newLines = collect($resolvedLines)->map(fn (array $line): array => [
                    'account' => $line['account']->code,
                    'debit' => $this->toCents($line['debit']),
                    'credit' => $this->toCents($line['credit']),
                    'description' => $line['description'],
                ])->all();
                if (
                    $existing->company_id !== $companyId
                    || $existing->outlet_id !== $outletId
                    || $existing->entry_date->toDateString() !== $dateString
                    || $existing->description !== $description
                    || $existing->source_type !== $sourceType
                    || $existing->source_id !== $sourceId
                    || $existing->is_complete !== $isComplete
                    || $existing->incomplete_reason !== $incompleteReason
                    || $existingLines !== $newLines
                ) {
                    throw new RuntimeException("Jurnal {$sourceKey} sudah tercatat dengan isi berbeda; perlu pemeriksaan manual.");
                }

                DB::table('ledger_pending_events')->where('source_key', $sourceKey)->update(['resolved_at' => now(), 'updated_at' => now()]);

                return $existing;
            }

            $entry = JournalEntry::create([
                'company_id' => $companyId,
                'outlet_id' => $outletId,
                'entry_date' => $dateString,
                'description' => $description,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'source_key' => $sourceKey,
                'reversal_of_id' => $reversalOfId,
                'created_by' => $createdBy,
                'is_complete' => $isComplete,
                'incomplete_reason' => $incompleteReason,
                'posted_at' => now(),
            ]);

            foreach ($resolvedLines as $line) {
                $entry->lines()->create([
                    'ledger_account_id' => $line['account']->id,
                    'line_number' => $line['line_number'],
                    'debit' => $line['debit'],
                    'credit' => $line['credit'],
                    'description' => $line['description'],
                ]);
            }

            DB::table('ledger_pending_events')->where('source_key', $sourceKey)->update(['resolved_at' => now(), 'updated_at' => now()]);

            return $entry->load('lines.account');
        });
    }

    public function recordPendingEvent(
        int $companyId,
        ?int $outletId,
        CarbonInterface|string $date,
        string $description,
        string $sourceType,
        ?int $sourceId,
        string $sourceKey,
        string $reason,
    ): void {
        Company::findOrFail($companyId);
        if ($outletId !== null && ! Outlet::whereKey($outletId)->where('company_id', $companyId)->exists()) {
            throw new InvalidArgumentException('Outlet jurnal tidak sesuai dengan PT yang dipilih.');
        }

        DB::table('ledger_pending_events')->updateOrInsert(
            ['source_key' => $sourceKey],
            [
                'company_id' => $companyId,
                'outlet_id' => $outletId,
                'event_date' => $date instanceof CarbonInterface ? $date->toDateString() : Carbon::parse($date)->toDateString(),
                'description' => $description,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'reason' => $reason,
                'resolved_at' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        );
    }

    public function snapshotHppPerUnit(Product $product): ?float
    {
        return $product->ledgerRecipeCostSnapshot();
    }

    public function postOrder(Order $order): ?JournalEntry
    {
        $order->loadMissing('items');
        $outlet = Outlet::with('company')->findOrFail($order->outlet_id);
        $lines = [];
        $income = $order->payment_method === 'kupon' ? 0.0 : (float) $order->total;
        $incomeAccount = match ($order->payment_method) {
            'tunai' => '1000',
            'qris' => '1010',
            'kupon' => '5600',
            default => throw new RuntimeException('Metode pembayaran order tidak dikenali untuk jurnal.'),
        };

        if ($income > 0 && $incomeAccount !== null) {
            $lines[] = ['account' => $incomeAccount, 'debit' => $income, 'credit' => 0];
            $lines[] = ['account' => '4000', 'debit' => 0, 'credit' => $income];
        } elseif ($order->payment_method === 'kupon' && (float) $order->total > 0) {
            $lines[] = ['account' => '5600', 'debit' => (float) $order->total, 'credit' => 0];
            $lines[] = ['account' => '4000', 'debit' => 0, 'credit' => (float) $order->total];
        }

        $cogs = 0.0;
        $incompleteItems = [];
        foreach ($order->items as $item) {
            if ($item->hpp_per_unit === null) {
                $incompleteItems[] = $item->product_id;

                continue;
            }

            $cogs += (int) $item->qty * (float) $item->hpp_per_unit;
        }
        $cogs = round($cogs, 2);

        if ($cogs > 0) {
            $lines[] = ['account' => '5000', 'debit' => $cogs, 'credit' => 0];
            $lines[] = ['account' => '1100', 'debit' => 0, 'credit' => $cogs];
        }

        if ($lines === []) {
            $this->recordPendingEvent(
                companyId: $outlet->company_id,
                outletId: $outlet->id,
                date: $order->created_at,
                description: "Penjualan {$order->invoice_no}",
                sourceType: 'order',
                sourceId: $order->id,
                sourceKey: "order:{$order->id}",
                reason: 'Order tidak memiliki nilai pendapatan atau biaya yang dapat diposting.',
            );

            return null;
        }

        return $this->post(
            companyId: $outlet->company_id,
            outletId: $outlet->id,
            date: $order->created_at,
            description: "Penjualan {$order->invoice_no}",
            sourceType: 'order',
            sourceId: $order->id,
            sourceKey: "order:{$order->id}",
            lines: $lines,
            isComplete: $incompleteItems === [],
            incompleteReason: $incompleteItems === [] ? null : 'Resep atau harga bahan tidak lengkap untuk produk ID: '.implode(', ', $incompleteItems),
        );
    }

    public function reverseOrder(Order $order): ?JournalEntry
    {
        $original = JournalEntry::with('lines.account')
            ->where('source_key', "order:{$order->id}")
            ->first();

        if (! $original) {
            $outlet = Outlet::with('company')->findOrFail($order->outlet_id);
            $this->recordPendingEvent(
                companyId: $outlet->company_id,
                outletId: $outlet->id,
                date: now(),
                description: "Pembatalan penjualan {$order->invoice_no}",
                sourceType: 'order_cancellation',
                sourceId: $order->id,
                sourceKey: "order-cancel:{$order->id}",
                reason: 'Jurnal penjualan asal tidak ada; refund dan perlakuan HPP atas order yang belum tercatat di ledger perlu ditinjau manual.',
            );

            return null;
        }

        $lines = [];
        foreach ($original->lines as $line) {
            if (in_array($line->account->code, ['1000', '1010'], true)) {
                $lines[] = [
                    'account' => '2200',
                    'debit' => 0,
                    'credit' => (float) $line->debit,
                    'description' => 'Pengembalian dana menunggu konfirmasi',
                ];
            } elseif (in_array($line->account->code, ['4000', '5600'], true)) {
                $lines[] = [
                    'account' => $line->account->code,
                    'debit' => (float) $line->credit,
                    'credit' => (float) $line->debit,
                    'description' => 'Pembalikan: '.$line->description,
                ];
            }
        }

        if ($lines === []) {
            $this->recordPendingEvent(
                companyId: $original->company_id,
                outletId: $original->outlet_id,
                date: now(),
                description: "Pembatalan penjualan {$order->invoice_no}",
                sourceType: 'order_cancellation',
                sourceId: $order->id,
                sourceKey: "order-cancel:{$order->id}",
                reason: 'Jurnal refund dan perlakuan HPP tidak dapat ditentukan dari data pembayaran/disposisi barang.',
            );

            return null;
        }

        return $this->post(
            companyId: $original->company_id,
            outletId: $original->outlet_id,
            date: now(),
            description: "Pembalikan penjualan {$order->invoice_no}",
            sourceType: 'order_cancellation',
            sourceId: $order->id,
            sourceKey: "order-cancel:{$order->id}",
            lines: $lines,
            reversalOfId: $original->id,
            isComplete: false,
            incompleteReason: 'Refund dan disposisi barang belum tercatat; penjualan dibalik ke utang refund, HPP tidak dibalik otomatis.',
        );
    }

    public function postExpense(Expense $expense): JournalEntry
    {
        $expense->loadMissing('items.ingredient', 'outlet');
        $lines = [];
        $complete = true;
        $reason = null;

        if ($expense->category !== 'belanja_bahan') {
            $lines = [
                ['account' => '5100', 'debit' => (float) $expense->nominal, 'credit' => 0],
                ['account' => '1000', 'debit' => 0, 'credit' => (float) $expense->nominal],
            ];
        } else {
            if ($expense->items->isEmpty()) {
                throw new RuntimeException("Belanja bahan #{$expense->id} tidak memiliki rincian untuk dijurnal.");
            }

            $inventoryValue = 0.0;
            foreach ($expense->items as $item) {
                $ingredient = $item->ingredient;
                $standardCost = (float) $ingredient?->transfer_price > 0
                    ? (float) $ingredient->transfer_price
                    : (float) $ingredient?->cost_per_unit;
                $unitCost = $standardCost > 0 ? $standardCost : (float) $item->unit_cost;

                if ($standardCost <= 0) {
                    $complete = false;
                    $reason = 'Harga standar master bahan belum tersedia; pembelian dicatat dengan harga nota.';
                }

                $value = round((float) $item->qty * $unitCost, 2);
                if ($value > 0) {
                    $lines[] = [
                        'account' => '1100',
                        'debit' => $value,
                        'credit' => 0,
                        'description' => $ingredient?->name ?? 'Bahan',
                    ];
                    $inventoryValue += $value;
                }
            }

            $variance = round((float) $expense->nominal - $inventoryValue, 2);
            if ($variance > 0) {
                $lines[] = ['account' => '5400', 'debit' => $variance, 'credit' => 0];
            } elseif ($variance < 0) {
                $lines[] = ['account' => '5400', 'debit' => 0, 'credit' => abs($variance)];
            }
            $lines[] = ['account' => '1000', 'debit' => 0, 'credit' => (float) $expense->nominal];
        }

        return $this->post(
            companyId: $expense->outlet->company_id,
            outletId: $expense->outlet_id,
            date: $expense->created_at,
            description: $expense->category === 'belanja_bahan' ? "Pembelian bahan #{$expense->id}" : "Pengeluaran #{$expense->id}",
            sourceType: 'expense',
            sourceId: $expense->id,
            sourceKey: "expense:{$expense->id}",
            lines: $lines,
            createdBy: $expense->created_by,
            isComplete: $complete,
            incompleteReason: $reason,
        );
    }

    public function postClosingStock(ClosingStock $closingStock): ?JournalEntry
    {
        $closingStock->loadMissing('items.ingredient', 'outlet');
        $lines = [];
        $incompleteItems = [];

        foreach ($closingStock->items as $item) {
            $difference = (float) $item->selisih;
            if ($difference === 0.0) {
                continue;
            }

            $ingredient = $item->ingredient;
            $unitCost = (float) $ingredient?->transfer_price > 0
                ? (float) $ingredient->transfer_price
                : (float) $ingredient?->cost_per_unit;
            if ($unitCost <= 0) {
                $incompleteItems[] = $ingredient?->name ?? "ID {$item->ingredient_id}";

                continue;
            }

            $value = round(abs($difference) * $unitCost, 2);
            if ($value === 0.0) {
                continue;
            }

            $account = $difference < 0 ? '5300' : '5500';
            $lines[] = [
                'account' => '1100',
                'debit' => $difference > 0 ? $value : 0,
                'credit' => $difference < 0 ? $value : 0,
                'description' => $ingredient?->name,
            ];
            $lines[] = [
                'account' => $account,
                'debit' => $difference < 0 ? $value : 0,
                'credit' => $difference > 0 ? $value : 0,
                'description' => $ingredient?->name,
            ];
        }

        if ($lines === []) {
            if ($incompleteItems !== []) {
                $this->recordPendingEvent(
                    companyId: $closingStock->outlet->company_id,
                    outletId: $closingStock->outlet_id,
                    date: $closingStock->tanggal->toDateString(),
                    description: "Penyesuaian stok closing #{$closingStock->id}",
                    sourceType: 'closing_stock',
                    sourceId: $closingStock->id,
                    sourceKey: "closing-stock:{$closingStock->id}",
                    reason: 'Harga biaya belum tersedia untuk: '.implode(', ', $incompleteItems),
                );
            }

            return null;
        }

        return $this->post(
            companyId: $closingStock->outlet->company_id,
            outletId: $closingStock->outlet_id,
            date: $closingStock->tanggal->toDateString(),
            description: "Penyesuaian stok closing #{$closingStock->id}",
            sourceType: 'closing_stock',
            sourceId: $closingStock->id,
            sourceKey: "closing-stock:{$closingStock->id}",
            lines: $lines,
            isComplete: $incompleteItems === [],
            incompleteReason: $incompleteItems === [] ? null : 'Harga biaya belum tersedia untuk: '.implode(', ', $incompleteItems),
        );
    }

    public function postPayrollAccrual(PayrollPeriod $period): ?JournalEntry
    {
        $amount = round((float) $period->payslips()->sum('total_gaji'), 2);
        if ($amount <= 0) {
            return null;
        }

        return $this->post(
            companyId: $period->company_id,
            outletId: null,
            date: $period->period_month->endOfMonth()->toDateString(),
            description: 'Akrual payroll '.$period->period_month->translatedFormat('F Y'),
            sourceType: 'payroll_accrual',
            sourceId: $period->id,
            sourceKey: "payroll:{$period->id}:accrual",
            lines: [
                ['account' => '5200', 'debit' => $amount, 'credit' => 0],
                ['account' => '2100', 'debit' => 0, 'credit' => $amount],
            ],
        );
    }

    public function postPayrollPayment(PayrollPeriod $period): ?JournalEntry
    {
        $amount = round((float) $period->payslips()->sum('total_gaji'), 2);
        if ($amount <= 0) {
            return null;
        }
        $sourceKey = "payroll:{$period->id}:payment";
        if (! JournalEntry::where('source_key', "payroll:{$period->id}:accrual")->exists()) {
            $this->recordPendingEvent(
                companyId: $period->company_id,
                outletId: null,
                date: $period->paid_on->toDateString(),
                description: 'Pembayaran payroll '.$period->period_month->translatedFormat('F Y'),
                sourceType: 'payroll_payment',
                sourceId: $period->id,
                sourceKey: $sourceKey,
                reason: 'Akrual payroll tidak ada di ledger; periode lama tidak diimpor otomatis.',
            );

            return null;
        }

        return $this->post(
            companyId: $period->company_id,
            outletId: null,
            date: $period->paid_on->toDateString(),
            description: 'Pembayaran payroll '.$period->period_month->translatedFormat('F Y'),
            sourceType: 'payroll_payment',
            sourceId: $period->id,
            sourceKey: $sourceKey,
            lines: [
                ['account' => '2100', 'debit' => $amount, 'credit' => 0],
                ['account' => '1030', 'debit' => 0, 'credit' => $amount],
            ],
        );
    }

    /** @return list<JournalEntry> */
    public function postDeliveryInvoice(DeliveryInvoice $invoice): array
    {
        $invoice->loadMissing('items.ingredient', 'outlet.company');
        $productionCompany = Company::firstForOperationalRole('produksi')
            ?? throw new RuntimeException('PT produksi tidak ditemukan untuk mencatat invoice internal.');
        $transferValue = round($invoice->total(), 2);
        if ($transferValue <= 0) {
            return [];
        }

        $productionLines = [
            ['account' => '1200', 'debit' => $transferValue, 'credit' => 0],
            ['account' => '4010', 'debit' => 0, 'credit' => $transferValue],
        ];
        $productionCost = 0.0;
        $incompleteItems = [];

        foreach ($invoice->items as $item) {
            $unitCost = (float) $item->ingredient?->cost_per_unit;
            if ($unitCost <= 0) {
                $incompleteItems[] = $item->ingredient?->name ?? "ID {$item->ingredient_id}";

                continue;
            }
            $productionCost += (float) $item->qty_real * $unitCost;
        }
        $productionCost = round($productionCost, 2);
        if ($productionCost > 0) {
            $productionLines[] = ['account' => '5000', 'debit' => $productionCost, 'credit' => 0];
            $productionLines[] = ['account' => '1100', 'debit' => 0, 'credit' => $productionCost];
        }

        $entries = [
            $this->post(
                companyId: $productionCompany->id,
                outletId: null,
                date: $invoice->approved_at,
                description: "Pengiriman internal {$invoice->invoice_no}",
                sourceType: 'delivery_invoice',
                sourceId: $invoice->id,
                sourceKey: "delivery-invoice:{$invoice->id}:production",
                lines: $productionLines,
                isComplete: $incompleteItems === [],
                incompleteReason: $incompleteItems === [] ? null : 'Harga pokok bahan belum tersedia untuk: '.implode(', ', $incompleteItems),
            ),
            $this->post(
                companyId: $invoice->outlet->company_id,
                outletId: $invoice->outlet_id,
                date: $invoice->approved_at,
                description: "Penerimaan internal {$invoice->invoice_no}",
                sourceType: 'delivery_invoice',
                sourceId: $invoice->id,
                sourceKey: "delivery-invoice:{$invoice->id}:outlet",
                lines: [
                    ['account' => '1100', 'debit' => $transferValue, 'credit' => 0],
                    ['account' => '2000', 'debit' => 0, 'credit' => $transferValue],
                ],
            ),
        ];

        return $entries;
    }

    public function postCashHandoverTake(CashHandover $handover): ?JournalEntry
    {
        $amount = round((float) $handover->total_kas_fisik, 2);
        if ($amount <= 0) {
            return null;
        }

        return $this->post(
            companyId: $handover->outlet->company_id,
            outletId: $handover->outlet_id,
            date: $handover->taken_at,
            description: "Kas outlet masuk perjalanan #{$handover->id}",
            sourceType: 'cash_handover',
            sourceId: $handover->id,
            sourceKey: "cash-handover:{$handover->id}:taken",
            lines: [
                ['account' => '1020', 'debit' => $amount, 'credit' => 0],
                ['account' => '1000', 'debit' => 0, 'credit' => $amount],
            ],
        );
    }

    public function postCashHandoverConfirmation(CashHandover $handover): ?JournalEntry
    {
        $expected = round((float) $handover->total_kas_fisik, 2);
        $received = round((float) $handover->received_amount, 2);
        if ($expected <= 0 && $received <= 0) {
            return null;
        }
        $sourceKey = "cash-handover:{$handover->id}:confirmed";
        if (! JournalEntry::where('source_key', "cash-handover:{$handover->id}:taken")->exists()) {
            $this->recordPendingEvent(
                companyId: $handover->outlet->company_id,
                outletId: $handover->outlet_id,
                date: $handover->confirmed_at,
                description: "Konfirmasi setoran kas #{$handover->id}",
                sourceType: 'cash_handover',
                sourceId: $handover->id,
                sourceKey: $sourceKey,
                reason: 'Perpindahan kas saat pengambilan tidak ada di ledger; setoran historis tidak diimpor otomatis.',
            );

            return null;
        }

        $lines = [];
        if ($received > 0) {
            $lines[] = ['account' => '1030', 'debit' => $received, 'credit' => 0];
        }
        if ($expected > 0) {
            $lines[] = ['account' => '1020', 'debit' => 0, 'credit' => $expected];
        }
        if ($received < $expected) {
            $lines[] = ['account' => '5700', 'debit' => $expected - $received, 'credit' => 0];
        } elseif ($received > $expected) {
            $lines[] = ['account' => '5800', 'debit' => 0, 'credit' => $received - $expected];
        }

        return $this->post(
            companyId: $handover->outlet->company_id,
            outletId: $handover->outlet_id,
            date: $handover->confirmed_at,
            description: "Konfirmasi setoran kas #{$handover->id}",
            sourceType: 'cash_handover',
            sourceId: $handover->id,
            sourceKey: $sourceKey,
            lines: $lines,
        );
    }

    private function toCents(int|float|string $amount): int
    {
        if (! is_numeric($amount) || (float) $amount < 0) {
            throw new InvalidArgumentException('Nilai debit/kredit harus berupa angka non-negatif.');
        }

        return (int) round((float) $amount * 100);
    }
}
