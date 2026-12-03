<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pesan_programs', function (Blueprint $table) {
            // Status mentah terakhir dari Midtrans (settlement, pending, expire, dst.)
            $table->string('midtrans_status')->nullable()->after('order_id');
            // Kapan terakhir kali status dicek ke Midtrans
            $table->timestamp('payment_synced_at')->nullable()->after('midtrans_status');
            // Kapan pembayaran dinyatakan lunas (DP/Full)
            $table->timestamp('paid_at')->nullable()->after('payment_synced_at');
            // Penanda kuota promo/referral sudah dihitung (idempotensi)
            $table->timestamp('code_usage_counted_at')->nullable()->after('paid_at');

            $table->index('order_id');
            $table->index(['status', 'created_at']);
        });

        // Pesanan lama sudah menaikkan used_count saat pendaftaran (perilaku
        // lama). Tandai sudah dihitung supaya tidak terhitung dua kali ketika
        // pesanan lama itu nanti lunas.
        DB::table('pesan_programs')
            ->where(function ($q) {
                $q->whereNotNull('promo_code_id')->orWhereNotNull('referral_code_id');
            })
            ->update(['code_usage_counted_at' => DB::raw('created_at')]);

        // Pesanan yang sudah lunas: isi paid_at dari updated_at sebagai perkiraan.
        DB::table('pesan_programs')
            ->whereIn('status', ['paid_full', 'paid_dp', 'dp', 'full'])
            ->whereNull('paid_at')
            ->update(['paid_at' => DB::raw('updated_at')]);
    }

    public function down(): void
    {
        Schema::table('pesan_programs', function (Blueprint $table) {
            $table->dropIndex(['order_id']);
            $table->dropIndex(['status', 'created_at']);
            $table->dropColumn(['midtrans_status', 'payment_synced_at', 'paid_at', 'code_usage_counted_at']);
        });
    }
};
