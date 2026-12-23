<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('outlets', function (Blueprint $table) {
            $table->string('pin_hash')->nullable()->after('shared_password');
            $table->text('pin_encrypted')->nullable()->after('pin_hash');
            $table->timestamp('pin_updated_at')->nullable()->after('pin_encrypted');
        });

        DB::statement("ALTER TABLE user_outlet_roles MODIFY COLUMN role ENUM('kasir', 'barista', 'spv_regional', 'admin_pusat') NOT NULL");

        Schema::table('attendance_logs', function (Blueprint $table) {
            $table->foreignId('shift_id')->nullable()->after('outlet_id')->constrained('shifts')->nullOnDelete();
        });

        Schema::create('shift_staff', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shift_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->enum('role', ['kasir', 'barista'])->default('barista');
            $table->foreignId('attendance_log_id')->nullable()->constrained('attendance_logs')->nullOnDelete();
            $table->timestamp('assigned_at');
            $table->timestamps();

            $table->unique(['shift_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shift_staff');

        Schema::table('attendance_logs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('shift_id');
        });

        DB::statement("ALTER TABLE user_outlet_roles MODIFY COLUMN role ENUM('kasir', 'spv_regional', 'admin_pusat') NOT NULL");

        Schema::table('outlets', function (Blueprint $table) {
            $table->dropColumn(['pin_hash', 'pin_encrypted', 'pin_updated_at']);
        });
    }
};
