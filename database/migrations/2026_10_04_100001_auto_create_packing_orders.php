<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Paket (packing order) dibuat OTOMATIS begitu batch pesanan / dari-stok selesai (2026-10-04): SPV Packing tidak lagi
 * menekan "Mulai Packing". Karena itu `packed_by` kini boleh kosong — diisi pengemas yang benar-benar mencatat hasil
 * kemas. Batch selesai yang belum punya paket (data lama) dibuatkan paket berstatus `menunggu`.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE packing_orders MODIFY packed_by BIGINT UNSIGNED NULL');

        DB::statement("INSERT INTO packing_orders (production_batch_id, status, packed_by, repack_count, created_at, updated_at)
            SELECT b.id, 'menunggu', NULL, 0, COALESCE(b.finished_at, NOW()), NOW()
            FROM production_batches b
            WHERE b.status = 'selesai' AND b.kind <> 'stok'
              AND NOT EXISTS (SELECT 1 FROM packing_orders p WHERE p.production_batch_id = b.id)");
    }

    public function down(): void
    {
        DB::statement("DELETE FROM packing_orders WHERE packed_by IS NULL AND status = 'menunggu'");
        DB::statement('UPDATE packing_orders SET packed_by = (SELECT id FROM users ORDER BY id LIMIT 1) WHERE packed_by IS NULL');
        DB::statement('ALTER TABLE packing_orders MODIFY packed_by BIGINT UNSIGNED NOT NULL');
    }
};
