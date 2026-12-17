<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchase_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->constrained()->cascadeOnDelete();
            $table->string('po_no')->unique();
            $table->enum('status', [
                'draft',
                'menunggu_approval_spv',
                'disetujui_spv',
                'ditolak_spv',
                'diproses_produksi',
                'dikemas',
                'dikirim',
                'diterima',
            ])->default('draft');
            $table->enum('source', ['auto', 'manual']);
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_orders');
    }
};
