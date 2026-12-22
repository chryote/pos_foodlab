<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_daily_pins', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->date('valid_date');
            $table->string('pin_hash');
            $table->text('pin_encrypted');
            $table->foreignId('generated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('generated_at');
            $table->timestamp('last_used_at')->nullable();

            $table->unique(['employee_id', 'valid_date']);
            $table->index(['user_id', 'valid_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_daily_pins');
    }
};
