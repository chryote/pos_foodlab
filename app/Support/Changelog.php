<?php

namespace App\Support;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Pembaca daftar "Yang Baru" (`config/changelog.php`) untuk tombol kiri bawah layar kasir.
 * Tanpa penyimpanan apa pun: "Baru" dihitung dari tanggal entri saja.
 */
class Changelog
{
    public const MODULES = ['pos'];

    public const KINDS = ['fitur', 'perbaikan', 'perubahan'];

    /** Entri dengan tanggal dalam sekian hari terakhir diberi chip "Baru". */
    public const RECENT_DAYS = 7;

    /**
     * Entri untuk satu modul, terbaru di atas.
     *
     * @return list<array{key:string,tanggal:string,tanggalLabel:string,jenis:string,judul:string,isi:string,baru:bool,sorot:?array{path:string,target:string,catatan:string}}>
     */
    public static function for(string $module, ?CarbonInterface $now = null): array
    {
        $today = ($now ?? Carbon::now())->copy()->startOfDay();
        $since = $today->copy()->subDays(self::RECENT_DAYS);

        return collect(config('changelog', []))
            ->filter(fn (array $e) => in_array($module, $e['modul'] ?? [], true))
            ->map(function (array $e) use ($since) {
                $date = Carbon::parse($e['tanggal'])->startOfDay();

                return [
                    'key' => $e['key'],
                    'tanggal' => $date->toDateString(),
                    'tanggalLabel' => $date->locale('id')->translatedFormat('j M Y'),
                    'jenis' => $e['jenis'],
                    'judul' => $e['judul'],
                    'isi' => $e['isi'],
                    'baru' => $date->greaterThanOrEqualTo($since),
                    // Tombol "Tunjukkan": jalur halaman (relatif), nama target `data-sorot`, dan teks gelembung.
                    'sorot' => isset($e['sorot'])
                        ? [
                            'path' => route($e['sorot']['halaman'], [], false),
                            'target' => $e['sorot']['target'],
                            'catatan' => $e['sorot']['catatan'],
                        ]
                        : null,
                ];
            })
            // Urut tanggal turun; sesama tanggal tetap mengikuti urutan di berkas (entri yang ditulis lebih atas = lebih baru).
            ->values()
            ->sortByDesc(fn (array $e) => $e['tanggal'])
            ->values()
            ->all();
    }
}
