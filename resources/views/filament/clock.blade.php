{{-- Jam & tanggal di header (WIB). Disinkronkan ke waktu SERVER saat halaman dimuat,
     bukan jam perangkat — supaya sama dengan waktu yang tercatat di database/log. --}}
<div
    x-data="{
        offset: {{ now()->getTimestampMs() }} - Date.now(),
        date: '',
        time: '',
        tick() {
            const d = new Date(Date.now() + this.offset);
            this.date = new Intl.DateTimeFormat('id-ID', { timeZone: 'Asia/Jakarta', weekday: 'long', day: 'numeric', month: 'short', year: 'numeric' }).format(d);
            this.time = new Intl.DateTimeFormat('id-ID', { timeZone: 'Asia/Jakarta', hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: false }).format(d);
        },
    }"
    x-init="tick(); setInterval(() => tick(), 1000)"
    class="me-3 hidden flex-col items-end leading-tight xl:flex"
    title="Waktu server (WIB)"
>
    <span class="text-xs text-gray-500 dark:text-gray-400" x-text="date"></span>
    <span class="text-sm font-semibold tabular-nums text-gray-950 dark:text-white"><span x-text="time"></span> WIB</span>
</div>
