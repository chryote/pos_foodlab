<?php

namespace App\Console\Commands;

use App\Services\Stk\AutoOrderGenerator;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('stk:check-auto-order')]
#[Description('Cek stok tiap outlet terhadap batas minimum (stock_thresholds), buat/tambah draft Purchase Order otomatis kalau di bawah batas — lihat ERD_Skema_Database_STK_SCM_SDM_v1.md Bagian 3.3-3.4.')]
class CheckAutoOrder extends Command
{
    public function handle(AutoOrderGenerator $generator): int
    {
        $created = $generator->run();

        if (empty($created)) {
            $this->info('Tidak ada item yang perlu di-auto-order — semua stok masih di atas batas minimum.');

            return self::SUCCESS;
        }

        $this->info(count($created).' item purchase order dibuat/ditambahkan:');

        foreach ($created as $item) {
            $this->line("- PO #{$item->purchase_order_id} ({$item->purchaseOrder->po_no}): ingredient_id={$item->ingredient_id}, qty_diminta={$item->qty_diminta}");
        }

        return self::SUCCESS;
    }
}
