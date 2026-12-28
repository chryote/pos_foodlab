<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('ledger_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique();
            $table->string('name', 120);
            $table->enum('type', ['asset', 'liability', 'equity', 'revenue', 'expense']);
            $table->boolean('is_system')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        $now = now();
        DB::table('ledger_accounts')->insert([
            ['code' => '1000', 'name' => 'Kas Outlet', 'type' => 'asset', 'is_system' => true, 'created_at' => $now, 'updated_at' => $now],
            ['code' => '1010', 'name' => 'Clearing QRIS', 'type' => 'asset', 'is_system' => true, 'created_at' => $now, 'updated_at' => $now],
            ['code' => '1020', 'name' => 'Kas Dalam Perjalanan', 'type' => 'asset', 'is_system' => true, 'created_at' => $now, 'updated_at' => $now],
            ['code' => '1030', 'name' => 'Bank', 'type' => 'asset', 'is_system' => true, 'created_at' => $now, 'updated_at' => $now],
            ['code' => '1100', 'name' => 'Persediaan Bahan', 'type' => 'asset', 'is_system' => true, 'created_at' => $now, 'updated_at' => $now],
            ['code' => '1200', 'name' => 'Piutang Antar-PT', 'type' => 'asset', 'is_system' => true, 'created_at' => $now, 'updated_at' => $now],
            ['code' => '2000', 'name' => 'Utang Antar-PT', 'type' => 'liability', 'is_system' => true, 'created_at' => $now, 'updated_at' => $now],
            ['code' => '2100', 'name' => 'Utang Payroll', 'type' => 'liability', 'is_system' => true, 'created_at' => $now, 'updated_at' => $now],
            ['code' => '2200', 'name' => 'Utang Pengembalian Dana', 'type' => 'liability', 'is_system' => true, 'created_at' => $now, 'updated_at' => $now],
            ['code' => '3000', 'name' => 'Ekuitas Saldo Awal', 'type' => 'equity', 'is_system' => true, 'created_at' => $now, 'updated_at' => $now],
            ['code' => '4000', 'name' => 'Pendapatan Penjualan', 'type' => 'revenue', 'is_system' => true, 'created_at' => $now, 'updated_at' => $now],
            ['code' => '4010', 'name' => 'Pendapatan Antar-PT', 'type' => 'revenue', 'is_system' => true, 'created_at' => $now, 'updated_at' => $now],
            ['code' => '5000', 'name' => 'Harga Pokok Penjualan', 'type' => 'expense', 'is_system' => true, 'created_at' => $now, 'updated_at' => $now],
            ['code' => '5100', 'name' => 'Beban Operasional', 'type' => 'expense', 'is_system' => true, 'created_at' => $now, 'updated_at' => $now],
            ['code' => '5200', 'name' => 'Beban Payroll', 'type' => 'expense', 'is_system' => true, 'created_at' => $now, 'updated_at' => $now],
            ['code' => '5300', 'name' => 'Kerugian Stok', 'type' => 'expense', 'is_system' => true, 'created_at' => $now, 'updated_at' => $now],
            ['code' => '5400', 'name' => 'Selisih Harga Pembelian', 'type' => 'expense', 'is_system' => true, 'created_at' => $now, 'updated_at' => $now],
            ['code' => '5500', 'name' => 'Pendapatan Penyesuaian Stok', 'type' => 'revenue', 'is_system' => true, 'created_at' => $now, 'updated_at' => $now],
            ['code' => '5600', 'name' => 'Promosi Kupon', 'type' => 'expense', 'is_system' => true, 'created_at' => $now, 'updated_at' => $now],
            ['code' => '5700', 'name' => 'Selisih Kas Kurang', 'type' => 'expense', 'is_system' => true, 'created_at' => $now, 'updated_at' => $now],
            ['code' => '5800', 'name' => 'Selisih Kas Lebih', 'type' => 'revenue', 'is_system' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);

        Schema::create('journal_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('outlet_id')->nullable()->constrained()->nullOnDelete();
            $table->date('entry_date');
            $table->string('description', 255);
            $table->string('source_type', 60);
            $table->unsignedBigInteger('source_id')->nullable();
            $table->string('source_key', 160)->unique();
            $table->foreignId('reversal_of_id')->nullable()->unique()->constrained('journal_entries')->restrictOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('is_complete')->default(true);
            $table->text('incomplete_reason')->nullable();
            $table->timestamp('posted_at');
            $table->timestamps();
            $table->index(['company_id', 'entry_date']);
            $table->index(['outlet_id', 'entry_date']);
        });

        Schema::create('journal_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('journal_entry_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ledger_account_id')->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('line_number');
            $table->decimal('debit', 14, 2)->default(0);
            $table->decimal('credit', 14, 2)->default(0);
            $table->string('description', 255)->nullable();
            $table->timestamps();
            $table->unique(['journal_entry_id', 'line_number']);
            $table->index(['ledger_account_id', 'journal_entry_id']);
        });

        Schema::create('ledger_pending_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('outlet_id')->nullable()->constrained()->nullOnDelete();
            $table->date('event_date');
            $table->string('description', 255);
            $table->string('source_type', 60);
            $table->unsignedBigInteger('source_id')->nullable();
            $table->string('source_key', 160)->unique();
            $table->text('reason');
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
            $table->index(['company_id', 'event_date']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ledger_pending_events');
        Schema::dropIfExists('journal_lines');
        Schema::dropIfExists('journal_entries');
        Schema::dropIfExists('ledger_accounts');
    }
};
