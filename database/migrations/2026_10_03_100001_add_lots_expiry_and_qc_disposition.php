<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tahap 1 SPV Produksi (2026-10-03): stok gudang per LOT (kedaluwarsa + FEFO),
 * batch dibatalkan/dimusnahkan, plan-vs-hasil, dan tindak lanjut QC gagal.
 * Invarian: warehouse_stocks.current_stock = SUM(warehouse_stock_lots.qty_remaining).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('warehouse_stock_lots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ingredient_id')->constrained()->cascadeOnDelete();
            $table->foreignId('production_batch_id')->nullable()->constrained()->nullOnDelete();
            $table->string('lot_no');
            $table->string('source', 20);   // produksi | koreksi | stok_awal | rekonsiliasi
            $table->date('expiry_date')->nullable();
            $table->decimal('qty_received', 14, 4);
            $table->decimal('qty_remaining', 14, 4);
            $table->timestamp('received_at')->useCurrent();
            $table->index(['company_id', 'ingredient_id', 'expiry_date']);
            $table->index('expiry_date');
        });

        // Stok yang sudah ada menjadi satu lot "STOK-AWAL" per bahan (tanpa kedaluwarsa).
        $stocks = DB::table('warehouse_stocks')->where('current_stock', '>', 0)->get();
        foreach ($stocks as $s) {
            DB::table('warehouse_stock_lots')->insert([
                'company_id' => $s->company_id, 'ingredient_id' => $s->ingredient_id, 'lot_no' => 'STOK-AWAL', 'source' => 'stok_awal',
                'qty_received' => $s->current_stock, 'qty_remaining' => $s->current_stock, 'received_at' => now(),
            ]);
        }

        Schema::table('production_batch_items', function (Blueprint $table) {
            $table->decimal('qty_rencana', 14, 4)->nullable()->after('qty_dihasilkan');
            $table->date('expiry_date')->nullable()->after('qty_rencana');
        });

        DB::statement("ALTER TABLE production_batches MODIFY status ENUM('diproses','selesai','dibatalkan','dimusnahkan') NOT NULL DEFAULT 'diproses'");
        Schema::table('production_batches', function (Blueprint $table) {
            $table->string('cancel_reason', 30)->nullable()->after('finished_at');
            $table->string('cancel_note')->nullable()->after('cancel_reason');
            $table->foreignId('cancelled_by')->nullable()->after('cancel_note')->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable()->after('cancelled_by');
        });

        DB::statement("ALTER TABLE packing_orders MODIFY status ENUM('menunggu','dikemas','qc_lolos','qc_gagal','handover_pengiriman','dimusnahkan') NOT NULL DEFAULT 'menunggu'");
        Schema::table('packing_orders', function (Blueprint $table) {
            $table->string('qc_fail_reason', 30)->nullable()->after('qc_note');
            $table->timestamp('qc_failed_at')->nullable()->after('qc_fail_reason');
            $table->unsignedTinyInteger('repack_count')->default(0)->after('qc_failed_at');
            $table->string('disposition', 20)->nullable()->after('repack_count');   // kemas_ulang | dimusnahkan
            $table->foreignId('disposition_by')->nullable()->after('disposition')->constrained('users')->nullOnDelete();
            $table->timestamp('disposition_at')->nullable()->after('disposition_by');
            $table->string('disposition_note')->nullable()->after('disposition_at');
        });

        // QC gagal yang sudah ada: isi waktu & alasan bawaan agar statistik mutu konsisten.
        DB::table('packing_orders')->where('status', 'qc_gagal')->update([
            'qc_failed_at' => DB::raw('updated_at'), 'qc_fail_reason' => 'lainnya',
        ]);

        Schema::create('packing_order_item_lots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('packing_order_item_id')->constrained()->cascadeOnDelete();
            $table->foreignId('warehouse_stock_lot_id')->constrained('warehouse_stock_lots')->cascadeOnDelete();
            $table->decimal('qty', 14, 4);
            $table->date('expiry_date')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('packing_order_item_lots');
        Schema::table('packing_orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('disposition_by');
            $table->dropColumn(['qc_fail_reason', 'qc_failed_at', 'repack_count', 'disposition', 'disposition_at', 'disposition_note']);
        });
        DB::statement("ALTER TABLE packing_orders MODIFY status ENUM('menunggu','dikemas','qc_lolos','qc_gagal','handover_pengiriman') NOT NULL DEFAULT 'menunggu'");
        Schema::table('production_batches', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cancelled_by');
            $table->dropColumn(['cancel_reason', 'cancel_note', 'cancelled_at']);
        });
        DB::statement("ALTER TABLE production_batches MODIFY status ENUM('diproses','selesai') NOT NULL DEFAULT 'diproses'");
        Schema::table('production_batch_items', function (Blueprint $table) {
            $table->dropColumn(['qty_rencana', 'expiry_date']);
        });
        Schema::dropIfExists('warehouse_stock_lots');
    }
};
