<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('coupons', function (Blueprint $table) {
            $table->unsignedInteger('usage_limit')->nullable()->default(1)->after('status');
            $table->unsignedInteger('used_count')->default(0)->after('usage_limit');
            $table->unsignedInteger('max_items')->nullable()->after('used_count');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('coupon_id')->nullable()->after('payment_method')->constrained('coupons')->nullOnDelete();
        });

        DB::table('coupons')->where('status', 'terpakai')->where('used_count', 0)->update(['used_count' => 1]);
        DB::statement('UPDATE orders o INNER JOIN coupons c ON c.order_id = o.id SET o.coupon_id = c.id WHERE o.coupon_id IS NULL');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('coupon_id');
        });

        Schema::table('coupons', function (Blueprint $table) {
            $table->dropColumn(['usage_limit', 'used_count', 'max_items']);
        });
    }
};
