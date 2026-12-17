<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Penanda "sudah dibaca" lonceng tugas per pengguna. Tugas dihitung langsung
 * dari data (tidak tersimpan), jadi yang disimpan adalah TANDA TANGAN kondisi
 * tugas saat dibaca (jumlah + item terbaru + status terlambat). Begitu
 * kondisinya berubah (ada tugas baru / jadi terlambat), tanda tangan tidak
 * cocok lagi dan tugas otomatis kembali "belum dibaca".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('task_reads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('task_key', 60);
            $table->string('signature', 40);
            $table->timestamp('read_at')->useCurrent();

            $table->unique(['user_id', 'task_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('task_reads');
    }
};
