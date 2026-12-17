<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('expenses', function (Blueprint $table) {
            $table->string('goods_photo_path')->nullable()->after('photo_path');   // foto barang yang dibeli (belanja bahan)
            $table->string('review_flag', 255)->nullable()->after('goods_photo_path');   // alasan perlu ditinjau (mis. harga per unit janggal)
        });

        // Belanja bahan: bahan yang dibeli dengan satu nota (satu nominal total). Stok outlet bertambah sebesar `qty`.
        Schema::create('expense_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('expense_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ingredient_id')->constrained()->cascadeOnDelete();
            $table->decimal('qty', 14, 4);
            $table->date('expiry_date')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('expense_items');
        Schema::table('expenses', fn (Blueprint $t) => $t->dropColumn(['goods_photo_path', 'review_flag']));
    }
};
