<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Riwayat Pembayaran: satu pembayaran = satu baris. Baris tidak pernah dihapus; salah input di-void
 * (dibatalkan_at + alasan_batal), dan refund adalah baris tersendiri (nominal tetap positif, tanda dari `jenis`).
 *
 * pesan_program_id memakai ON DELETE RESTRICT: pesanan yang sudah punya pembayaran tidak bisa dihapus permanen
 * (forceDelete). Soft delete pesanan tidak menyentuh baris ini, jadi tetap boleh. Kolom pelaku memakai SET NULL
 * supaya baris pembayaran bertahan walau akun adminnya dihapus (akun yang tercatat di log aktivitas sudah ditolak
 * penghapusannya oleh User::hasTransactionalData).
 *
 * midtrans_order_id unik (nullable): satu transaksi Midtrans tidak bisa tercatat dua kali, apa pun yang memicunya
 * (webhook ganda, sinkron manual, cron). NULL boleh berulang (pembayaran manual/migrasi).
 *
 * Nama index dan FK dibuat eksplisit dan <= 64 karakter (batas MySQL). Idempoten: dilewati bila tabel sudah ada.
 * Rollback MENGHAPUS seluruh riwayat pembayaran; backup database dulu.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pembayaran_pesanan')) {
            return;
        }

        Schema::create('pembayaran_pesanan', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pesan_program_id')->constrained('pesan_programs')->restrictOnDelete();

            // dp, pelunasan, penuh, refund
            $table->string('jenis', 20);
            // Rupiah tanpa biaya admin. Refund tetap positif; tandanya dihitung dari `jenis`.
            $table->unsignedBigInteger('nominal');
            // Biaya channel Midtrans bila ada. Tidak masuk omzet.
            $table->unsignedBigInteger('admin_fee')->default(0);
            // midtrans, manual, migrasi
            $table->string('sumber', 20);
            // Midtrans: qris, bank_transfer, dst. Manual: tunai, transfer_langsung, edc, lainnya.
            $table->string('metode', 30)->nullable();
            $table->string('midtrans_order_id')->nullable()->unique();
            // Tanggal uang diterima; dasar omzet (basis kas).
            $table->dateTime('dibayar_at');
            $table->string('no_kwitansi', 100)->nullable();
            // Path di disk private (bukan URL publik).
            $table->string('bukti_bayar')->nullable();
            $table->text('catatan')->nullable();

            $table->foreignId('dicatat_oleh')->nullable()->constrained('users')->nullOnDelete();
            // Hasil backfill yang nominal/tanggalnya tidak pasti; kosongnya daftar ini tanda backfill tuntas.
            $table->boolean('perlu_rekonsiliasi')->default(false);

            // Void (hanya super-admin)
            $table->dateTime('dibatalkan_at')->nullable();
            $table->foreignId('dibatalkan_oleh')->nullable()->constrained('users')->nullOnDelete();
            $table->text('alasan_batal')->nullable();

            $table->timestamps();

            $table->index(['pesan_program_id', 'dibatalkan_at'], 'pembayaran_pesanan_pesanan_batal_index');
            $table->index(['dibayar_at', 'dibatalkan_at'], 'pembayaran_pesanan_bayar_batal_index');
            $table->index('jenis', 'pembayaran_pesanan_jenis_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pembayaran_pesanan');
    }
};
