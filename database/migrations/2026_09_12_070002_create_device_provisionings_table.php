<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('device_provisionings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->constrained()->cascadeOnDelete();
            $table->string('device_token')->unique();
            $table->foreignId('provisioned_by')->constrained('users')->cascadeOnDelete();
            $table->timestamp('provisioned_at');
            $table->enum('status', ['aktif', 'dinonaktifkan'])->default('aktif');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('device_provisionings');
    }
};
