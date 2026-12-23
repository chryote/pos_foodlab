<?php

namespace App\Services\Pos;

use App\Models\Outlet;
use App\Models\PosChecklistItem;
use App\Models\Shift;
use App\Models\ShiftChecklist;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class ShiftService
{
    /** @var list<string> */
    public const CHECKLIST_ITEMS = ['meja', 'tv', 'mesin', 'alat'];

    /**
     * Buka shift untuk kasir di outlet tertentu; memakai modal outlet yang sudah
     * tercatat, atau menyimpan modal awal pertama kali jika belum ada.
     */
    public function open(Outlet $outlet, User|int $kasir, ?float $initialModal = null): Shift
    {
        $kasirId = $kasir instanceof User ? $kasir->id : $kasir;

        return DB::transaction(function () use ($outlet, $kasirId, $initialModal): Shift {
            $lockedOutlet = Outlet::whereKey($outlet->id)->lockForUpdate()->firstOrFail();

            $existing = Shift::where('outlet_id', $lockedOutlet->id)
                ->where('kasir_id', $kasirId)
                ->where('status', 'berjalan')
                ->first();

            if ($existing) {
                return $existing;
            }

            if ($lockedOutlet->modal_awal !== null) {
                $modalAwal = (float) $lockedOutlet->modal_awal;
            } else {
                if ($initialModal === null || $initialModal < 1) {
                    throw new RuntimeException('Modal awal outlet belum dicatat.');
                }

                $modalAwal = $initialModal;
                $lockedOutlet->update(['modal_awal' => $modalAwal]);
            }

            $shift = Shift::create([
                'outlet_id' => $lockedOutlet->id,
                'kasir_id' => $kasirId,
                'modal_awal' => $modalAwal,
                'opened_at' => now(),
                'status' => 'berjalan',
            ]);

            foreach (PosChecklistItem::activeKeys() as $item) {
                ShiftChecklist::create([
                    'shift_id' => $shift->id,
                    'item_key' => $item,
                    'checked_at' => $shift->opened_at,
                ]);
            }

            return $shift;
        });
    }
}
