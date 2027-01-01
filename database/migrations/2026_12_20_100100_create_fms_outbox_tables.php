<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Outbox integrasi FMS: satu baris = satu pembayaran Midtrans terverifikasi yang harus dilaporkan ke sistem keuangan
 * (invoice otomatis), ditambah riwayat percobaan.
 *
 * fms_outbox
 *  - pembayaran_pesanan_id UNIQUE (FK RESTRICT): satu baris buku pembayaran = paling banyak satu event. Ini penjaga
 *    ganda tingkat database; webhook ganda sudah dicegah lebih awal oleh midtrans_order_id yang unik di buku.
 *  - event_id UNIQUE = payment.externalId ke FMS (`midtrans:<uuid>`), kunci alami pembayaran di sisi FMS.
 *  - payload text: string JSON BEKU yang persis ditandatangani dan dikirim (bukan tipe json: byte-nya harus sama pada
 *    kirim ulang, dan tipe json MariaDB mengubah susunan teks). NULL hanya untuk baris NEEDS_ADMIN yang gagal dibangun
 *    (mis. email tidak sah). Memuat data pribadi peserta; dikosongkan setelah masa retensi (FMS_PAYLOAD_RETENSI_HARI).
 *  - status_sinkron (BUKAN `status`, supaya tidak tertukar dengan pesan_programs.status dan tidak terbaca oleh
 *    pemindai satu-pintu-tulis): PENDING, SENDING, SENT, FAILED_RETRYABLE, NEEDS_ADMIN, IGNORED, DISMISSED.
 *  - next_attempt_at / locked_until: jadwal berikutnya dan lease klaim (pemulihan bila proses mati di tengah kirim).
 *    Klaim memakai UPDATE bersyarat, bukan SKIP LOCKED (tidak ada di MySQL 5.7/MariaDB lama).
 *  - kolom email_* : state pengiriman email invoice/kwitansi, terpisah dari status_sinkron supaya kegagalan SMTP tidak
 *    memblokir sinkron FMS. email_sent_at + klaim atomik = pencegah email ganda.
 *  - fms_request_id: X-Request-Id dari FMS, untuk melapor ke tim FMS. Tidak ada badan permintaan/balasan yang disimpan.
 *
 * fms_outbox_percobaan: riwayat tiap panggilan (POST/STATUS/PDF/EMAIL) untuk halaman detail: status HTTP, alasan,
 * request id, durasi. Tanpa badan dan tanpa header. Dipangkas setelah FMS_PERCOBAAN_RETENSI_HARI.
 *
 * Foreign key pesan_program_id RESTRICT: pesanan yang punya event tidak bisa dihapus permanen (sama dengan buku
 * pembayaran). Pelaku manusia (dibuat_ulang_oleh, diselesaikan_oleh, oleh) SET NULL agar riwayat bertahan walau akunnya dihapus.
 *
 * Nama index dan FK dibuat eksplisit dan <= 64 karakter (batas MySQL). Idempoten: tiap tabel dilewati bila sudah ada.
 * Tanpa ->change() dan tanpa doctrine/dbal. Rollback MENGHAPUS outbox beserta riwayat percobaannya; setelah itu event
 * yang belum terkirim hanya dapat dibangun ulang dengan fms:cocokkan-outbox. Backup database dulu.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('fms_outbox')) {
            Schema::create('fms_outbox', function (Blueprint $table) {
                $table->id();

                $table->unsignedBigInteger('pesan_program_id');
                $table->unsignedBigInteger('pembayaran_pesanan_id');
                $table->string('event_id', 200);
                $table->string('order_uuid', 36);

                $table->text('payload')->nullable();
                $table->char('payload_sha256', 64)->nullable();

                $table->string('status_sinkron', 20)->default('PENDING');
                $table->string('alasan', 60)->nullable();
                $table->string('pesan_terakhir', 500)->nullable();
                $table->unsignedInteger('percobaan')->default(0);
                // n pada kunci idempotensi wp:<externalId>:r<n>; 1 = tanpa sufiks (percobaan pertama dan semua retry otomatis).
                $table->unsignedSmallInteger('resend_seq')->default(1);
                $table->string('idempotency_key', 128);
                $table->dateTime('next_attempt_at')->nullable();
                $table->dateTime('locked_until')->nullable();
                $table->unsignedSmallInteger('last_http_status')->nullable();
                $table->string('fms_request_id', 64)->nullable();
                $table->dateTime('sent_at')->nullable();

                // Dari balasan POST/GET FMS.
                $table->string('fms_invoice_number', 60)->nullable();
                $table->string('fms_document_type', 20)->nullable();
                $table->string('fms_payment_status', 20)->nullable();

                // Email peserta (NULL = belum relevan; diisi PENDING saat sinkron FMS sukses).
                $table->string('status_email', 20)->nullable();
                $table->unsignedInteger('email_percobaan')->default(0);
                $table->dateTime('email_next_attempt_at')->nullable();
                $table->dateTime('email_locked_until')->nullable();
                $table->dateTime('email_sent_at')->nullable();
                $table->string('email_dokumen', 20)->nullable();
                $table->string('email_pesan_terakhir', 500)->nullable();

                // Penanganan manusia (tombol admin).
                $table->unsignedBigInteger('dibuat_ulang_oleh')->nullable();
                $table->unsignedBigInteger('diselesaikan_oleh')->nullable();
                $table->dateTime('diselesaikan_at')->nullable();
                $table->string('catatan_penanganan', 500)->nullable();

                $table->timestamps();

                $table->unique('pembayaran_pesanan_id', 'fms_outbox_pembayaran_unique');
                $table->unique('event_id', 'fms_outbox_event_unique');
                $table->index(['status_sinkron', 'next_attempt_at'], 'fms_outbox_status_next_index');
                $table->index(['status_email', 'email_next_attempt_at'], 'fms_outbox_email_next_index');
                $table->index('pesan_program_id', 'fms_outbox_pesanan_index');
                $table->index('order_uuid', 'fms_outbox_order_uuid_index');

                $table->foreign('pesan_program_id', 'fms_outbox_pesanan_foreign')->references('id')->on('pesan_programs')->restrictOnDelete();
                $table->foreign('pembayaran_pesanan_id', 'fms_outbox_pembayaran_foreign')->references('id')->on('pembayaran_pesanan')->restrictOnDelete();
                $table->foreign('dibuat_ulang_oleh', 'fms_outbox_dibuat_ulang_foreign')->references('id')->on('users')->nullOnDelete();
                $table->foreign('diselesaikan_oleh', 'fms_outbox_diselesaikan_foreign')->references('id')->on('users')->nullOnDelete();
            });
        }

        if (! Schema::hasTable('fms_outbox_percobaan')) {
            Schema::create('fms_outbox_percobaan', function (Blueprint $table) {
                $table->id();

                $table->unsignedBigInteger('fms_outbox_id');
                // POST, STATUS, PDF, EMAIL
                $table->string('tipe', 10);
                $table->string('idempotency_key', 128)->nullable();
                $table->unsignedSmallInteger('http_status')->nullable();
                // code dan reason dari FMS, atau kode lokal.
                $table->string('kode', 60)->nullable();
                $table->string('reason', 60)->nullable();
                $table->string('fms_request_id', 64)->nullable();
                $table->unsignedInteger('durasi_ms')->nullable();
                $table->string('ringkasan', 300)->nullable();
                // Pengguna yang menekan tombol (NULL = command terjadwal).
                $table->unsignedBigInteger('oleh')->nullable();
                $table->dateTime('created_at')->nullable();

                $table->index(['fms_outbox_id', 'created_at'], 'fms_outbox_percobaan_outbox_index');
                $table->index('created_at', 'fms_outbox_percobaan_waktu_index');

                $table->foreign('fms_outbox_id', 'fms_outbox_percobaan_outbox_foreign')->references('id')->on('fms_outbox')->cascadeOnDelete();
                $table->foreign('oleh', 'fms_outbox_percobaan_oleh_foreign')->references('id')->on('users')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('fms_outbox_percobaan');
        Schema::dropIfExists('fms_outbox');
    }
};
