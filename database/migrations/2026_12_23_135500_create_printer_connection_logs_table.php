<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Log diagnostik kegagalan koneksi/cetak printer thermal (Bluetooth/USB) beserta trace handshake dan metrik perangkat.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('printer_connection_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->nullable()->constrained('outlets')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('mode', 20)->index();
            $table->string('operation', 30)->index();
            $table->string('printer_name', 120)->nullable();
            $table->string('device_label', 160)->nullable();
            $table->string('error_name', 80)->nullable();
            $table->string('error_message', 500);
            $table->unsignedInteger('duration_ms')->nullable();
            $table->unsignedInteger('bytes_total')->nullable();
            $table->unsignedInteger('bytes_sent')->nullable();
            $table->json('device_info')->nullable();
            $table->json('handshake')->nullable();
            $table->json('metrics')->nullable();
            $table->string('user_agent', 500)->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('created_at')->useCurrent()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('printer_connection_logs');
    }
};
