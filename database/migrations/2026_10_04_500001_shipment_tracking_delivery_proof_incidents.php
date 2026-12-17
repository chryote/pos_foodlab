<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shipments', function (Blueprint $table) {
            $table->string('tracking_no', 100)->nullable()->after('vendor_logistik');           // nomor resi / nomor kendaraan
            $table->unsignedTinyInteger('boxes_picked')->nullable()->after('tracking_no');       // jumlah kardus yang diambil kurir (dicocokkan dengan Packing)
            $table->foreignId('delivered_by')->nullable()->after('delivered_at')->constrained('users')->nullOnDelete();
            $table->string('delivered_source', 20)->nullable()->after('delivered_by');            // spv_pengiriman | outlet
            $table->string('delivered_note', 255)->nullable()->after('delivered_source');
            $table->json('delivered_photo_paths')->nullable()->after('delivered_note');
        });

        Schema::create('shipment_incidents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shipment_id')->constrained('shipments')->cascadeOnDelete();
            $table->string('type', 30);
            $table->text('note');
            $table->json('photo_paths')->nullable();
            $table->foreignId('reported_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['shipment_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shipment_incidents');

        Schema::table('shipments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('delivered_by');
            $table->dropColumn(['tracking_no', 'boxes_picked', 'delivered_source', 'delivered_note', 'delivered_photo_paths']);
        });
    }
};
