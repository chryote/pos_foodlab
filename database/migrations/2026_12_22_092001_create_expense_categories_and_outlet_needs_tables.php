<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('expense_categories', function (Blueprint $table) {
            $table->id();
            $table->string('key', 30)->unique();
            $table->string('name', 100);
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
        });

        $now = now();
        DB::table('expense_categories')->insert([
            ['key' => 'gas', 'name' => 'Gas / LPG', 'is_active' => true, 'sort_order' => 1, 'created_at' => $now, 'updated_at' => $now],
            ['key' => 'kebersihan', 'name' => 'Kebersihan', 'is_active' => true, 'sort_order' => 2, 'created_at' => $now, 'updated_at' => $now],
            ['key' => 'transport', 'name' => 'Transport / parkir', 'is_active' => true, 'sort_order' => 3, 'created_at' => $now, 'updated_at' => $now],
            ['key' => 'lainnya', 'name' => 'Lain-lain', 'is_active' => true, 'sort_order' => 4, 'created_at' => $now, 'updated_at' => $now],
        ]);

        Schema::create('outlet_needs', function (Blueprint $table) {
            $table->id();
            $table->string('name', 150)->unique();
            $table->string('unit', 30)->default('pcs');
            $table->foreignId('expense_category_id')->nullable()->constrained('expense_categories')->nullOnDelete();
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('expense_outlet_needs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('expense_id')->constrained('expenses')->cascadeOnDelete();
            $table->foreignId('outlet_need_id')->constrained('outlet_needs')->restrictOnDelete();
            $table->decimal('qty', 14, 2)->default(1);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('expense_outlet_needs');
        Schema::dropIfExists('outlet_needs');
        Schema::dropIfExists('expense_categories');
    }
};
