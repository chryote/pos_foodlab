<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employee_daily_pins', function (Blueprint $table) {
            $table->dropForeign(['employee_id']);
            $table->dropUnique(['employee_id', 'valid_date']);
        });

        Schema::table('employee_daily_pins', function (Blueprint $table) {
            $table->foreignId('employee_id')->nullable()->change();
            $table->foreign('employee_id')->references('id')->on('employees')->nullOnDelete();
            $table->unique(['user_id', 'valid_date']);
        });
    }

    public function down(): void
    {
        Schema::table('employee_daily_pins', function (Blueprint $table) {
            $table->dropForeign(['employee_id']);
            $table->dropUnique(['user_id', 'valid_date']);
        });

        Schema::table('employee_daily_pins', function (Blueprint $table) {
            $table->foreignId('employee_id')->nullable(false)->change();
            $table->foreign('employee_id')->references('id')->on('employees')->cascadeOnDelete();
            $table->unique(['employee_id', 'valid_date']);
        });
    }
};
