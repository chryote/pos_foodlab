<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Perbaikan modul Packing (2026-10-03, setelah audit):
 *  - alasan kemas kurang dari hasil produksi (+ catatan) disimpan di paket, dasar PO susulan otomatis;
 *  - satu batch hanya boleh punya SATU packing order (dobel klik "Mulai Packing" sempat membuat dua).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('packing_orders', function (Blueprint $table) {
            $table->string('shortfall_reason', 30)->nullable()->after('disposition_note');
            $table->string('shortfall_note')->nullable()->after('shortfall_reason');
            $table->unique('production_batch_id', 'packing_orders_production_batch_id_unique');
        });
    }

    public function down(): void
    {
        Schema::table('packing_orders', function (Blueprint $table) {
            $table->dropUnique('packing_orders_production_batch_id_unique');
            $table->dropColumn(['shortfall_reason', 'shortfall_note']);
        });
    }
};
