<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE payroll_periods MODIFY status ENUM('draft','final','dibayar') NOT NULL DEFAULT 'draft'");

        Schema::table('payroll_periods', function (Blueprint $table) {
            $table->date('paid_on')->nullable()->after('generated_at');
            $table->foreignId('paid_by')->nullable()->after('paid_on')->constrained('users')->nullOnDelete();
            $table->string('payment_note', 500)->nullable()->after('paid_by');
        });
    }

    public function down(): void
    {
        Schema::table('payroll_periods', function (Blueprint $table) {
            $table->dropConstrainedForeignId('paid_by');
            $table->dropColumn(['paid_on', 'payment_note']);
        });

        DB::statement("UPDATE payroll_periods SET status = 'final' WHERE status = 'dibayar'");
        DB::statement("ALTER TABLE payroll_periods MODIFY status ENUM('draft','final') NOT NULL DEFAULT 'draft'");
    }
};
