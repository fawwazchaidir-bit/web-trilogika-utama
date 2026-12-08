<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Riwayat Pembayaran: tiga kolom ringkasan di pesan_programs. Semuanya aditif dan tidak mengubah kolom lama.
 *
 *  - total_tagihan : harga program setelah diskon, TANPA biaya admin; jumlah yang harus dibayar penuh. NULL pada
 *                    pesanan lama sampai command pembayaran:backfill (atau sentuhan pertama PembayaranService).
 *  - total_dibayar : cache SUM pembayaran yang berlaku (dp + pelunasan + penuh - refund). Hanya ditulis PembayaranService.
 *  - lunas_at      : tanggal bayar pembayaran yang membuat pesanan lunas; NULL selama belum lunas.
 *
 * Kolom `harga` tidak berubah arti: tetap nominal tagihan Midtrans untuk transaksi pertama (DP atau penuh).
 *
 * Idempoten: tiap kolom dilewati bila sudah ada (mis. ditambahkan manual lewat phpMyAdmin di cPanel).
 * Tidak memakai ->change() maupun doctrine/dbal (hanya require-dev).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pesan_programs', function (Blueprint $table) {
            if (! Schema::hasColumn('pesan_programs', 'total_tagihan')) {
                $table->unsignedBigInteger('total_tagihan')->nullable()->after('harga');
            }

            if (! Schema::hasColumn('pesan_programs', 'total_dibayar')) {
                $table->unsignedBigInteger('total_dibayar')->default(0)->after('total_tagihan');
            }

            if (! Schema::hasColumn('pesan_programs', 'lunas_at')) {
                $table->dateTime('lunas_at')->nullable()->after('paid_at');
            }
        });
    }

    public function down(): void
    {
        foreach (['total_tagihan', 'total_dibayar', 'lunas_at'] as $kolom) {
            if (Schema::hasColumn('pesan_programs', $kolom)) {
                Schema::table('pesan_programs', function (Blueprint $table) use ($kolom) {
                    $table->dropColumn($kolom);
                });
            }
        }
    }
};
