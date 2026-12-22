<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('receipt_formats', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->string('header_image_path')->nullable();
            $table->string('qris_image_path')->nullable();
            $table->string('header_subtitle', 120)->nullable();
            $table->string('footer_text', 300)->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('receipt_formats');
    }
};
