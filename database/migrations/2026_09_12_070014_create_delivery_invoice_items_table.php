<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('delivery_invoice_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('delivery_invoice_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ingredient_id')->constrained()->cascadeOnDelete();
            $table->decimal('qty_kirim', 14, 4);
            $table->decimal('qty_real', 14, 4);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('delivery_invoice_items');
    }
};
