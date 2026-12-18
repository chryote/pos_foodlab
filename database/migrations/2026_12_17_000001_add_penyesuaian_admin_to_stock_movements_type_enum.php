<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE stock_movements MODIFY type ENUM('masuk_invoice','masuk_manual','keluar_penjualan','penyesuaian_closing','keluar_retur_rusak','keluar_retur_kelebihan','buang','koreksi_invoice','penyesuaian_admin') NOT NULL");
    }

    public function down(): void
    {
        DB::statement("ALTER TABLE stock_movements MODIFY type ENUM('masuk_invoice','masuk_manual','keluar_penjualan','penyesuaian_closing','keluar_retur_rusak','keluar_retur_kelebihan','buang','koreksi_invoice') NOT NULL");
    }
};
