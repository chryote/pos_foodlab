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
            $table->decimal('modal_awal', 14, 2)->nullable()->after('address');
        });

        Schema::table('shifts', function (Blueprint $table) {
            $table->decimal('modal_berikutnya', 14, 2)->nullable()->after('kas_fisik');
        });

        // Backfill modal_awal outlet yang sudah pernah memiliki shift sebelumnya.
        $outlets = DB::table('outlets')->select('id')->get();
        foreach ($outlets as $outlet) {
            $closedModal = DB::table('shifts')
                ->where('outlet_id', $outlet->id)
                ->where('status', 'ditutup')
                ->orderByDesc('id')
                ->value(DB::raw('COALESCE(modal_berikutnya, modal_awal)'));

            $modal = $closedModal ?? DB::table('shifts')
                ->where('outlet_id', $outlet->id)
                ->orderByDesc('id')
                ->value('modal_awal');

            if ($modal !== null) {
                DB::table('outlets')->where('id', $outlet->id)->update(['modal_awal' => $modal]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('shifts', function (Blueprint $table) {
            $table->dropColumn('modal_berikutnya');
        });

        Schema::table('outlets', function (Blueprint $table) {
            $table->dropColumn('modal_awal');
        });
    }
};
