<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('packing_orders', function (Blueprint $table) {
            $table->unsignedTinyInteger('box_count')->nullable()->after('handover_note');   // jumlah kardus, diisi saat QC lolos
            $table->json('qc_addenda')->nullable()->after('box_count');                       // koreksi/tambahan bukti setelah QC lolos (hanya menambah)
            $table->json('qc_history')->nullable()->after('qc_addenda');                      // keputusan QC lolos yang dibatalkan lewat "Tarik ke QC"
        });
    }

    public function down(): void
    {
        Schema::table('packing_orders', function (Blueprint $table) {
            $table->dropColumn(['box_count', 'qc_addenda', 'qc_history']);
        });
    }
};
