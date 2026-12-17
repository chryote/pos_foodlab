<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Konfirmasi Lunas oleh Admin Pusat kini mencatat jumlah yang benar-benar diterima, catatan bila berbeda, dan bukti setor.
        Schema::table('cash_handovers', function (Blueprint $table) {
            $table->decimal('received_amount', 14, 2)->nullable()->after('total_kas_fisik');
            $table->string('variance_note', 500)->nullable()->after('received_amount');
            $table->string('proof_path')->nullable()->after('variance_note');
        });
    }

    public function down(): void
    {
        Schema::table('cash_handovers', function (Blueprint $table) {
            $table->dropColumn(['received_amount', 'variance_note', 'proof_path']);
        });
    }
};
