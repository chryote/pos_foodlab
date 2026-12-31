<x-filament-panels::page>
    @assets
        <script src="{{ asset('js/stock-alerts.js') }}"></script>
    @endassets

    <div
        x-data="{
            permission: window.posFoodlabStockAlerts.permissionState(),
            soundEnabled: window.posFoodlabStockAlerts.soundEnabled(),
            async requestNotificationPermission() {
                this.permission = await window.posFoodlabStockAlerts.requestPermission();
            },
        }"
        class="mx-auto w-full max-w-3xl space-y-6"
    >
        <x-filament::section>
            <x-slot name="heading">Notifikasi stok minimum</x-slot>
            <x-slot name="description">Notifikasi dipantau saat Dashboard Admin atau halaman Pantau Stok terbuka. Izinkan notifikasi dari browser pada perangkat ini.</x-slot>

            <div class="flex flex-wrap items-center justify-between gap-4">
                <div>
                    <p class="text-sm font-medium text-gray-950 dark:text-white">Izin browser</p>
                    <p class="mt-1 text-sm text-gray-600 dark:text-gray-300" x-text="
                        permission === 'granted' ? 'Notifikasi diizinkan pada browser ini.' :
                        permission === 'denied' ? 'Izin ditolak. Ubah izin situs dari pengaturan browser.' :
                        permission === 'unsupported' ? 'Browser ini tidak mendukung notifikasi.' :
                        'Izin belum diminta.'
                    "></p>
                </div>
                <x-filament::button
                    @click="requestNotificationPermission()"
                    x-bind:disabled="permission === 'unsupported' || permission === 'granted'"
                >
                    Minta izin notifikasi
                </x-filament::button>
            </div>
        </x-filament::section>

        <x-filament::section>
            <x-slot name="heading">Suara peringatan</x-slot>
            <x-slot name="description">Suara disimpan di browser/perangkat ini. Browser dapat membatasi pemutaran sampai suara diaktifkan secara langsung oleh pengguna.</x-slot>

            <div class="flex flex-wrap items-center justify-between gap-4">
                <label class="inline-flex items-center gap-3 text-sm font-medium text-gray-950 dark:text-white">
                    <x-filament::input.checkbox
                        x-model="soundEnabled"
                        @change="window.posFoodlabStockAlerts.setSoundEnabled(soundEnabled)"
                    />
                    Aktifkan suara alert stok
                </label>
                <x-filament::button
                    @click="window.posFoodlabStockAlerts.playSound()"
                    x-bind:disabled="!soundEnabled"
                    color="gray"
                    outlined
                >
                    Tes suara
                </x-filament::button>
            </div>
        </x-filament::section>

        <p class="text-sm text-gray-500 dark:text-gray-400">
            Izin notifikasi dikelola browser dan dapat dicabut melalui pengaturan situs. Pengaturan suara berlaku per browser; notifikasi tidak dikirim ketika Dashboard Admin dan Pantau Stok ditutup.
        </p>
    </div>
</x-filament-panels::page>
