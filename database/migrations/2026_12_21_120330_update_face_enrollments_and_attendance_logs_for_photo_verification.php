<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('face_enrollments', function (Blueprint $table) {
            $table->text('embedding_data')->nullable()->change();
            $table->string('photo_path', 500)->nullable()->after('embedding_data');
        });

        Schema::table('attendance_logs', function (Blueprint $table) {
            $table->string('method', 30)->default('photo')->change();
            $table->string('photo_path', 500)->nullable()->after('method');
            $table->string('verification_status', 20)->default('menunggu')->index()->after('photo_path');
            $table->foreignId('verified_by')->nullable()->after('verification_status')->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable()->after('verified_by');
            $table->string('review_note', 500)->nullable()->after('reviewed_at');
        });

        if (Schema::hasTable('attendance_logs')) {
            DB::table('attendance_logs')->where('method', 'face_recognition')->update(['verification_status' => 'sesuai']);
        }
    }

    public function down(): void
    {
        Schema::table('attendance_logs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('verified_by');
            $table->dropColumn(['photo_path', 'verification_status', 'reviewed_at', 'review_note']);
        });

        Schema::table('face_enrollments', function (Blueprint $table) {
            $table->dropColumn('photo_path');
        });
    }
};
