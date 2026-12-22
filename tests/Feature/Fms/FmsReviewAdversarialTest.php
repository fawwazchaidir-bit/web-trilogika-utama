<?php

use App\Models\FmsOutbox;
use App\Models\FmsOutboxPercobaan;
use App\Models\PembayaranPesanan;
use App\Models\PesanProgram;
use Database\Seeders\JsonDataSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\FmsFixtures;
use Tests\Support\PembayaranFixtures as F;

/**
 * Temuan review independen (tahap WA4) atas integrasi FMS di web utama. Tiap tes di sini lahir dari jalur konkret yang
 * ditemukan saat meninjau kode, dibuktikan GAGAL dulu terhadap kode sebelum perbaikan, lalu dikunci.
 */
beforeEach(function () {
    F::siapkanPeran();
    $this->travelTo(Carbon::parse('2026-12-08 10:00:00', 'Asia/Jakarta'));
});

/** Subkelas pembuka untuk mengakses bagian terproteksi JsonDataSeeder dari tes (nama berbeda dari helper tes seeder lain). */
function seederFmsTerbuka(): JsonDataSeeder
{
    $seeder = new class extends JsonDataSeeder
    {
        public function kosongkan(): void
        {
            $this->truncateTables();
        }

        /** @return list<string> */
        public function daftarKosongkan(): array
        {
            return $this->tablesToTruncate;
        }
    };
    $seeder->setCommand(Mockery::mock(Command::class)->shouldIgnoreMissing());

    return $seeder;
}

it('JsonDataSeeder mengosongkan outbox FMS dan riwayatnya sebelum buku pembayaran dan pesanan (anak lebih dulu), di semua driver', function () {
    $daftar = seederFmsTerbuka()->daftarKosongkan();

    // Seeder mematikan FK_CHECKS lalu mengosongkan pembayaran_pesanan dan pesan_programs: baris outbox yang tertinggal menjadi yatim dan
    // menempel ke pembayaran BARU yang kebetulan memakai id sama (pembayaran_pesanan_id UNIQUE), sehingga pembayaran baru itu tidak pernah
    // dilaporkan ke FMS (buatBaris mengembalikan baris yatim sebagai "sudah ada") dan baris yatim dikirim ulang ke FMS.
    expect($daftar)->toContain('fms_outbox_percobaan', 'fms_outbox')
        ->and(array_search('fms_outbox_percobaan', $daftar, true))->toBeLessThan(array_search('fms_outbox', $daftar, true))
        ->and(array_search('fms_outbox', $daftar, true))->toBeLessThan(array_search('pembayaran_pesanan', $daftar, true))
        ->and(array_search('fms_outbox', $daftar, true))->toBeLessThan(array_search('pesan_programs', $daftar, true));
});

it('JsonDataSeeder benar-benar mengosongkan outbox FMS bersama pesanan, sehingga baris yatim tidak menempel ke pembayaran baru ber-id sama', function () {
    if (DB::getDriverName() !== 'sqlite') {
        $this->markTestSkipped('TRUNCATE adalah DDL di MySQL/MariaDB; perilaku diuji pada SQLite, urutan daftar pada semua driver.');
    }

    $lama = FmsFixtures::outboxSiap();
    FmsOutboxPercobaan::query()->forceCreate(['fms_outbox_id' => $lama->id, 'tipe' => 'POST', 'http_status' => 201, 'ringkasan' => 'uji']);
    expect(FmsOutbox::query()->count())->toBe(1)->and(FmsOutboxPercobaan::query()->count())->toBe(1);

    seederFmsTerbuka()->kosongkan();

    expect(PesanProgram::query()->count())->toBe(0)
        ->and(PembayaranPesanan::query()->count())->toBe(0)
        ->and(FmsOutbox::query()->count())->toBe(0)
        ->and(FmsOutboxPercobaan::query()->count())->toBe(0);

    // Pembayaran baru hasil impor yang kebetulan memakai id lama mendapat baris outbox SENDIRI (tidak mewarisi baris pembayaran lama)
    $baru = FmsFixtures::outboxSiap('FULL', ['nama' => 'Peserta Hasil Impor']);
    expect($baru->id)->toBe(1)
        ->and($baru->pembayaran_pesanan_id)->toBe(1)
        ->and($baru->percobaan)->toBe(0)
        ->and(FmsOutboxPercobaan::query()->count())->toBe(0);
});

it('kode baru terpasang tetapi migrasi kolom transaksi Midtrans belum jalan: pembayaran tetap tercatat, FMS mati tidak boleh menahan uang', function () {
    // Jendela deploy (atau migrate yang terlewat): kolom midtrans_transaction_id/status belum ada di pembayaran_pesanan. Sebelum perbaikan
    // catatDariMidtrans SELALU menulis kolom itu sehingga setiap settlement Midtrans gagal (galat SQL, webhook 500) walau FMS_ENABLED=false.
    Schema::table('pembayaran_pesanan', fn ($tabel) => $tabel->dropColumn(['midtrans_transaction_id', 'midtrans_transaction_status']));
    expect(Schema::hasColumn('pembayaran_pesanan', 'midtrans_transaction_id'))->toBeFalse();

    $pesanan = F::pesanan('FULL');
    $baris = F::layanan()->catatDariMidtrans($pesanan, FmsFixtures::transaksi($pesanan));

    expect($baris)->not->toBeNull()
        ->and($baris->wasRecentlyCreated)->toBeTrue()
        ->and((int) $baris->nominal)->toBe(1500000)
        ->and($pesanan->fresh()->status)->toBe('paid_full')
        ->and((int) $pesanan->fresh()->total_dibayar)->toBe(1500000);
});

it('migrasi kolom transaksi belum jalan dan FMS menyala: uang tetap tercatat dan payload tetap dibangun dari objek transaksi', function () {
    FmsFixtures::aktifkan();
    Schema::table('pembayaran_pesanan', fn ($tabel) => $tabel->dropColumn(['midtrans_transaction_id', 'midtrans_transaction_status']));

    $pesanan = F::pesanan('FULL', ['admin_fee' => 4440, 'nama' => 'Budi Santoso', 'email' => 'budi@example.com']);
    $transaksi = FmsFixtures::transaksi($pesanan);
    $baris = F::layanan()->catatDariMidtrans($pesanan, $transaksi);

    $outbox = FmsOutbox::query()->where('pembayaran_pesanan_id', $baris->id)->sole();

    // Id transaksi tidak tersimpan di buku (kolomnya belum ada), tetapi hook menerima objek transaksi sehingga payload tetap utuh.
    expect($outbox->status_sinkron)->toBe('PENDING')
        ->and($outbox->payload)->toContain('"transactionId":"'.$transaksi->transaction_id.'"');
});

it('kolom transaksi Midtrans yang sudah ada tetap terisi (perilaku normal tidak berubah)', function () {
    $pesanan = F::pesanan('FULL');
    $transaksi = FmsFixtures::transaksi($pesanan);
    $baris = F::layanan()->catatDariMidtrans($pesanan, $transaksi);

    expect($baris->fresh()->midtrans_transaction_id)->toBe($transaksi->transaction_id)
        ->and($baris->fresh()->midtrans_transaction_status)->toBe('settlement');
});
