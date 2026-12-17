<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Koreksi SEKALI untuk data dummy yang dibuat SEBELUM konsep kas 2026-10-02:
 *  - pengeluaran lama diberi kategori (dipetakan dari keterangan);
 *  - kas_fisik shift dikurangi total pengeluaran shift itu (kas sistem kini
 *    memperhitungkan pengeluaran; `selisih` tetap sama karena yang bergeser
 *    adalah kas sistem dan kas fisik sekaligus);
 *  - total setoran handover dihitung ulang = Σ(kas_fisik − modal_awal).
 *
 * Idempotent: berhenti kalau sudah ada pengeluaran berkategori (artinya
 * sudah pernah dikoreksi, atau data baru sudah memakai rumus baru).
 *
 * Jalankan: php artisan db:seed --class=DummyKasRebaseSeeder
 */
class DummyKasRebaseSeeder extends Seeder
{
    private const NOTE_TO_CATEGORY = [
        'Beli es batu' => 'es_batu',
        'Galon air minum' => 'lainnya',
        'Plastik & sedotan' => 'kemasan',
        'Tisu & sabun' => 'kebersihan',
        'Gas LPG' => 'gas',
        'Parkir/ongkir bahan' => 'transport',
    ];

    public function run(): void
    {
        if (DB::table('expenses')->whereNotNull('category')->exists()) {
            $this->command?->warn('Sudah dikoreksi sebelumnya (ada pengeluaran berkategori). Dilewati.');

            return;
        }

        DB::transaction(function () {
            foreach (DB::table('expenses')->get(['id', 'note']) as $e) {
                DB::table('expenses')->where('id', $e->id)
                    ->update(['category' => self::NOTE_TO_CATEGORY[$e->note] ?? 'lainnya']);
            }

            $shifts = DB::table('shifts')->where('status', 'ditutup')->whereNotNull('kas_fisik')->get(['id', 'kas_fisik']);
            foreach ($shifts as $s) {
                $spent = (float) DB::table('expenses')->where('shift_id', $s->id)->sum('nominal');
                if ($spent > 0) {
                    DB::table('shifts')->where('id', $s->id)->update(['kas_fisik' => $s->kas_fisik - $spent]);
                }
            }

            foreach (DB::table('cash_handovers')->get(['id']) as $h) {
                $total = DB::table('cash_handover_shifts as c')
                    ->join('shifts as s', 's.id', '=', 'c.shift_id')
                    ->where('c.cash_handover_id', $h->id)
                    ->sum(DB::raw('s.kas_fisik - s.modal_awal'));
                DB::table('cash_handovers')->where('id', $h->id)->update(['total_kas_fisik' => $total]);
            }
        });

        $this->command?->info('Data kas dummy dikoreksi ke konsep kas baru.');
    }
}
