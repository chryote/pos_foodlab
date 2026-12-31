<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('brands')) {
            Schema::create('brands', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('erp_id')->nullable()->unique();
                $table->string('name', 150);
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        }

        if (Schema::hasTable('outlets') && ! Schema::hasColumn('outlets', 'brand_id')) {
            Schema::table('outlets', function (Blueprint $table): void {
                $table->foreignId('brand_id')
                    ->nullable()
                    ->after('company_id')
                    ->constrained('brands')
                    ->nullOnDelete();
            });
        }

        if (Schema::hasTable('products') && ! Schema::hasColumn('products', 'brand_id')) {
            Schema::table('products', function (Blueprint $table): void {
                $table->foreignId('brand_id')
                    ->nullable()
                    ->after('category_id')
                    ->constrained('brands')
                    ->nullOnDelete();
            });
        }

        if (Schema::hasTable('ingredients') && ! Schema::hasColumn('ingredients', 'brand_id')) {
            Schema::table('ingredients', function (Blueprint $table): void {
                $table->foreignId('brand_id')
                    ->nullable()
                    ->after('id')
                    ->constrained('brands')
                    ->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('ingredients') && Schema::hasColumn('ingredients', 'brand_id')) {
            Schema::table('ingredients', function (Blueprint $table): void {
                $table->dropConstrainedForeignId('brand_id');
            });
        }

        if (Schema::hasTable('products') && Schema::hasColumn('products', 'brand_id')) {
            Schema::table('products', function (Blueprint $table): void {
                $table->dropConstrainedForeignId('brand_id');
            });
        }

        if (Schema::hasTable('outlets') && Schema::hasColumn('outlets', 'brand_id')) {
            Schema::table('outlets', function (Blueprint $table): void {
                $table->dropConstrainedForeignId('brand_id');
            });
        }

        Schema::dropIfExists('brands');
    }
};
