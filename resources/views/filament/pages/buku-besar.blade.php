<x-filament-panels::page>
    @php
        $balances = $this->accountBalances();
        $entries = $this->entries();
        $pendingEvents = $this->pendingEvents();
    @endphp

    <div class="flex flex-col gap-6">
        <x-filament::section>
            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <div>
                    <label for="ledger-from" class="text-sm font-medium">Dari tanggal</label>
                    <input id="ledger-from" type="date" wire:model.live="from" class="fi-input mt-1 block w-full rounded-lg border-gray-300 text-sm shadow-sm dark:border-gray-600 dark:bg-gray-800" />
                </div>
                <div>
                    <label for="ledger-to" class="text-sm font-medium">Sampai tanggal</label>
                    <input id="ledger-to" type="date" wire:model.live="to" class="fi-input mt-1 block w-full rounded-lg border-gray-300 text-sm shadow-sm dark:border-gray-600 dark:bg-gray-800" />
                </div>
                <div>
                    <label for="ledger-company" class="text-sm font-medium">PT</label>
                    <select id="ledger-company" wire:model.live="companyId" class="fi-input mt-1 block w-full rounded-lg border-gray-300 text-sm shadow-sm dark:border-gray-600 dark:bg-gray-800">
                        <option value="">Semua PT</option>
                        @foreach ($this->companyOptions() as $id => $name)
                            <option value="{{ $id }}">{{ $name }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label for="ledger-outlet" class="text-sm font-medium">Outlet</label>
                    <select id="ledger-outlet" wire:model.live="outletId" class="fi-input mt-1 block w-full rounded-lg border-gray-300 text-sm shadow-sm dark:border-gray-600 dark:bg-gray-800">
                        <option value="">Semua outlet</option>
                        @foreach ($this->outletOptions() as $id => $name)
                            <option value="{{ $id }}">{{ $name }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
        </x-filament::section>

        <x-filament::section>
            <x-slot name="heading">Saldo akhir per akun</x-slot>
            <div class="overflow-x-auto">
                <table class="fi-ta-table w-full min-w-[700px] text-left text-sm">
                    <thead>
                        <tr class="border-b border-gray-200 dark:border-gray-700">
                            <th class="p-2 font-medium text-gray-500 dark:text-gray-400">Kode</th>
                            <th class="p-2 font-medium text-gray-500 dark:text-gray-400">Akun</th>
                            <th class="p-2 font-medium text-gray-500 dark:text-gray-400">Jenis</th>
                            <th class="p-2 text-right font-medium text-gray-500 dark:text-gray-400">Saldo awal</th>
                            <th class="p-2 text-right font-medium text-gray-500 dark:text-gray-400">Debit periode</th>
                            <th class="p-2 text-right font-medium text-gray-500 dark:text-gray-400">Kredit periode</th>
                            <th class="p-2 text-right font-medium text-gray-500 dark:text-gray-400">Saldo akhir</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($balances as $balance)
                            <tr class="border-b border-gray-100 last:border-0 dark:border-gray-800">
                                <td class="p-2 font-mono">{{ $balance['account']->code }}</td>
                                <td class="p-2 font-medium">{{ $balance['account']->name }}</td>
                                <td class="p-2 capitalize">{{ $balance['account']->type }}</td>
                                <td class="p-2 text-right">{{ \App\Filament\Support\Idr::format($balance['opening']) }}</td>
                                <td class="p-2 text-right">{{ \App\Filament\Support\Idr::format($balance['debit']) }}</td>
                                <td class="p-2 text-right">{{ \App\Filament\Support\Idr::format($balance['credit']) }}</td>
                                <td class="p-2 text-right font-semibold">{{ \App\Filament\Support\Idr::format($balance['balance']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-filament::section>

        @if ($pendingEvents->isNotEmpty())
            <x-filament::section>
                <x-slot name="heading">Transaksi menunggu kelengkapan jurnal</x-slot>
                <div class="overflow-x-auto">
                    <table class="fi-ta-table w-full min-w-[720px] text-left text-sm">
                        <thead>
                            <tr class="border-b border-gray-200 dark:border-gray-700">
                                <th class="p-2 font-medium text-gray-500 dark:text-gray-400">Tanggal</th>
                                <th class="p-2 font-medium text-gray-500 dark:text-gray-400">PT / outlet</th>
                                <th class="p-2 font-medium text-gray-500 dark:text-gray-400">Transaksi</th>
                                <th class="p-2 font-medium text-gray-500 dark:text-gray-400">Data yang dibutuhkan</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($pendingEvents as $event)
                                <tr class="border-b border-gray-100 last:border-0 dark:border-gray-800">
                                    <td class="p-2">{{ \Carbon\Carbon::parse($event->event_date)->format('d/m/Y') }}</td>
                                    <td class="p-2">{{ $event->company_name }} · {{ $event->outlet_name ?? '—' }}</td>
                                    <td class="p-2">{{ $event->description }} ({{ $event->source_type }} #{{ $event->source_id }})</td>
                                    <td class="p-2 text-warning-700 dark:text-warning-400">{{ $event->reason }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </x-filament::section>
        @endif

        <x-filament::section>
            <x-slot name="heading">Jurnal</x-slot>
            <div class="overflow-x-auto">
                <table class="fi-ta-table w-full min-w-[960px] text-left text-sm">
                    <thead>
                        <tr class="border-b border-gray-200 dark:border-gray-700">
                            <th class="p-2 font-medium text-gray-500 dark:text-gray-400">Tanggal / sumber</th>
                            <th class="p-2 font-medium text-gray-500 dark:text-gray-400">PT / outlet</th>
                            <th class="p-2 font-medium text-gray-500 dark:text-gray-400">Akun / keterangan</th>
                            <th class="p-2 text-right font-medium text-gray-500 dark:text-gray-400">Debit</th>
                            <th class="p-2 text-right font-medium text-gray-500 dark:text-gray-400">Kredit</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($entries as $entry)
                            <tr class="border-b border-gray-200 bg-gray-50 dark:border-gray-700 dark:bg-gray-800/50">
                                <td class="p-2 align-top">
                                    <div class="font-medium">{{ $entry->entry_date->format('d/m/Y') }} · #{{ $entry->id }}</div>
                                    <div class="text-xs text-gray-500 dark:text-gray-400">{{ $entry->source_type }}{{ $entry->source_id ? ' #'.$entry->source_id : '' }}</div>
                                    @if (! $entry->is_complete)
                                        <div class="mt-1 text-xs font-medium text-danger-600 dark:text-danger-400">Belum lengkap: {{ $entry->incomplete_reason }}</div>
                                    @endif
                                </td>
                                <td class="p-2 align-top">
                                    <div>{{ $entry->company->name }}</div>
                                    <div class="text-xs text-gray-500 dark:text-gray-400">{{ $entry->outlet?->name ?? '—' }}</div>
                                </td>
                                <td colspan="3" class="p-2 align-top font-semibold">{{ $entry->description }}</td>
                            </tr>
                            @foreach ($entry->lines as $line)
                                <tr class="border-b border-gray-100 last:border-0 dark:border-gray-800">
                                    <td></td>
                                    <td></td>
                                    <td class="p-2 pl-6">{{ $line->account->code }} — {{ $line->account->name }}@if ($line->description) <span class="text-gray-500 dark:text-gray-400">· {{ $line->description }}</span>@endif</td>
                                    <td class="p-2 text-right">{{ $line->debit > 0 ? \App\Filament\Support\Idr::format($line->debit) : '—' }}</td>
                                    <td class="p-2 text-right">{{ $line->credit > 0 ? \App\Filament\Support\Idr::format($line->credit) : '—' }}</td>
                                </tr>
                            @endforeach
                        @empty
                            <tr>
                                <td colspan="5" class="p-6 text-center text-gray-500 dark:text-gray-400">Belum ada jurnal pada periode ini.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="mt-4">{{ $entries->links() }}</div>
        </x-filament::section>

        <p class="text-xs text-gray-500 dark:text-gray-400">
            Jurnal hanya dibuat untuk transaksi sejak ledger aktif. Data historis tetap tersedia pada laporan lama dan tidak diimpor sebagai jurnal. Saldo awal harus dimasukkan sebagai jurnal debit/kredit yang sudah diverifikasi. Nilai persediaan yang memakai harga standar atau resep yang belum lengkap ditandai pada jurnal.
        </p>
    </div>
</x-filament-panels::page>
