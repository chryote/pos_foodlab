<?php

namespace App\Services\Kas;

use App\Models\CashHandover;
use App\Models\Outlet;
use App\Models\Shift;
use App\Models\User;
use App\Services\ActivityLogger;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Alur Setoran Kas Harian (Rancangan Custom ERP Bagian 6) — 3 tahap nyata:
 * diambil (SPV hitung fisik di outlet) → disetor (SPV setor ke bank) → lunas
 * (Admin Pusat konfirmasi manual, bukan webhook otomatis — sesuai penyesuaian
 * di rancangan final 08 Agustus). 1 handover bisa mencakup banyak shift
 * sekaligus (keputusan sesi perencanaan Fase 10).
 */
class CashHandoverService
{
    /**
     * @param  array<int, int>  $shiftIds
     */
    public function take(Outlet $outlet, User $spv, array $shiftIds, float $totalKasFisik, ?string $note = null): CashHandover
    {
        if (empty($shiftIds)) {
            throw new RuntimeException('Pilih minimal 1 shift.');
        }

        if ($totalKasFisik < 0) {
            throw new RuntimeException('Jumlah yang diambil tidak boleh negatif.');
        }

        $shifts = Shift::where('outlet_id', $outlet->id)
            ->where('status', 'ditutup')
            ->whereIn('id', $shiftIds)
            ->whereDoesntHave('cashHandover')
            ->get();

        if ($shifts->count() !== count($shiftIds)) {
            throw new RuntimeException('Salah satu shift tidak valid — sudah diambil sebelumnya, belum ditutup, atau bukan milik outlet ini.');
        }

        // Jumlah menurut sistem = kas fisik - modal awal tiap shift (modal tetap di outlet). Bila yang diambil SPV berbeda, alasan wajib.
        $expected = (float) $shifts->sum(fn ($s) => (float) $s->kas_fisik - (float) $s->modal_awal);
        $note = filled($note) ? trim($note) : null;

        if (abs($totalKasFisik - $expected) > 0.5 && $note === null) {
            throw new RuntimeException('Jumlah yang diambil (Rp'.number_format($totalKasFisik, 0, ',', '.').') berbeda dari hitungan sistem (Rp'.number_format($expected, 0, ',', '.').'). Isi catatan alasan perbedaannya.');
        }

        $handover = DB::transaction(function () use ($outlet, $spv, $shifts, $totalKasFisik, $expected, $note) {
            $handover = CashHandover::create([
                'outlet_id' => $outlet->id,
                'spv_id' => $spv->id,
                'total_kas_fisik' => $totalKasFisik,
                'expected_amount' => $expected,
                'taken_note' => $note,
                'status' => 'diambil',
                'taken_at' => now(),
            ]);

            $handover->shifts()->attach($shifts->pluck('id'));

            return $handover;
        });

        ActivityLogger::log('cash.taken', "Mengambil setoran Rp".number_format($totalKasFisik, 0, ',', '.')." dari {$outlet->name} ({$shifts->count()} shift)", $handover, [
            'total_setoran' => $totalKasFisik,
            'menurut_sistem' => $expected,
            'catatan' => $note,
            'jumlah_shift' => $shifts->count(),
        ], $spv);

        return $handover;
    }

    public function markDeposited(CashHandover $handover): CashHandover
    {
        if ($handover->status !== 'diambil') {
            throw new RuntimeException('Handover ini belum di tahap "diambil".');
        }

        $handover->update(['status' => 'disetor', 'deposited_at' => now()]);

        ActivityLogger::log('cash.deposited', "Menandai setoran #{$handover->id} sudah disetor ke bank", $handover);

        return $handover;
    }

    /**
     * Admin Pusat mengonfirmasi setoran lunas: `$received` = jumlah yang benar-benar diterima (default = jumlah diambil).
     * Bila berbeda dari jumlah diambil, `$note` (alasan) WAJIB; selisih tercatat dan terlihat di detail setoran.
     */
    public function confirmLunas(CashHandover $handover, User $admin, ?float $received = null, ?string $note = null, ?string $proofPath = null): CashHandover
    {
        if ($handover->status !== 'disetor') {
            throw new RuntimeException('Handover ini belum di tahap "disetor".');
        }

        $expected = (float) $handover->total_kas_fisik;
        $received ??= $expected;

        if ($received < 0) {
            throw new RuntimeException('Jumlah diterima tidak boleh negatif.');
        }

        $note = $note !== null && trim($note) !== '' ? trim($note) : null;

        if (abs($received - $expected) > 0.5 && $note === null) {
            throw new RuntimeException('Jumlah diterima berbeda dari jumlah diambil — catatan alasan wajib diisi.');
        }

        $handover->update([
            'status' => 'lunas', 'confirmed_by' => $admin->id, 'confirmed_at' => now(),
            'received_amount' => $received, 'variance_note' => $note, 'proof_path' => $proofPath,
        ]);

        $variance = round($received - $expected, 2);
        ActivityLogger::log('cash.confirmed', "Mengonfirmasi setoran #{$handover->id} lunas (diambil Rp".number_format($expected, 0, ',', '.').', diterima Rp'.number_format($received, 0, ',', '.').($variance != 0 ? ', selisih Rp'.number_format($variance, 0, ',', '.').": {$note}" : '').')', $handover, [
            'diambil' => $expected, 'diterima' => $received, 'selisih' => $variance,
        ], $admin);

        return $handover;
    }
}
