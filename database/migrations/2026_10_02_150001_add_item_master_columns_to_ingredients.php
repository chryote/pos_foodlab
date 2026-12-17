<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Master item bisnis kopi (riset klien: docs/produksi/master_item_stok_produksi_outlet.csv).
 * `unit` tetap menjadi satuan STOK (dasar semua hitungan); satuan beli hanya
 * informasi + pengali konversi. Resep memakai satuan stok yang sama.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ingredients', function (Blueprint $table) {
            $table->string('code', 20)->nullable()->unique()->after('id');
            $table->string('category', 30)->default('Bahan baku')->after('name');
            $table->string('item_form')->nullable()->after('category');
            $table->string('purchase_uom')->nullable()->after('unit');
            // jumlah satuan stok per 1 satuan beli (mis. 600 sachet/case); null = belum dikonfirmasi
            $table->decimal('purchase_conversion', 14, 4)->nullable()->after('purchase_uom');
            // isi bersih per kemasan; null = "sesuai label", belum dikonfirmasi
            $table->decimal('net_content', 14, 4)->nullable()->after('purchase_conversion');
            $table->string('net_content_uom', 10)->nullable()->after('net_content');
            $table->boolean('track_batch')->default(false)->after('net_content_uom');
            $table->boolean('track_expiry')->default(false)->after('track_batch');
            $table->unsignedSmallInteger('shelf_life_days')->nullable()->after('track_expiry');
            // boleh dibeli outlet sendiri saat stok habis / darurat
            $table->boolean('outlet_purchasable')->default(false)->after('shelf_life_days');
            $table->boolean('is_active')->default(true)->after('outlet_purchasable');
            $table->boolean('needs_confirmation')->default(false)->after('is_active');
            $table->text('notes')->nullable()->after('needs_confirmation');
        });
    }

    public function down(): void
    {
        Schema::table('ingredients', function (Blueprint $table) {
            $table->dropUnique(['code']);
            $table->dropColumn(['code', 'category', 'item_form', 'purchase_uom', 'purchase_conversion', 'net_content',
                'net_content_uom', 'track_batch', 'track_expiry', 'shelf_life_days', 'outlet_purchasable',
                'is_active', 'needs_confirmation', 'notes']);
        });
    }
};
