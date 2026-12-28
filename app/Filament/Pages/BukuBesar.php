<?php

namespace App\Filament\Pages;

use App\Filament\Support\CompanyRoleAccess;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\LedgerAccount;
use App\Models\Outlet;
use App\Services\ActivityLogger;
use App\Services\Keu\LedgerPostingService;
use BackedEnum;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\WithPagination;
use RuntimeException;

class BukuBesar extends Page
{
    use WithPagination;

    protected string $view = 'filament.pages.buku-besar';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBookOpen;

    protected static ?string $navigationLabel = 'Buku Besar';

    protected static ?string $title = 'Buku Besar';

    protected static string|\UnitEnum|null $navigationGroup = 'Kas & Keuangan';

    protected static ?int $navigationSort = 3;

    public string $from;

    public string $to;

    public string|int|null $companyId = '';

    public string|int|null $outletId = '';

    public function mount(): void
    {
        $this->from = now()->startOfMonth()->toDateString();
        $this->to = now()->toDateString();
    }

    public static function canAccess(): bool
    {
        return CompanyRoleAccess::management();
    }

    public static function shouldRegisterNavigation(): bool
    {
        return self::canAccess();
    }

    /** @return array<int, string> */
    public function companyOptions(): array
    {
        return Company::orderBy('name')->pluck('name', 'id')->all();
    }

    /** @return array<int, string> */
    public function outletOptions(): array
    {
        return Outlet::when(filled($this->companyId), fn ($query) => $query->where('company_id', $this->companyId))
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    /** @return array<int, string> */
    public function outletOptionsForCompany(string|int|null $companyId): array
    {
        if (! filled($companyId)) {
            return [];
        }

        return Outlet::where('company_id', $companyId)
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    public function updatedCompanyId(): void
    {
        $this->outletId = '';
        $this->resetPage();
    }

    public function updatedFrom(): void
    {
        $this->resetPage();
    }

    public function updatedTo(): void
    {
        $this->resetPage();
    }

    public function updatedOutletId(): void
    {
        $this->resetPage();
    }

    /** @return Collection<int, array{account:LedgerAccount,debit:float,credit:float,opening:float,balance:float}> */
    public function accountBalances(): Collection
    {
        [$from, $to] = $this->dateRange();
        $balances = $this->scopedLines()
            ->whereBetween('journal_entries.entry_date', [$from, $to])
            ->selectRaw('journal_lines.ledger_account_id, SUM(journal_lines.debit) as debit, SUM(journal_lines.credit) as credit')
            ->groupBy('journal_lines.ledger_account_id')
            ->get()
            ->keyBy('ledger_account_id');
        $openingBalances = $this->scopedLines()
            ->where('journal_entries.entry_date', '<', $from)
            ->selectRaw('journal_lines.ledger_account_id, SUM(journal_lines.debit) as debit, SUM(journal_lines.credit) as credit')
            ->groupBy('journal_lines.ledger_account_id')
            ->get()
            ->keyBy('ledger_account_id');

        return LedgerAccount::orderBy('code')->get()->map(function (LedgerAccount $account) use ($balances, $openingBalances): array {
            $debit = (float) ($balances[$account->id]->debit ?? 0);
            $credit = (float) ($balances[$account->id]->credit ?? 0);
            $openingDebit = (float) ($openingBalances[$account->id]->debit ?? 0);
            $openingCredit = (float) ($openingBalances[$account->id]->credit ?? 0);
            $normalDebit = in_array($account->type, ['asset', 'expense'], true);
            $openingBalance = $normalDebit ? $openingDebit - $openingCredit : $openingCredit - $openingDebit;

            return [
                'account' => $account,
                'debit' => $debit,
                'credit' => $credit,
                'opening' => round($openingBalance, 2),
                'balance' => round($openingBalance + ($normalDebit ? $debit - $credit : $credit - $debit), 2),
            ];
        });
    }

    public function entries(): LengthAwarePaginator
    {
        [$from, $to] = $this->dateRange();

        return JournalEntry::with(['company', 'outlet', 'lines.account'])
            ->whereBetween('entry_date', [$from, $to])
            ->when(filled($this->companyId), fn ($query) => $query->where('company_id', $this->companyId))
            ->when(filled($this->outletId), fn ($query) => $query->where('outlet_id', $this->outletId))
            ->orderByDesc('entry_date')
            ->orderByDesc('id')
            ->paginate(50);
    }

    public function pendingEvents(): Collection
    {
        [$from, $to] = $this->dateRange();

        return DB::table('ledger_pending_events')
            ->join('companies', 'companies.id', '=', 'ledger_pending_events.company_id')
            ->leftJoin('outlets', 'outlets.id', '=', 'ledger_pending_events.outlet_id')
            ->whereNull('ledger_pending_events.resolved_at')
            ->whereBetween('ledger_pending_events.event_date', [$from, $to])
            ->when(filled($this->companyId), fn ($query) => $query->where('ledger_pending_events.company_id', $this->companyId))
            ->when(filled($this->outletId), fn ($query) => $query->where('ledger_pending_events.outlet_id', $this->outletId))
            ->orderByDesc('ledger_pending_events.event_date')
            ->select([
                'ledger_pending_events.event_date',
                'ledger_pending_events.description',
                'ledger_pending_events.source_type',
                'ledger_pending_events.source_id',
                'ledger_pending_events.reason',
                'companies.name as company_name',
                'outlets.name as outlet_name',
            ])
            ->get();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('catatSaldoAwal')
                ->label('Saldo awal / jurnal manual')
                ->icon(Heroicon::OutlinedPlus)
                ->modalHeading('Catat saldo awal atau jurnal manual')
                ->modalDescription('Saldo harus dimasukkan sebagai jurnal debit dan kredit yang seimbang. Transaksi lama tidak diimpor otomatis.')
                ->schema([
                    Select::make('company_id')
                        ->label('PT')
                        ->options(fn (): array => $this->companyOptions())
                        ->required()
                        ->searchable()
                        ->live()
                        ->afterStateUpdated(function (Set $set): void {
                            $set('outlet_id', null);
                        }),
                    Select::make('outlet_id')
                        ->label('Outlet (opsional)')
                        ->options(fn (Get $get): array => $this->outletOptionsForCompany($get('company_id')))
                        ->searchable(),
                    DatePicker::make('entry_date')
                        ->label('Tanggal jurnal')
                        ->default(now())
                        ->maxDate(now())
                        ->required()
                        ->native(false),
                    Textarea::make('description')
                        ->label('Keterangan')
                        ->required()
                        ->maxLength(255)
                        ->rows(2),
                    Repeater::make('lines')
                        ->label('Baris debit/kredit')
                        ->schema([
                            Select::make('account')
                                ->label('Akun')
                                ->options(fn (): array => LedgerAccount::where('is_active', true)
                                    ->orderBy('code')
                                    ->get()
                                    ->mapWithKeys(fn (LedgerAccount $account): array => [$account->code => "{$account->code} — {$account->name}"])
                                    ->all())
                                ->required()
                                ->searchable(),
                            TextInput::make('debit')
                                ->label('Debit')
                                ->numeric()
                                ->minValue(0)
                                ->default(0)
                                ->required(),
                            TextInput::make('credit')
                                ->label('Kredit')
                                ->numeric()
                                ->minValue(0)
                                ->default(0)
                                ->required(),
                        ])
                        ->columns(3)
                        ->minItems(2)
                        ->required(),
                ])
                ->action(function (array $data): void {
                    try {
                        $entry = app(LedgerPostingService::class)->post(
                            companyId: (int) $data['company_id'],
                            outletId: filled($data['outlet_id'] ?? null) ? (int) $data['outlet_id'] : null,
                            date: $data['entry_date'],
                            description: $data['description'],
                            sourceType: 'manual',
                            sourceId: null,
                            sourceKey: 'manual:'.Str::uuid(),
                            lines: collect($data['lines'])->map(fn (array $line): array => [
                                'account' => $line['account'],
                                'debit' => $line['debit'],
                                'credit' => $line['credit'],
                            ])->all(),
                            createdBy: Auth::id(),
                        );
                    } catch (InvalidArgumentException|RuntimeException $exception) {
                        throw ValidationException::withMessages(['lines' => $exception->getMessage()]);
                    }

                    ActivityLogger::log('ledger.manual_posted', 'Mencatat jurnal manual: '.$entry->description, $entry, [
                        'source_key' => $entry->source_key,
                    ]);
                }),
        ];
    }

    private function scopedLines(): Builder
    {
        return DB::table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->when(filled($this->companyId), fn ($query) => $query->where('journal_entries.company_id', $this->companyId))
            ->when(filled($this->outletId), fn ($query) => $query->where('journal_entries.outlet_id', $this->outletId));
    }

    /** @return array{0:string,1:string} */
    private function dateRange(): array
    {
        $from = Carbon::parse($this->from)->toDateString();
        $to = Carbon::parse($this->to)->toDateString();

        return $from <= $to ? [$from, $to] : [$to, $from];
    }
}
