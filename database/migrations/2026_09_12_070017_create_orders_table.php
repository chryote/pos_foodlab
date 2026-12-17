<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->constrained()->cascadeOnDelete();
            $table->foreignId('shift_id')->constrained()->cascadeOnDelete();
            $table->foreignId('kasir_id')->constrained('users')->cascadeOnDelete();
            $table->string('invoice_no')->unique();
            $table->unsignedInteger('queue_no');
            $table->decimal('total', 14, 2);
            $table->enum('payment_method', ['tunai', 'kupon', 'qris']);
            $table->enum('status', ['diproses', 'siap', 'diambil', 'dibatalkan'])->default('diproses');
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('orders');
    }
};
