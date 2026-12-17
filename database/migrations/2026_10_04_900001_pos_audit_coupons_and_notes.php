<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('coupons', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique();
            $table->enum('status', ['aktif', 'terpakai', 'dibatalkan'])->default('aktif');
            $table->date('expires_on');
            $table->foreignId('outlet_id')->nullable()->constrained()->nullOnDelete();   // kosong = berlaku di semua outlet
            $table->string('note', 200)->nullable();                                     // mis. penerima / alasan (kritik-saran lewat WhatsApp)
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->foreignId('used_outlet_id')->nullable()->constrained('outlets')->nullOnDelete();
            $table->timestamp('used_at')->nullable();
            $table->timestamps();
        });

        Schema::table('cancellation_requests', function (Blueprint $table) {
            $table->timestamp('acknowledged_at')->nullable();   // kasir sudah melihat keputusan SPV (hijau/ditolak)
        });

        Schema::table('cash_handovers', function (Blueprint $table) {
            $table->decimal('expected_amount', 14, 2)->nullable()->after('total_kas_fisik');   // jumlah menurut sistem (kas fisik - modal per shift)
            $table->string('taken_note', 500)->nullable()->after('expected_amount');           // alasan bila yang diambil berbeda dari sistem
        });

        Schema::table('closing_stocks', function (Blueprint $table) {
            $table->decimal('kerugian_nilai', 14, 2)->default(0)->after('has_kerugian');       // nilai rupiah stok yang kurang (biaya produksi)
        });
    }

    public function down(): void
    {
        Schema::table('closing_stocks', fn (Blueprint $t) => $t->dropColumn('kerugian_nilai'));
        Schema::table('cash_handovers', fn (Blueprint $t) => $t->dropColumn(['expected_amount', 'taken_note']));
        Schema::table('cancellation_requests', fn (Blueprint $t) => $t->dropColumn('acknowledged_at'));
        Schema::dropIfExists('coupons');
    }
};
