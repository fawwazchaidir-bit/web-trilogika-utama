<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Simpan id dan status transaksi Midtrans PERMANEN di buku pembayaran (keputusan D13 integrasi FMS).
 *
 * Kontrak FMS mewajibkan midtrans.transactionId (dan transactionStatus settlement|capture) pada setiap pembayaran yang
 * dilaporkan. Sebelumnya nilai itu hanya ada di objek transaksi dari API Midtrans yang dipegang
 * PembayaranService::catatDariMidtrans, tidak disimpan di mana pun. Dengan kolom ini baris susulan (pencocokan celah
 * fms:cocokkan-outbox) dan pelaporan ulang tidak perlu memanggil API Midtrans lagi, dan rekonsiliasi pencairan di masa
 * depan punya kunci pencocokan.
 *
 *  - midtrans_transaction_id     : transaction_id Midtrans (UUID, <= 100 karakter di FMS). Bukan rahasia.
 *  - midtrans_transaction_status : settlement atau capture saat uang dicatat (status Midtrans TERAKHIR yang berubah
 *                                  menjadi refund/expire tersimpan di pesan_programs.midtrans_status, bukan di sini).
 *
 * Aditif dan nullable: baris lama dan baris manual/migrasi tetap NULL (tidak ada yang berubah perilakunya). Hanya
 * PembayaranService::simpanBaris yang mengisinya, pada cabang catatDariMidtrans.
 *
 * Idempoten: tiap kolom dilewati bila sudah ada (mis. ditambahkan manual lewat phpMyAdmin di cPanel). Tanpa ->change()
 * dan tanpa doctrine/dbal (hanya require-dev). Rollback membuang kedua kolom (nilainya hilang; hanya salinan dari Midtrans).
 */
return new class extends Migration
{
    private const TABEL = 'pembayaran_pesanan';

    public function up(): void
    {
        if (! Schema::hasTable(self::TABEL)) {
            return;
        }

        if (! Schema::hasColumn(self::TABEL, 'midtrans_transaction_id')) {
            Schema::table(self::TABEL, function (Blueprint $table) {
                $table->string('midtrans_transaction_id', 100)->nullable();
            });
        }

        if (! Schema::hasColumn(self::TABEL, 'midtrans_transaction_status')) {
            Schema::table(self::TABEL, function (Blueprint $table) {
                $table->string('midtrans_transaction_status', 20)->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['midtrans_transaction_status', 'midtrans_transaction_id'] as $kolom) {
            if (Schema::hasColumn(self::TABEL, $kolom)) {
                Schema::table(self::TABEL, function (Blueprint $table) use ($kolom) {
                    $table->dropColumn($kolom);
                });
            }
        }
    }
};
