<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('closing_stock_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('closing_stock_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ingredient_id')->constrained()->cascadeOnDelete();
            $table->decimal('stok_sistem', 14, 4);
            $table->decimal('stok_real', 14, 4);
            $table->decimal('selisih', 14, 4);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('closing_stock_items');
    }
};
