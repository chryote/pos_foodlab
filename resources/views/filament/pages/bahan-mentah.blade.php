<x-filament-panels::page>
    <div class="flex flex-col gap-6">
        <div class="flex items-start gap-3 rounded-xl border border-warning-200 bg-warning-50 p-4 text-sm text-warning-900 dark:border-warning-500/30 dark:bg-warning-500/10 dark:text-warning-200">
            <x-heroicon-o-information-circle class="mt-0.5 h-5 w-5 shrink-0" />
            <div>
                <p class="font-semibold">Modul ini belum aktif.</p>
                <p class="mt-1">
                    Sementara, produksi mencatat <strong>hasil bahan jadi</strong> saja: bahan baku yang dipakai tidak dikurangi dari stok,
                    sehingga belum ada HPP produksi dan belum ada perbandingan hasil terhadap bahan yang terpakai.
                    Halaman ini hanya catatan agar modul tidak terlewat.
                </p>
            </div>
        </div>

        <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
            <x-filament::section>
                <x-slot name="heading">Cakupan yang direncanakan</x-slot>
                <ul class="list-disc space-y-2 pl-5 text-sm text-gray-700 dark:text-gray-300">
                    <li><strong>Stok bahan mentah</strong> PT Produksi per lot, lengkap dengan kedaluwarsa dan FEFO seperti bahan jadi.</li>
                    <li><strong>Penerimaan dari pemasok</strong>: nomor dokumen, jumlah, harga beli, dan tanggal kedaluwarsa.</li>
                    <li><strong>Pemakaian per batch</strong>: resep produksi (bahan baku per satuan hasil) mengurangi stok bahan mentah otomatis saat batch selesai.</li>
                    <li><strong>HPP produksi</strong> per item dari harga beli bahan, menggantikan "biaya produksi (estimasi)" di Master Item.</li>
                    <li><strong>Hasil dibanding bahan terpakai</strong> (yield) dan selisih pemakaian aktual dengan resep.</li>
                    <li><strong>Stok minimum &amp; pengadaan</strong> bahan mentah, termasuk peringatan menipis dan kedaluwarsa.</li>
                    <li><strong>Laporan keuangan PT Produksi</strong> yang memuat biaya produksi dan susut bahan baku.</li>
                </ul>
            </x-filament::section>

            <x-filament::section>
                <x-slot name="heading">Data yang dibutuhkan dari klien</x-slot>
                <ul class="list-disc space-y-2 pl-5 text-sm text-gray-700 dark:text-gray-300">
                    <li>Daftar bahan mentah beserta satuan beli dan satuan pakai.</li>
                    <li>Daftar pemasok dan syarat pembelian.</li>
                    <li>Resep produksi: bahan baku apa dan berapa untuk setiap item bahan jadi.</li>
                    <li>Harga beli bahan mentah dan seberapa sering berubah.</li>
                    <li>Kebijakan stok minimum dan masa simpan bahan mentah.</li>
                    <li>Siapa yang menerima barang dari pemasok dan menyetujui pembelian.</li>
                </ul>
                <p class="mt-4 text-sm text-gray-500 dark:text-gray-400">
                    Punya masukan atau data untuk modul ini? Gunakan tombol <strong>Beri Masukan</strong> di bagian atas halaman.
                </p>
            </x-filament::section>
        </div>
    </div>
</x-filament-panels::page>
