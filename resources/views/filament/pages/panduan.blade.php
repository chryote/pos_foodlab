<x-filament-panels::page>
    @php $guide = $this->getGuide(); @endphp

    <div class="flex flex-col gap-6">
        @foreach ($guide['peran'] as $peran)
            <x-filament::section>
                <x-slot name="heading">Tugas Anda sebagai {{ $peran['judul'] }}</x-slot>
                <ol class="ms-5 list-decimal space-y-2 text-sm text-gray-700 dark:text-gray-300">
                    @foreach ($peran['langkah'] as $langkah)
                        <li>{{ $langkah }}</li>
                    @endforeach
                </ol>
            </x-filament::section>
        @endforeach

        <x-filament::section collapsible>
            <x-slot name="heading">Fitur umum</x-slot>
            <dl class="space-y-4 text-sm">
                @foreach ($guide['umum'] as $item)
                    <div>
                        <dt class="font-semibold text-gray-950 dark:text-white">{{ $item['judul'] }}</dt>
                        <dd class="mt-0.5 text-gray-600 dark:text-gray-400">{{ $item['isi'] }}</dd>
                    </div>
                @endforeach
            </dl>
        </x-filament::section>

        <x-filament::section collapsible collapsed>
            <x-slot name="heading">Yang baru</x-slot>
            <ul class="space-y-3 text-sm">
                @foreach ($guide['baru'] as $item)
                    <li class="flex gap-3">
                        <span class="w-24 shrink-0 text-xs text-gray-500 dark:text-gray-400">{{ $item['tanggal'] }}</span>
                        <span>
                            <span class="font-semibold text-gray-950 dark:text-white">{{ $item['judul'] }}</span>
                            <span class="text-gray-600 dark:text-gray-400"> — {{ $item['isi'] }}</span>
                        </span>
                    </li>
                @endforeach
            </ul>
        </x-filament::section>
    </div>
</x-filament-panels::page>
