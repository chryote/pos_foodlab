<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('menu_schedules', function (Blueprint $table) {
            $table->renameColumn('unavailable_from', 'available_from');
            $table->renameColumn('unavailable_until', 'available_until');
        });
    }

    public function down(): void
    {
        Schema::table('menu_schedules', function (Blueprint $table) {
            $table->renameColumn('available_from', 'unavailable_from');
            $table->renameColumn('available_until', 'unavailable_until');
        });
    }
};
