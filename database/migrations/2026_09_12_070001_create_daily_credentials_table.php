<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('daily_credentials', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->constrained()->cascadeOnDelete();
            $table->date('valid_date');
            $table->string('username');
            $table->string('password_hash');
            $table->timestamp('generated_at');

            $table->unique(['outlet_id', 'valid_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('daily_credentials');
    }
};
