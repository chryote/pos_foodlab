<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('closing_stocks', function (Blueprint $table) {
            $table->unique('shift_id', 'closing_stocks_shift_id_unique');
        });
    }

    public function down(): void
    {
        Schema::table('closing_stocks', function (Blueprint $table) {
            $table->dropUnique('closing_stocks_shift_id_unique');
        });
    }
};
