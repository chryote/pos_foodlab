<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 10 KAS — skema baru (belum ada di ERD_Skema_Database_STK_SCM_SDM_v1.md,
 * dirancang saat implementasi sesuai keputusan di sesi perencanaan besar:
 * 1 handover bisa mencakup banyak shift sekaligus (pivot cash_handover_shifts),
 * dan Admin Pusat (bukan SPV) yang menandai "Lunas".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cash_handovers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->constrained()->cascadeOnDelete();
            $table->foreignId('spv_id')->constrained('users')->cascadeOnDelete();
            $table->decimal('total_kas_fisik', 14, 2);
            $table->enum('status', ['diambil', 'disetor', 'lunas'])->default('diambil');
            $table->timestamp('taken_at');
            $table->timestamp('deposited_at')->nullable();
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('cash_handover_shifts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cash_handover_id')->constrained()->cascadeOnDelete();
            $table->foreignId('shift_id')->unique()->constrained()->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_handover_shifts');
        Schema::dropIfExists('cash_handovers');
    }
};
