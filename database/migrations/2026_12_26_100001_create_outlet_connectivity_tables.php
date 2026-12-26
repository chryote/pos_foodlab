<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('outlet_pos_statuses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->unique()->constrained('outlets')->cascadeOnDelete();
            $table->foreignId('kasir_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('last_seen_at')->nullable()->index();
            $table->timestamp('last_online_at')->nullable();
            $table->timestamp('last_offline_started_at')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->unsignedInteger('pending_offline_count')->default(0);
            $table->unsignedInteger('failed_offline_count')->default(0);
            $table->string('last_error', 500)->nullable();
            $table->string('last_ip', 45)->nullable();
            $table->json('client_info')->nullable();
            $table->json('last_sync_summary')->nullable();
            $table->timestamps();
        });

        Schema::create('outlet_offline_incidents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->constrained('outlets')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('event_type', 30)->index();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->unsignedInteger('duration_seconds')->nullable();
            $table->unsignedInteger('offline_orders_count')->default(0);
            $table->unsignedInteger('synced_orders_count')->default(0);
            $table->unsignedInteger('failed_orders_count')->default(0);
            $table->unsignedInteger('warnings_count')->default(0);
            $table->json('client_info')->nullable();
            $table->json('details')->nullable();
            $table->timestamp('created_at')->useCurrent()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('outlet_offline_incidents');
        Schema::dropIfExists('outlet_pos_statuses');
    }
};
