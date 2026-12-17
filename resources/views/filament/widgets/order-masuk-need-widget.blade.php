<x-filament-widgets::widget>
    @php $rows = $this->getRows(); @endphp

    @if (count($rows) > 0)
        <x-filament::section collapsible :collapsed="count($rows) > 6" compact>
            <x-slot name="heading">Kebutuhan bahan dari order masuk</x-slot>
            <x-slot name="description">Total yang dipesan semua order di bawah, dibanding stok gudang PT Produksi saat ini.</x-slot>

            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="text-left text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">
                            <th class="py-1.5 pr-4 font-medium">Bahan</th>
                            <th class="py-1.5 pr-4 text-right font-medium">Total dipesan</th>
                            <th class="py-1.5 pr-4 text-right font-medium">Stok gudang</th>
                            <th class="py-1.5 text-right font-medium">Order</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                        @foreach ($rows as $row)
                            <tr>
                                <td class="py-1.5 pr-4 font-medium text-gray-950 dark:text-white">{{ $row['name'] }}</td>
                                <td class="py-1.5 pr-4 text-right">{{ number_format($row['need'], 0, ',', '.') }} {{ $row['unit'] }}</td>
                                <td class="py-1.5 pr-4 text-right {{ $row['stock'] <= 0 ? 'text-danger-600 dark:text-danger-400' : '' }}">{{ number_format($row['stock'], 0, ',', '.') }} {{ $row['unit'] }}</td>
                                <td class="py-1.5 text-right text-gray-500 dark:text-gray-400">{{ $row['orders'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-filament::section>
    @endif
</x-filament-widgets::widget>
