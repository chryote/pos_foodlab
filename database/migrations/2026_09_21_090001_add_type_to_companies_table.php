<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->enum('type', ['holding', 'produksi', 'packing', 'pengiriman', 'penjualan'])->nullable()->after('code');
        });

        DB::table('companies')->where('code', 'PENJUALAN')->update(['type' => 'penjualan']);

        DB::statement("ALTER TABLE companies MODIFY type ENUM('holding', 'produksi', 'packing', 'pengiriman', 'penjualan') NOT NULL");
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn('type');
        });
    }
};
