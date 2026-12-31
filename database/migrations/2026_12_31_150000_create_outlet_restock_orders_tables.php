<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('outlet_restock_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('invoice_code', 64)->unique();
            $table->timestamps();

            $table->index(['outlet_id', 'created_at']);
        });

        Schema::create('outlet_restock_order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_restock_order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ingredient_id')->nullable()->constrained()->nullOnDelete();
            $table->string('ingredient_code', 100)->nullable();
            $table->string('ingredient_name');
            $table->string('unit', 50);
            $table->decimal('qty', 14, 4);
            $table->decimal('unit_price', 14, 2);
            $table->decimal('subtotal', 16, 2);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('outlet_restock_order_items');
        Schema::dropIfExists('outlet_restock_orders');
    }
};
