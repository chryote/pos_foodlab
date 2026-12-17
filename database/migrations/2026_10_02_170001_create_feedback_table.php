<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Masukan dari pengguna selama masa review: kategori, pesan, dan konteks otomatis
 * (halaman, browser, ukuran layar) supaya temuan bisa direproduksi tanpa tanya ulang.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('feedback', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->enum('category', ['bug', 'saran', 'pertanyaan', 'fitur', 'lainnya'])->default('saran');
            $table->enum('priority', ['rendah', 'sedang', 'tinggi'])->default('sedang');
            $table->text('message');
            $table->string('page_url', 500)->nullable();
            $table->string('page_title')->nullable();
            $table->string('user_agent', 500)->nullable();
            $table->string('viewport', 20)->nullable();
            $table->string('screenshot_path')->nullable();
            $table->enum('status', ['baru', 'diproses', 'selesai', 'ditolak'])->default('baru')->index();
            $table->text('admin_note')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('feedback');
    }
};
