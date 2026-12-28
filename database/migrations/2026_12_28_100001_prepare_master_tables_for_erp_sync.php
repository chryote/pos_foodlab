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
            $table->unsignedBigInteger('erp_id')->nullable()->unique()->after('id');
            $table->unsignedInteger('series')->default(1)->after('code');
        });

        DB::statement("ALTER TABLE companies MODIFY type VARCHAR(30) NOT NULL DEFAULT 'Utama'");

        DB::table('companies')->whereIn('type', ['holding', 'penjualan'])->update(['type' => 'Utama']);
        DB::table('companies')->where('type', 'produksi')->update(['type' => 'Bahan']);
        DB::table('companies')->where('type', 'packing')->update(['type' => 'Packing']);
        DB::table('companies')->where('type', 'pengiriman')->update(['type' => 'Kelengkapan']);

        Schema::table('outlets', function (Blueprint $table) {
            $table->unsignedBigInteger('erp_id')->nullable()->unique()->after('id');
            $table->string('code', 50)->nullable()->after('company_id');
        });

        Schema::table('employees', function (Blueprint $table) {
            $table->unsignedBigInteger('erp_id')->nullable()->unique()->after('id');
            $table->string('name', 150)->nullable()->after('company_id');
        });

        Schema::table('employees', function (Blueprint $table) {
            $table->dropForeign(['user_id']);
        });

        DB::statement('ALTER TABLE employees MODIFY user_id BIGINT UNSIGNED NULL');
        DB::statement('ALTER TABLE employees MODIFY base_salary DECIMAL(14, 2) NOT NULL DEFAULT 0.00');
        DB::statement('ALTER TABLE employees MODIFY joined_at DATE NULL');

        Schema::table('employees', function (Blueprint $table) {
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->dropForeign(['user_id']);
            $table->dropUnique(['erp_id']);
            $table->dropColumn(['erp_id', 'name']);
        });

        Schema::table('employees', function (Blueprint $table) {
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });

        Schema::table('outlets', function (Blueprint $table) {
            $table->dropUnique(['erp_id']);
            $table->dropColumn(['erp_id', 'code']);
        });

        Schema::table('companies', function (Blueprint $table) {
            $table->dropUnique(['erp_id']);
            $table->dropColumn(['erp_id', 'series']);
        });
    }
};
