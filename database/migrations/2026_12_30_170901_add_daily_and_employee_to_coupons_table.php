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
            $table->boolean('is_daily')->default(false)->after('status');
            $table->date('expires_on')->nullable()->change();
            $table->foreignId('employee_id')->nullable()->after('outlet_id')->constrained('employees')->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('coupons')->whereNull('expires_on')->update(['expires_on' => now()->toDateString()]);

        Schema::table('coupons', function (Blueprint $table) {
            $table->dropConstrainedForeignId('employee_id');
            $table->dropColumn('is_daily');
            $table->date('expires_on')->nullable(false)->change();
        });
    }
};
