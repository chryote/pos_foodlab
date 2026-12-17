<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('warehouse_stock_movements', function (Blueprint $table) {
            // Dipakai koreksi stok manual (penyesuaian): alasan & siapa yang mengubah.
            // Nullable — gerakan otomatis (produksi_masuk/keluar_ke_packing) tidak memakainya.
            $table->string('note')->nullable()->after('ref_id');
            $table->foreignId('created_by')->nullable()->after('note')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('warehouse_stock_movements', function (Blueprint $table) {
            $table->dropConstrainedForeignId('created_by');
            $table->dropColumn('note');
        });
    }
};
