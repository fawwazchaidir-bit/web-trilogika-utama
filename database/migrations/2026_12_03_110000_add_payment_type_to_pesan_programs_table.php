<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pesan_programs', function (Blueprint $table) {
            // Jenis pembayaran aktual menurut Midtrans (qris, gopay, bank_transfer, echannel, ...),
            // untuk rekonsiliasi dengan laporan settlement. Terisi saat sinkron status.
            $table->string('payment_type')->nullable()->after('midtrans_status');
        });
    }

    public function down(): void
    {
        Schema::table('pesan_programs', function (Blueprint $table) {
            $table->dropColumn('payment_type');
        });
    }
};
