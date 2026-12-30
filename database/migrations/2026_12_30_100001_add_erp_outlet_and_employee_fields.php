<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('outlets', function (Blueprint $table): void {
            if (! Schema::hasColumn('outlets', 'area')) {
                $table->string('area', 100)->nullable()->after('address');
            }
            if (! Schema::hasColumn('outlets', 'city_id')) {
                $table->unsignedBigInteger('city_id')->nullable()->after('area');
            }
            if (! Schema::hasColumn('outlets', 'city_name')) {
                $table->string('city_name', 150)->nullable()->after('city_id');
            }
        });

        Schema::table('employees', function (Blueprint $table): void {
            if (! Schema::hasColumn('employees', 'employee_type')) {
                $table->string('employee_type', 20)->default('office')->after('company_id');
            }
            if (! Schema::hasColumn('employees', 'employment_status_name')) {
                $table->string('employment_status_name', 100)->nullable()->after('employment_type');
            }
            if (! Schema::hasColumn('employees', 'daily_payroll_amount')) {
                $table->decimal('daily_payroll_amount', 14, 2)->nullable()->after('base_salary');
            }
            if (! Schema::hasColumn('employees', 'photo_url')) {
                $table->string('photo_url', 500)->nullable()->after('email');
            }
        });
    }

    public function down(): void
    {
        Schema::table('employees', function (Blueprint $table): void {
            $drops = array_values(array_filter(
                ['employee_type', 'employment_status_name', 'daily_payroll_amount', 'photo_url'],
                fn (string $col): bool => Schema::hasColumn('employees', $col)
            ));
            if ($drops !== []) {
                $table->dropColumn($drops);
            }
        });

        Schema::table('outlets', function (Blueprint $table): void {
            $drops = array_values(array_filter(
                ['area', 'city_id', 'city_name'],
                fn (string $col): bool => Schema::hasColumn('outlets', $col)
            ));
            if ($drops !== []) {
                $table->dropColumn($drops);
            }
        });
    }
};
