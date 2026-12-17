<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('outlets', function (Blueprint $table) {
            $table->string('shared_username', 100)->nullable()->unique()->after('address');
            $table->string('shared_password')->nullable()->after('shared_username');
        });

        Schema::table('companies', function (Blueprint $table) {
            $table->string('shared_username', 100)->nullable()->unique()->after('type');
            $table->string('shared_password')->nullable()->after('shared_username');
        });
    }

    public function down(): void
    {
        Schema::table('outlets', function (Blueprint $table) {
            $table->dropUnique(['shared_username']);
            $table->dropColumn(['shared_username', 'shared_password']);
        });

        Schema::table('companies', function (Blueprint $table) {
            $table->dropUnique(['shared_username']);
            $table->dropColumn(['shared_username', 'shared_password']);
        });
    }
};
