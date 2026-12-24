<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasColumn('coupons', 'nominal')) {
            Schema::table('coupons', function (Blueprint $table) {
                $table->dropColumn('nominal');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (! Schema::hasColumn('coupons', 'nominal')) {
            Schema::table('coupons', function (Blueprint $table) {
                $table->decimal('nominal', 12, 2)->nullable()->after('status');
            });
        }
    }
};
