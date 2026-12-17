<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->enum('method', ['tunai', 'kupon', 'qris']);
            $table->decimal('amount', 14, 2);
            $table->decimal('tunai_dibayar', 14, 2)->nullable();
            $table->decimal('kembalian', 14, 2)->nullable();
            $table->enum('status', ['berhasil'])->default('berhasil');
            $table->timestamp('paid_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payments');
    }
};
