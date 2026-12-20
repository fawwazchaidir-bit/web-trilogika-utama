<?php

use App\Models\FmsOutbox;
use App\Models\FmsOutboxPercobaan;
use App\Models\PembayaranPesanan;
use App\Models\PesanProgram;
use Database\Seeders\JsonDataSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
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
