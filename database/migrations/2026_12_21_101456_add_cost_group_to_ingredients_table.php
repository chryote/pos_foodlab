<?php

use Database\Seeders\ItemMasterSeeder;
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
        Schema::table('ingredients', function (Blueprint $table) {
            $table->string('cost_group', 30)->default('hpp')->after('category');
        });

        DB::table('ingredients')
            ->where('category', 'Operasional')
            ->orWhereIn('code', ItemMasterSeeder::OPERATIONAL_COST_CODES)
            ->update(['cost_group' => 'biaya_operasional']);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('ingredients', function (Blueprint $table) {
            $table->dropColumn('cost_group');
        });
    }
};
