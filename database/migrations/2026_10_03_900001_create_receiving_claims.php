<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tagihan selisih penerimaan (2026-10-03): nilai barang yang KURANG diterima outlet (jumlah kurang × harga serah di
 * invoice) DITAGIHKAN ke PT penanggung yang ditetapkan Pusat. Satu invoice paling banyak satu tagihan. Penanggung
 * `outlet` = ditanggung outlet sendiri (tidak ada yang ditagih). Selisih LEBIH tidak menimbulkan tagihan (langsung
 * diterima, hanya dicatat).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('receiving_claims', function (Blueprint $table) {
            $table->id();
            $table->foreignId('delivery_invoice_id')->unique()->constrained('delivery_invoices')->cascadeOnDelete();
            $table->string('responsible', 20);                                   // packing | pengiriman | outlet
            $table->foreignId('company_id')->nullable()->constrained('companies')->nullOnDelete();   // PT yang ditagih
            $table->decimal('amount', 14, 2);
            $table->enum('status', ['ditagihkan', 'diselesaikan', 'ditanggung_outlet'])->default('ditagihkan');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('settled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('settled_at')->nullable();
            $table->string('settle_note')->nullable();
            $table->timestamps();

            $table->index('status');
        });

        // Data yang sudah ada: invoice yang Pusat tetapkan penanggungnya dan ada kekurangan bernilai → tagihan.
        DB::statement("INSERT INTO receiving_claims (delivery_invoice_id, responsible, company_id, amount, status, created_by, created_at, updated_at)
            SELECT di.id, di.responsible,
                CASE di.responsible WHEN 'outlet' THEN o.company_id ELSE (SELECT c.id FROM companies c WHERE c.type = di.responsible LIMIT 1) END,
                x.amount,
                IF(di.responsible = 'outlet', 'ditanggung_outlet', 'ditagihkan'),
                di.approved_by, COALESCE(di.approved_at, di.created_at), NOW()
            FROM delivery_invoices di
            JOIN outlets o ON o.id = di.outlet_id
            JOIN (SELECT delivery_invoice_id, SUM(GREATEST(qty_kirim - qty_real, 0) * unit_price) AS amount FROM delivery_invoice_items GROUP BY delivery_invoice_id) x ON x.delivery_invoice_id = di.id
            WHERE di.responsible IS NOT NULL AND x.amount > 0");
    }

    public function down(): void
    {
        Schema::dropIfExists('receiving_claims');
    }
};
