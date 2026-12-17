<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Alasan keputusan SPV Regional: tolak PO / retur (wajib) dan perubahan jumlah PO (wajib bila ada yang diubah).
        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->string('decision_note', 500)->nullable()->after('approved_at');
        });

        Schema::table('return_requests', function (Blueprint $table) {
            $table->string('decision_note', 500)->nullable()->after('approved_by');
        });
    }

    public function down(): void
    {
        Schema::table('purchase_orders', fn (Blueprint $t) => $t->dropColumn('decision_note'));
        Schema::table('return_requests', fn (Blueprint $t) => $t->dropColumn('decision_note'));
    }
};
