<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_correction_requests', function (Blueprint $table) {
            $table->id();
            $table->string('request_no', 32)->unique();
            $table->foreignId('outlet_id')->constrained()->cascadeOnDelete();
            $table->foreignId('requested_by')->constrained('users')->cascadeOnDelete();
            $table->string('reason', 50);
            $table->string('invoice_code', 64)->nullable();
            $table->foreignId('delivery_invoice_id')->nullable()->constrained('delivery_invoices')->nullOnDelete();
            $table->string('note', 200)->nullable();
            $table->string('status', 20)->default('menunggu')->index();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_note', 500)->nullable();
            $table->string('idempotency_key', 100)->nullable()->unique();
            $table->timestamps();
        });

        Schema::create('stock_correction_request_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('stock_correction_request_id');
            $table->foreign('stock_correction_request_id', 'scr_items_request_fk')
                ->references('id')
                ->on('stock_correction_requests')
                ->cascadeOnDelete();
            $table->foreignId('ingredient_id')->constrained()->cascadeOnDelete();
            $table->decimal('expected_current_stock', 14, 4);
            $table->decimal('counted_qty', 14, 4);
            $table->decimal('applied_delta', 14, 4)->nullable();
            $table->string('lot_no', 50)->nullable();
            $table->date('expiry_date')->nullable();
            $table->foreignId('stock_movement_id')->nullable()->constrained('stock_movements')->nullOnDelete();
            $table->timestamps();

            $table->unique(['stock_correction_request_id', 'ingredient_id'], 'scr_items_request_ingredient_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_correction_request_items');
        Schema::dropIfExists('stock_correction_requests');
    }
};
