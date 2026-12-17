<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Koreksi data untuk 2 perbaikan alur SCM (2026-10-02):
 *  1. Packing sekarang mengurangi stok gudang PT Produksi (movement
 *     `keluar_ke_packing`) — packing_order lama dibuat sebelum itu, jadi
 *     stok gudang menumpuk. Backfill movement + kurangi stok.
 *  2. Dispatch pengiriman sekarang menandai PO 'dikirim' — PO lama yang
 *     sudah punya shipment tapi masih 'dikemas' dikoreksi.
 * Idempotent: baris yang sudah punya movement / sudah berstatus benar dilewati.
 */
return new class extends Migration
{
    public function up(): void
    {
        $produksiId = DB::table('companies')->where('type', 'produksi')->value('id');

        if ($produksiId) {
            $rows = DB::table('packing_order_items as i')
                ->join('packing_orders as p', 'p.id', '=', 'i.packing_order_id')
                ->whereNotExists(function ($q) {
                    $q->select(DB::raw(1))->from('warehouse_stock_movements as m')
                        ->whereColumn('m.ref_id', 'i.packing_order_id')
                        ->whereColumn('m.ingredient_id', 'i.ingredient_id')
                        ->where('m.ref_type', 'packing_orders')
                        ->where('m.type', 'keluar_ke_packing');
                })
                ->get(['i.packing_order_id', 'i.ingredient_id', 'i.qty_dikemas', 'p.packed_at', 'p.created_at']);

            foreach ($rows as $r) {
                DB::table('warehouse_stock_movements')->insert([
                    'company_id' => $produksiId, 'ingredient_id' => $r->ingredient_id, 'type' => 'keluar_ke_packing',
                    'qty' => -$r->qty_dikemas, 'ref_type' => 'packing_orders', 'ref_id' => $r->packing_order_id,
                    'created_at' => $r->packed_at ?? $r->created_at ?? now(),
                ]);

                DB::table('warehouse_stocks')
                    ->where('company_id', $produksiId)->where('ingredient_id', $r->ingredient_id)
                    ->update(['current_stock' => DB::raw('current_stock - '.(float) $r->qty_dikemas)]);
            }
        }

        DB::table('purchase_orders')
            ->where('status', 'dikemas')
            ->whereIn('id', function ($q) {
                $q->select('b.purchase_order_id')->from('shipments as s')
                    ->join('packing_orders as p', 'p.id', '=', 's.packing_order_id')
                    ->join('production_batches as b', 'b.id', '=', 'p.production_batch_id');
            })
            ->update(['status' => 'dikirim']);
    }

    public function down(): void
    {
        // Koreksi data satu arah — tidak dibalik.
    }
};
