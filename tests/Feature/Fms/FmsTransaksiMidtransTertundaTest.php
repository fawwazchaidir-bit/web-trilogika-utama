<?php

use App\Models\FmsOutbox;
use App\Models\PembayaranPesanan;
use App\Models\PesanProgram;
use App\Services\Fms\FmsOutboxService;
use App\Services\Fms\FmsPayloadHasil;
use App\Services\Fms\FmsPenanganan;
use App\Services\Fms\FmsPenangananDitolak;
use App\Services\Fms\FmsTransaksiMidtransTertunda;
use App\Services\Payment\MidtransPaymentService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Mockery\MockInterface;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\FmsFixtures as FX;
use Tests\Support\PembayaranFixtures as F;

/**
 * Midtrans yang TIDAK menjawab (jaringan, batas waktu, 5xx, respons tak terbaca) bukan jawaban "transaksi tidak ada".
 *
 * FmsOutboxService::ambilTransaksiMidtrans dulu mengubah semua pengecualian menjadi null, sehingga gangguan sesaat membuat
 * pencocok menulis baris NEEDS_ADMIN yang tidak dikunjungi lagi, dan "Kirim ulang" menurunkan baris FAILED_RETRYABLE ke
 * NEEDS_ADMIN. Kini tiga hasil dibedakan: objek transaksi, null (404 asli atau tanpa order id), dan
 * FmsTransaksiMidtransTertunda (dilempar). Akibat di pemanggil diuji di FmsCocokkanOutboxTest (pencocok) dan
 * FmsKirimUlangTest (Kirim ulang); berkas ini menguji layanan dan jalur admin (FmsPenanganan). Tidak ada jaringan nyata.
 */
beforeEach(function () {
    F::siapkanPeran();
    Cache::flush();
    config(['midtrans.server_key' => 'SB-Mid-server-TEST']);
});

/** Pembayaran kartu capture (fraud_status hanya hidup di Midtrans, jadi bangun ulang memanggil API): [pesanan, buku, baris outbox]. */
function tmtKartu(): array
{
    $baris = FX::outboxSiap('FULL', [], ['transaction_status' => 'capture', 'payment_type' => 'credit_card', 'fraud_status' => 'accept']);

    return [
        PesanProgram::query()->findOrFail($baris->pesan_program_id),
        PembayaranPesanan::query()->findOrFail($baris->pembayaran_pesanan_id),
        $baris,
    ];
}

function tmtPalsukan(?object $balasan, ?int $kali = 1): void
{
    test()->partialMock(MidtransPaymentService::class, function (MockInterface $mock) use ($balasan, $kali) {
        $ekspektasi = $mock->shouldReceive('fetchStatus');
        $kali === null ? $ekspektasi->never() : $ekspektasi->times($kali);

        if ($balasan instanceof Throwable) {
            $ekspektasi->andThrow($balasan);
        } else {
            $ekspektasi->andReturn($balasan);
        }
    });
}

it('Midtrans tidak menjawab: bangunHasil melempar FmsTransaksiMidtransTertunda, bukan hasil "tidak diketahui"', function (Closure $buatGalat) {
    [$pesanan, $buku] = tmtKartu();
    tmtPalsukan($buatGalat());

    expect(fn () => app(FmsOutboxService::class)->bangunHasil($pesanan, $buku, null, true))
        ->toThrow(FmsTransaksiMidtransTertunda::class, 'Midtrans tidak menjawab saat mengambil status transaksi');
})->with([
    'jaringan putus' => [fn () => new RuntimeException('CURL Error: Could not resolve host', 6)],
    'batas waktu curl' => [fn () => new RuntimeException('CURL Error: Operation timed out', 28)],
    'HTTP 500 dari Midtrans' => [fn () => new RuntimeException('Midtrans API is returning API error. HTTP status code: 500', 500)],
    'kunci server ditolak' => [fn () => new RuntimeException('Midtrans API is returning API error. HTTP status code: 401', 401)],
    'respons 200 bukan objek JSON' => [fn () => new UnexpectedValueException('Respons Midtrans bukan JSON objek (tipe: null)')],
]);

it('pesan pengecualian hanya memuat nama kelas galat dan log memuat kelas + kode numerik: tanpa pesan sumber, order id, nama, atau email peserta', function () {
    Log::spy();
    [$pesanan, $buku] = tmtKartu();
    $rahasia = 'RAHASIA-dari-respons-Midtrans budi@example.com '.$buku->midtrans_order_id;
    tmtPalsukan(new RuntimeException($rahasia, 28));

    try {
        app(FmsOutboxService::class)->bangunHasil($pesanan, $buku, null, true);
        $this->fail('Seharusnya melempar FmsTransaksiMidtransTertunda.');
    } catch (FmsTransaksiMidtransTertunda $e) {
        expect($e->getMessage())->toBe('Midtrans tidak menjawab saat mengambil status transaksi (RuntimeException).')
            ->and($e->getPrevious())->toBeNull();
    }

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $pesan, array $konteks = []) => str_contains($pesan, 'ditunda, bukan disimpulkan')
            && $konteks == ['pembayaran_id' => $buku->id, 'exception' => RuntimeException::class, 'kode' => 28])
        ->once();
});

it('Midtrans menjawab 404 asli (null): TIDAK dilempar, pembangun menahan kartu capture dengan FRAUD_STATUS_TIDAK_DIKETAHUI (bukan tertunda)', function () {
    [$pesanan, $buku] = tmtKartu();
    tmtPalsukan(null);

    $hasil = app(FmsOutboxService::class)->bangunHasil($pesanan, $buku, null, true);

    expect($hasil->siapKirim())->toBeFalse()
        ->and($hasil->alasan)->toBe(FmsPayloadHasil::FRAUD_STATUS_TIDAK_DIKETAHUI);
});

it('buku tanpa id transaksi + Midtrans 404 asli: ditahan DATA_TIDAK_LENGKAP; Midtrans mati: tertunda', function () {
    $baris = FX::outboxSiap();
    DB::table('pembayaran_pesanan')->where('id', $baris->pembayaran_pesanan_id)->update(['midtrans_transaction_id' => null, 'midtrans_transaction_status' => null]);
    $pesanan = PesanProgram::query()->findOrFail($baris->pesan_program_id);
    $buku = PembayaranPesanan::query()->findOrFail($baris->pembayaran_pesanan_id);

    tmtPalsukan(null);
    $hasil = app(FmsOutboxService::class)->bangunHasil($pesanan, $buku, null, true);
    expect($hasil->siapKirim())->toBeFalse()->and($hasil->alasan)->toBe(FmsPayloadHasil::DATA_TIDAK_LENGKAP);

    tmtPalsukan(new RuntimeException('mati'));
    expect(fn () => app(FmsOutboxService::class)->bangunHasil($pesanan, $buku, null, true))->toThrow(FmsTransaksiMidtransTertunda::class);
});

it('tanpa order id Midtrans tidak ada yang ditanyakan ke API: jawaban pasti dari pembangun (ID_TIDAK_VALID), bukan tertunda', function () {
    [$pesanan, $buku] = tmtKartu();
    DB::table('pembayaran_pesanan')->where('id', $buku->id)->update(['midtrans_order_id' => '']);
    tmtPalsukan(null, kali: null);

    $hasil = app(FmsOutboxService::class)->bangunHasil($pesanan, $buku->fresh(), null, true);

    expect($hasil->siapKirim())->toBeFalse()->and($hasil->alasan)->toBe(FmsPayloadHasil::ID_TIDAK_VALID);
});

it('pembangunan tanpa izin ambil dari Midtrans tidak memanggil API (bolehAmbilDariMidtrans = false), jadi tidak pernah tertunda', function () {
    [$pesanan, $buku] = tmtKartu();
    tmtPalsukan(new RuntimeException('tidak boleh dipanggil'), kali: null);

    // Tanpa izin ambil: pembangun memakai buku (capture tanpa objek transaksi = fraud status tidak diketahui), tanpa jaringan.
    $hasil = app(FmsOutboxService::class)->bangunHasil($pesanan, $buku, null, false);

    expect($hasil->siapKirim())->toBeFalse()->and($hasil->alasan)->toBe(FmsPayloadHasil::FRAUD_STATUS_TIDAK_DIKETAHUI);
});

it('hook webhook yang NYATA (PembayaranService) atas capture tanpa fraud_status tidak memanggil Midtrans: baris ditahan, bukan tertunda', function () {
    FX::aktifkan();
    tmtPalsukan(new RuntimeException('tidak boleh dipanggil'), kali: null);
    $pesanan = F::pesanan('FULL', ['admin_fee' => 4440, 'nama' => 'Budi Santoso', 'email' => 'budi@example.com', 'no_hp' => '081234567890', 'instansi' => 'PT Maju Jaya']);
    $transaksi = (array) FX::transaksi($pesanan, ['transaction_status' => 'capture', 'payment_type' => 'credit_card']);
    unset($transaksi['fraud_status']);

    $buku = F::layanan()->catatDariMidtrans($pesanan, (object) $transaksi)->fresh();
    $baris = FmsOutbox::query()->where('pembayaran_pesanan_id', $buku->id)->sole();

    expect($buku->nominal)->toBe(1500000)
        ->and($baris->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN)
        ->and($baris->alasan)->toBe(FmsPayloadHasil::FRAUD_STATUS_TIDAK_DIKETAHUI);
});

it('admin menekan "Bangun ulang & kirim" saat Midtrans tidak menjawab: ditolak dengan pesan jelas, baris dan Log Aktivitas tidak berubah', function () {
    [, , $baris] = tmtKartu();
    DB::table('fms_outbox')->where('id', $baris->id)->update([
        'status_sinkron' => FmsOutbox::FAILED_RETRYABLE, 'percobaan' => 1, 'alasan' => 'HTTP_503', 'pesan_terakhir' => 'FMS tidak tersedia', 'next_attempt_at' => now()->addMinutes(5),
    ]);
    $sebelum = FmsOutbox::query()->findOrFail($baris->id)->getAttributes();
    tmtPalsukan(new RuntimeException('timeout'));
    $admin = F::superAdmin();
    $aktivitasSebelum = Activity::query()->count();
    $this->travelTo(now()->addMinutes(3));

    expect(fn () => app(FmsPenanganan::class)->bangunUlangDanKirim(FmsOutbox::query()->findOrFail($baris->id), $admin))
        ->toThrow(FmsPenangananDitolak::class, 'Midtrans tidak menjawab');

    expect(FmsOutbox::query()->findOrFail($baris->id)->getAttributes())->toBe($sebelum)
        ->and(Activity::query()->count())->toBe($aktivitasSebelum);
});

it('HTTP: admin menekan Bangun ulang saat Midtrans tidak menjawab: kembali dengan pesan di kolom fms, tanpa pesan sukses, baris tidak berubah', function () {
    [, , $baris] = tmtKartu();
    DB::table('fms_outbox')->where('id', $baris->id)->update([
        'status_sinkron' => FmsOutbox::FAILED_RETRYABLE, 'percobaan' => 1, 'alasan' => 'HTTP_503', 'pesan_terakhir' => 'FMS tidak tersedia', 'next_attempt_at' => now()->addMinutes(5),
    ]);
    $sebelum = FmsOutbox::query()->findOrFail($baris->id)->getAttributes();
    tmtPalsukan(new RuntimeException('timeout'));
    $admin = F::superAdmin();
    $this->travelTo(now()->addMinutes(3));

    $this->actingAs($admin)->post(route('admin.fms.bangun-ulang', $baris), ['kembali' => 'daftar'])
        ->assertRedirect(route('admin.fms.index'))
        ->assertSessionHasErrors(['fms'])
        ->assertSessionMissing('success');

    expect(session('errors')->first('fms'))->toBe('Midtrans tidak menjawab saat mengambil status transaksi, jadi pembayaran ini belum dapat dibangun ulang. Baris tidak diubah; coba lagi beberapa saat lagi.')
        ->and(FmsOutbox::query()->findOrFail($baris->id)->getAttributes())->toBe($sebelum);
});
