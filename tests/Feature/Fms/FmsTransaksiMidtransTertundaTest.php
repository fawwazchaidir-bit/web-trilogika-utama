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

it('Midtrans tidak menjawab: bangunHasil melempar FmsTransaksiMidtransTertunda, bukan hasil "tidak diketahui"', function (Throwable $galat) {
    [$pesanan, $buku] = tmtKartu();
    tmtPalsukan($galat);

    expect(fn () => app(FmsOutboxService::class)->bangunHasil($pesanan, $buku, null, true))
        ->toThrow(FmsTransaksiMidtransTertunda::class, 'Midtrans tidak menjawab saat mengambil status transaksi');
})->with([
    'jaringan putus' => [new RuntimeException('CURL Error: Could not resolve host', 6)],
    'batas waktu curl' => [new RuntimeException('CURL Error: Operation timed out', 28)],
    'HTTP 500 dari Midtrans' => [new RuntimeException('Midtrans API is returning API error. HTTP status code: 500', 500)],
    'kunci server ditolak' => [new RuntimeException('Midtrans API is returning API error. HTTP status code: 401', 401)],
    'respons 200 bukan objek JSON' => [new UnexpectedValueException('Respons Midtrans bukan JSON objek (tipe: null)')],
]);

it('pesan pengecualian dan log hanya memuat nama kelas galat: tanpa pesan sumber, order id, nama, atau email peserta', function () {
    Log::spy();
    [$pesanan, $buku] = tmtKartu();
    $rahasia = 'RAHASIA-dari-respons-Midtrans budi@example.com '.$buku->midtrans_order_id;
    tmtPalsukan(new RuntimeException($rahasia));

    try {
        app(FmsOutboxService::class)->bangunHasil($pesanan, $buku, null, true);
        $this->fail('Seharusnya melempar FmsTransaksiMidtransTertunda.');
    } catch (FmsTransaksiMidtransTertunda $e) {
        expect($e->getMessage())->toBe('Midtrans tidak menjawab saat mengambil status transaksi (RuntimeException).')
            ->and($e->getPrevious())->toBeNull();
    }

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $pesan, array $konteks = []) => str_contains($pesan, 'ditunda, bukan disimpulkan')
            && $konteks == ['pembayaran_id' => $buku->id, 'exception' => RuntimeException::class])
        ->once();
});

it('Midtrans menjawab 404 asli (null): TIDAK dilempar, pembangun menahan baris dengan alasan data (bukan tertunda)', function () {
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

it('jalur hook dan pembangunan tanpa izin ambil dari Midtrans tidak pernah memanggil API, jadi tidak pernah tertunda', function () {
    [$pesanan, $buku] = tmtKartu();
    tmtPalsukan(new RuntimeException('tidak boleh dipanggil'), kali: null);

    // Tanpa izin ambil: pembangun memakai buku (capture tanpa objek transaksi = fraud status tidak diketahui), tanpa jaringan.
    $hasil = app(FmsOutboxService::class)->bangunHasil($pesanan, $buku, null, false);

    expect($hasil->siapKirim())->toBeFalse()->and($hasil->alasan)->toBe(FmsPayloadHasil::FRAUD_STATUS_TIDAK_DIKETAHUI);
});

it('admin menekan "Bangun ulang & kirim" saat Midtrans tidak menjawab: ditolak dengan pesan jelas, baris dan jejak audit tidak berubah', function () {
    [, , $baris] = tmtKartu();
    DB::table('fms_outbox')->where('id', $baris->id)->update([
        'status_sinkron' => FmsOutbox::FAILED_RETRYABLE, 'percobaan' => 1, 'alasan' => 'HTTP_503', 'pesan_terakhir' => 'FMS tidak tersedia', 'next_attempt_at' => now()->addMinutes(5),
    ]);
    $sebelum = FmsOutbox::query()->findOrFail($baris->id)->getAttributes();
    tmtPalsukan(new RuntimeException('timeout'));
    $aktivitasSebelum = Activity::query()->count();

    expect(fn () => app(FmsPenanganan::class)->bangunUlangDanKirim(FmsOutbox::query()->findOrFail($baris->id), F::superAdmin()))
        ->toThrow(FmsPenangananDitolak::class, 'Midtrans tidak menjawab');

    expect(FmsOutbox::query()->findOrFail($baris->id)->getAttributes())->toBe($sebelum)
        ->and(Activity::query()->count())->toBe($aktivitasSebelum);
});
