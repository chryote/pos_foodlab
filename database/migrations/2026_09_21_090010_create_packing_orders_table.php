<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('packing_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('production_batch_id')->constrained()->cascadeOnDelete();
            $table->enum('status', ['menunggu', 'dikemas', 'qc_lolos', 'qc_gagal', 'handover_pengiriman'])->default('menunggu');
            $table->foreignId('packed_by')->constrained('users')->cascadeOnDelete();
            $table->foreignId('qc_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('qc_note')->nullable();
            $table->timestamp('packed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('packing_orders');
    }
};
