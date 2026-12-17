<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('packing_order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('packing_order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ingredient_id')->constrained()->cascadeOnDelete();
            $table->decimal('qty_dikemas', 14, 4);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('packing_order_items');
    }
};
