<?php

use App\Models\FmsOutbox;
use App\Models\PembayaranPesanan;
use App\Models\PesanProgram;
use App\Services\Fms\FmsAlasan;
use App\Services\Fms\FmsBackoff;
use App\Services\Fms\FmsKirimUlang;
use App\Services\Fms\FmsKirimUlangDitolak;
use App\Services\Fms\FmsPayloadBuilder;
use App\Services\Fms\FmsPayloadHasil;
use App\Services\Fms\FmsPenanganan;
use App\Services\Fms\FmsPenangananDitolak;
use App\Services\Payment\MidtransPaymentService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Mockery\MockInterface;
use Tests\Support\FmsFixtures as FX;
use Tests\Support\PembayaranFixtures as F;

/**
 * Kontrak FMS v1.2 (keputusan CEO #113): payment.midtrans.fraudStatus. FMS hanya menerima transactionStatus "capture" bila
 * fraudStatus = "accept" dan tidak menganggap "tanpa kabar" sebagai accept, jadi web meneruskan fraud_status Midtrans apa
 * adanya dan TIDAK PERNAH menebak "accept": capture yang fraud status-nya tidak diketahui menjadi NEEDS_ADMIN lokal
 * (FRAUD_STATUS_TIDAK_DIKETAHUI) dan dipulihkan "Bangun ulang & kirim" lewat fetchStatus Midtrans. Perilaku pembayaran web
 * (MidtransPaymentService::apply) tidak diubah. API Midtrans dan FMS selalu dipalsukan; tanpa jaringan nyata.
 */
beforeEach(function () {
    F::siapkanPeran();
    Cache::flush();
    config(['midtrans.server_key' => 'SB-Mid-server-TEST']);
    app()->instance(FmsBackoff::class, new FmsBackoff(fn () => 0.5));
    $this->travelTo(Carbon::parse('2026-12-08 10:00:00', 'Asia/Jakarta'));
});

/** Objek transaksi Midtrans: $ubah menimpa, $hapus membuang field (meniru Midtrans yang tidak mengirim fraud_status). */
function fraudObjek(PesanProgram $pesanan, array $ubah = [], array $hapus = []): object
{
    $objek = (array) FX::transaksi($pesanan, $ubah);

    foreach ($hapus as $kunci) {
        unset($objek[$kunci]);
    }

    return (object) $objek;
}

/**
 * Pesanan berbayar lewat jalur nyata (PembayaranService::catatDariMidtrans) dengan FMS menyala; objek transaksi yang dipakai
 * hook dapat diubah. Mengembalikan [pesanan, buku, baris outbox].
 *
 * @param  array<string, mixed>  $ubah
 * @param  list<string>  $hapus
 * @param  array<string, mixed>  $atribut
 * @return array{0: PesanProgram, 1: PembayaranPesanan, 2: FmsOutbox}
 */
function fraudCatat(array $ubah = [], array $hapus = [], string $jenis = 'FULL', array $atribut = []): array
{
    FX::aktifkan();
    $pesanan = F::pesanan($jenis, $atribut + ['admin_fee' => 4440, 'nama' => 'Budi Santoso', 'email' => 'budi@example.com', 'no_hp' => '081234567890', 'instansi' => 'PT Maju Jaya']);
    $buku = F::layanan()->catatDariMidtrans($pesanan, fraudObjek($pesanan, $ubah, $hapus))->fresh();

    return [$pesanan, $buku, FmsOutbox::query()->where('pembayaran_pesanan_id', $buku->id)->sole()];
}

/** Pesanan + buku dimuat ulang TANPA relasi (pembangun wajib memuatnya sendiri), lalu dibangun dengan objek transaksi pilihan. */
function fraudBangun(PesanProgram $pesanan, PembayaranPesanan $buku, ?object $transaksi = null): FmsPayloadHasil
{
    return app(FmsPayloadBuilder::class)->bangun(PesanProgram::query()->findOrFail($pesanan->id), $buku->fresh(), $transaksi);
}

/** Palsukan API Midtrans untuk fetchStatus: $balasan objek/array, null (404), atau Throwable (jaringan putus). */
function fraudPalsukanMidtrans(object|array|null $balasan, int $kali = 1): void
{
    test()->partialMock(MidtransPaymentService::class, function (MockInterface $mock) use ($balasan, $kali) {
        $ekspektasi = $mock->shouldReceive('fetchStatus')->times($kali);

        if ($balasan instanceof Throwable) {
            $ekspektasi->andThrow($balasan);
        } else {
            $ekspektasi->andReturn($balasan === null ? null : (object) $balasan);
        }
    });
}

function fraudTidakAdaPanggilanMidtrans(): void
{
    test()->partialMock(MidtransPaymentService::class, fn (MockInterface $mock) => $mock->shouldNotReceive('fetchStatus'));
}

function fraudKirim(): void
{
    Artisan::call('fms:kirim-outbox');
}

function fraudSegar(FmsOutbox $baris): FmsOutbox
{
    return FmsOutbox::query()->findOrFail($baris->id);
}

/** Kunci midtrans pada payload beku sebuah baris outbox. */
function fraudMidtransPayload(FmsOutbox $baris): array
{
    return json_decode((string) $baris->payload, true)['payment']['midtrans'];
}

// ----------------------------------------------------------------------------------------------------------------------
// Pembangun payload: fraudStatus dari objek transaksi
// ----------------------------------------------------------------------------------------------------------------------

it('settlement + fraud_status accept: fraudStatus dikirim apa adanya, tepat setelah transactionStatus (urutan kontrak v1.2)', function () {
    [$pesanan, $buku, $outbox] = fraudCatat();

    $midtrans = fraudMidtransPayload($outbox);

    expect($outbox->status_sinkron)->toBe(FmsOutbox::PENDING)
        ->and($midtrans)->toBe([
            'orderId' => (string) $pesanan->uuid,
            'transactionId' => $buku->midtrans_transaction_id,
            'transactionStatus' => 'settlement',
            'fraudStatus' => 'accept',
        ])
        ->and(array_keys($midtrans))->toBe(['orderId', 'transactionId', 'transactionStatus', 'fraudStatus']);
});

it('capture + accept: dikirim sebagai capture dengan fraudStatus accept', function () {
    [, , $outbox] = fraudCatat(['transaction_status' => 'capture', 'payment_type' => 'credit_card', 'fraud_status' => 'accept']);

    expect($outbox->status_sinkron)->toBe(FmsOutbox::PENDING)
        ->and($outbox->alasan)->toBeNull()
        ->and(fraudMidtransPayload($outbox)['transactionStatus'])->toBe('capture')
        ->and(fraudMidtransPayload($outbox)['fraudStatus'])->toBe('accept');
});

it('capture + challenge atau deny yang (di luar dugaan) sudah tercatat: dikirim apa adanya agar FMS menolak (FRAUD_NOT_ACCEPTED), tidak ditebak', function (string $fraud) {
    [$pesanan, $buku] = fraudCatat(['transaction_status' => 'capture', 'payment_type' => 'credit_card', 'fraud_status' => 'accept']);
    $hasil = fraudBangun($pesanan, $buku, fraudObjek($pesanan, ['transaction_status' => 'capture', 'payment_type' => 'credit_card', 'fraud_status' => $fraud]));

    expect($hasil->siapKirim())->toBeTrue()
        ->and($hasil->data()['payment']['midtrans']['transactionStatus'])->toBe('capture')
        ->and($hasil->data()['payment']['midtrans']['fraudStatus'])->toBe($fraud);
})->with(['challenge', 'deny']);

it('capture TANPA fraud_status (tidak dikirim Midtrans, kosong, null, bukan teks, atau nilai asing): NEEDS_ADMIN lokal, tidak menebak accept, tanpa data pribadi', function (array $ubah, array $hapus) {
    [, $buku, $outbox] = fraudCatat(['transaction_status' => 'capture', 'payment_type' => 'credit_card'] + $ubah, $hapus);

    expect($outbox->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN)
        ->and($outbox->alasan)->toBe(FmsPayloadHasil::FRAUD_STATUS_TIDAK_DIKETAHUI)
        ->and($outbox->payload)->toBeNull()
        ->and($outbox->payload_sha256)->toBeNull()
        ->and($outbox->next_attempt_at)->toBeNull()
        ->and($outbox->pesan_terakhir)->toContain('fraud_status')->toContain('capture')
        // Pesan disimpan di outbox dan tampil di halaman admin: tidak boleh memuat nama, email, atau id transaksi.
        ->and($outbox->pesan_terakhir)->not->toContain('Budi')->not->toContain('budi@example.com')->not->toContain((string) $buku->midtrans_transaction_id)
        // Pembayaran di buku tetap tercatat (perilaku uang tidak berubah).
        ->and($buku->midtrans_transaction_status)->toBe('capture')
        ->and($buku->nominal)->toBe(1500000);
})->with([
    'field tidak ada' => [[], ['fraud_status']],
    'null' => [['fraud_status' => null], []],
    'string kosong' => [['fraud_status' => ''], []],
    'spasi saja' => [['fraud_status' => '   '], []],
    'array' => [['fraud_status' => ['accept']], []],
    'angka' => [['fraud_status' => 1], []],
    'nilai asing' => [['fraud_status' => 'review'], []],
]);

it('fraud_status dinormalkan (huruf kecil, spasi dibuang) sebelum dikirim', function () {
    [, , $outbox] = fraudCatat(['transaction_status' => 'capture', 'payment_type' => 'credit_card', 'fraud_status' => ' ACCEPT ']);

    expect($outbox->status_sinkron)->toBe(FmsOutbox::PENDING)
        ->and(fraudMidtransPayload($outbox)['fraudStatus'])->toBe('accept');
});

it('settlement tanpa informasi fraud (atau nilai asing): kunci fraudStatus dihilangkan dan tetap PENDING, seperti v1.1', function (array $ubah, array $hapus) {
    [$pesanan, , $outbox] = fraudCatat($ubah, $hapus);

    expect($outbox->status_sinkron)->toBe(FmsOutbox::PENDING)
        ->and(fraudMidtransPayload($outbox))->toHaveKeys(['orderId', 'transactionId', 'transactionStatus'])
        ->and(fraudMidtransPayload($outbox))->not->toHaveKey('fraudStatus')
        ->and($outbox->payload)->not->toContain('fraudStatus')
        ->and(fraudMidtransPayload($outbox)['orderId'])->toBe((string) $pesanan->uuid);
})->with([
    'field tidak ada' => [[], ['fraud_status']],
    'null' => [['fraud_status' => null], []],
    'nilai asing' => [['fraud_status' => 'review'], []],
    'array' => [['fraud_status' => ['x']], []],
]);

it('settlement dengan fraud_status challenge atau deny dikirim apa adanya (hanya informasi di FMS; hasil settlement tidak berubah)', function (string $fraud) {
    [, , $outbox] = fraudCatat(['fraud_status' => $fraud]);

    expect($outbox->status_sinkron)->toBe(FmsOutbox::PENDING)
        ->and(fraudMidtransPayload($outbox)['transactionStatus'])->toBe('settlement')
        ->and(fraudMidtransPayload($outbox)['fraudStatus'])->toBe($fraud);
})->with(['challenge', 'deny']);

it('baris buku tanpa objek transaksi: settlement dibangun tanpa fraudStatus; capture dan tebakan kartu kredit TIDAK menebak accept', function () {
    // settlement: bentuk v1.1 persis (tanpa kunci baru).
    [$pesanan, $buku] = fraudCatat();
    $tanpaObjek = fraudBangun($pesanan, $buku);

    expect($tanpaObjek->siapKirim())->toBeTrue()
        ->and($tanpaObjek->data()['payment']['midtrans'])->not->toHaveKey('fraudStatus');

    // capture di buku, tanpa objek: tidak diketahui.
    [$pesananKartu, $bukuKartu] = fraudCatat(['transaction_status' => 'capture', 'payment_type' => 'credit_card', 'fraud_status' => 'accept'], [], 'FULL', ['nama' => 'Siti Aminah', 'email' => 'siti@example.com']);
    $kartu = fraudBangun($pesananKartu, $bukuKartu);

    expect($kartu->siapKirim())->toBeFalse()
        ->and($kartu->alasan)->toBe(FmsPayloadHasil::FRAUD_STATUS_TIDAK_DIKETAHUI)
        ->and($kartu->json)->toBeNull()
        ->and($kartu->statusAwal())->toBe(FmsOutbox::NEEDS_ADMIN);

    // baris lama kartu kredit tanpa status tersimpan (tebakan = capture) dan tanpa objek: tidak diketahui juga.
    DB::table('pembayaran_pesanan')->where('id', $bukuKartu->id)->update(['midtrans_transaction_status' => null]);

    expect(fraudBangun($pesananKartu, $bukuKartu)->alasan)->toBe(FmsPayloadHasil::FRAUD_STATUS_TIDAK_DIKETAHUI);
});

it('statusDariBuku: status tersimpan, selain itu tebakan menurut metode (kartu kredit = capture)', function () {
    [, $buku] = fraudCatat(['transaction_status' => 'capture', 'payment_type' => 'credit_card']);

    expect(FmsPayloadBuilder::statusDariBuku($buku))->toBe('capture');

    foreach ([[null, 'credit_card', 'capture'], [null, 'qris', 'settlement'], ['pending', 'qris', 'settlement'], ['settlement', 'credit_card', 'settlement'], [' CAPTURE ', 'qris', 'capture']] as [$status, $metode, $diharapkan]) {
        $buku->forceFill(['midtrans_transaction_status' => $status, 'metode' => $metode]);

        expect(FmsPayloadBuilder::statusDariBuku($buku))->toBe($diharapkan);
    }
});

it('id transaksi yang tidak diketahui didahulukan atas fraud status (satu alasan lokal pada satu waktu, keduanya pulih oleh bangun ulang)', function () {
    [$pesanan, $buku] = fraudCatat(['transaction_status' => 'capture', 'payment_type' => 'credit_card']);
    DB::table('pembayaran_pesanan')->where('id', $buku->id)->update(['midtrans_transaction_id' => null]);

    $hasil = fraudBangun($pesanan, $buku);

    expect($hasil->alasan)->toBe(FmsPayloadHasil::DATA_TIDAK_LENGKAP);
});

// ----------------------------------------------------------------------------------------------------------------------
// Jalur uang tidak berubah (jangan mengubah perilaku pembayaran)
// ----------------------------------------------------------------------------------------------------------------------

it('lewat MidtransPaymentService: capture + challenge tidak tercatat lunas (tidak ada baris buku, tidak ada outbox, tanpa HTTP)', function () {
    FX::aktifkan();
    Http::fake();
    $pesanan = F::pesanan('FULL', ['admin_fee' => 4440, 'nama' => 'Budi Santoso', 'email' => 'budi@example.com']);
    fraudPalsukanMidtrans(fraudObjek($pesanan, ['transaction_status' => 'capture', 'payment_type' => 'credit_card', 'fraud_status' => 'challenge']));

    $hasil = app(MidtransPaymentService::class)->sync($pesanan);

    expect($hasil)->toBe(MidtransPaymentService::RESULT_PENDING)
        ->and(PembayaranPesanan::query()->count())->toBe(0)
        ->and(FmsOutbox::query()->count())->toBe(0)
        ->and($pesanan->fresh()->status)->toBe('process_full');
    Http::assertNothingSent();
});

it('lewat MidtransPaymentService: capture + accept tercatat lunas dan outbox PENDING berisi capture + accept', function () {
    FX::aktifkan();
    Http::fake();
    $pesanan = F::pesanan('FULL', ['admin_fee' => 4440, 'nama' => 'Budi Santoso', 'email' => 'budi@example.com']);
    fraudPalsukanMidtrans(fraudObjek($pesanan, ['transaction_status' => 'capture', 'payment_type' => 'credit_card', 'fraud_status' => 'accept']));

    $hasil = app(MidtransPaymentService::class)->sync($pesanan);
    $outbox = FmsOutbox::query()->sole();

    expect($hasil)->toBe(MidtransPaymentService::RESULT_PAID)
        ->and($outbox->status_sinkron)->toBe(FmsOutbox::PENDING)
        ->and(fraudMidtransPayload($outbox))->toMatchArray(['transactionStatus' => 'capture', 'fraudStatus' => 'accept']);
    Http::assertNothingSent();
});

it('lewat MidtransPaymentService: capture tanpa fraud_status TETAP tercatat lunas seperti sebelumnya (perilaku uang tidak berubah), tetapi tidak dilaporkan ke FMS', function () {
    FX::aktifkan();
    Http::fake();
    $pesanan = F::pesanan('FULL', ['admin_fee' => 4440, 'nama' => 'Budi Santoso', 'email' => 'budi@example.com']);
    fraudPalsukanMidtrans(fraudObjek($pesanan, ['transaction_status' => 'capture', 'payment_type' => 'credit_card'], ['fraud_status']));

    $hasil = app(MidtransPaymentService::class)->sync($pesanan);
    $outbox = FmsOutbox::query()->sole();

    expect($hasil)->toBe(MidtransPaymentService::RESULT_PAID)
        ->and($pesanan->fresh()->status)->toBe('paid_full')
        ->and(PembayaranPesanan::query()->sole()->nominal)->toBe(1500000)
        ->and($outbox->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN)
        ->and($outbox->alasan)->toBe(FmsPayloadHasil::FRAUD_STATUS_TIDAK_DIKETAHUI)
        ->and($outbox->payload)->toBeNull();

    // Tidak ada yang dikirim, baik oleh webhook maupun oleh command pengirim (baris tanpa payload tidak diambil).
    fraudKirim();
    Http::assertNothingSent();
    expect(fraudSegar($outbox)->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN);
});

it('FMS mati (bawaan): capture tanpa fraud_status tercatat seperti biasa dan tidak menulis outbox sama sekali', function () {
    Http::fake();
    $pesanan = F::pesanan('FULL', ['admin_fee' => 4440]);
    fraudPalsukanMidtrans(fraudObjek($pesanan, ['transaction_status' => 'capture', 'payment_type' => 'credit_card'], ['fraud_status']));

    expect(config('fms.enabled'))->toBeFalse()
        ->and(app(MidtransPaymentService::class)->sync($pesanan))->toBe(MidtransPaymentService::RESULT_PAID)
        ->and(PembayaranPesanan::query()->count())->toBe(1)
        ->and(FmsOutbox::query()->count())->toBe(0);
    Http::assertNothingSent();
});

// ----------------------------------------------------------------------------------------------------------------------
// Pemulihan: "Bangun ulang & kirim" dan pencocokan celah mengambil status dari Midtrans (fetchStatus)
// ----------------------------------------------------------------------------------------------------------------------

it('bangun ulang memulihkan capture yang fraud status-nya tidak diketahui lewat fetchStatus: kunci :r2, payload capture + accept, lalu terkirim', function () {
    [$pesanan, $buku, $baris] = fraudCatat(['transaction_status' => 'capture', 'payment_type' => 'credit_card'], ['fraud_status']);
    expect($baris->alasan)->toBe(FmsPayloadHasil::FRAUD_STATUS_TIDAK_DIKETAHUI);

    fraudPalsukanMidtrans(fraudObjek($pesanan, ['transaction_status' => 'capture', 'payment_type' => 'credit_card', 'fraud_status' => 'accept']));
    $hasil = app(FmsPenanganan::class)->bangunUlangDanKirim($baris, F::superAdmin());

    expect($hasil->status_sinkron)->toBe(FmsOutbox::PENDING)
        ->and($hasil->alasan)->toBeNull()
        ->and($hasil->pesan_terakhir)->toBeNull()
        ->and($hasil->resend_seq)->toBe(2)
        ->and($hasil->idempotency_key)->toBe('wp:midtrans:'.$pesanan->uuid.':r2')
        ->and(fraudMidtransPayload($hasil))->toBe([
            'orderId' => (string) $pesanan->uuid,
            'transactionId' => $buku->midtrans_transaction_id,
            'transactionStatus' => 'capture',
            'fraudStatus' => 'accept',
        ]);

    $rekam = FX::palsukan([FX::sukses(201)]);
    fraudKirim();

    expect($rekam)->toHaveCount(1)
        ->and($rekam[0]->header('Idempotency-Key'))->toBe(['wp:midtrans:'.$pesanan->uuid.':r2'])
        ->and($rekam[0]->body())->toContain('"transactionStatus":"capture","fraudStatus":"accept"')
        ->and(fraudSegar($baris)->status_sinkron)->toBe(FmsOutbox::SENT);
});

it('bangun ulang yang masih tidak mendapat fraud status (Midtrans tidak mengirim, 404, atau jaringan putus): tetap NEEDS_ADMIN, kunci tidak terbuang', function (object|array|null $balasan) {
    [, , $baris] = fraudCatat(['transaction_status' => 'capture', 'payment_type' => 'credit_card'], ['fraud_status']);
    fraudPalsukanMidtrans($balasan);

    expect(fn () => app(FmsKirimUlang::class)->kirimUlang($baris, F::superAdmin(), bangunUlang: true))
        ->toThrow(FmsKirimUlangDitolak::class, 'fraud_status');

    $segar = fraudSegar($baris);
    expect($segar->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN)
        ->and($segar->alasan)->toBe(FmsPayloadHasil::FRAUD_STATUS_TIDAK_DIKETAHUI)
        ->and($segar->resend_seq)->toBe(1)
        ->and($segar->payload)->toBeNull();
})->with([
    'Midtrans tidak mengirim fraud_status' => [['transaction_status' => 'capture', 'payment_type' => 'credit_card']],
    'transaksi tidak ada di Midtrans (404)' => [null],
    'jaringan putus' => [new RuntimeException('jaringan putus')],
]);

it('bangun ulang atas capture yang kini challenge di Midtrans: dikirim apa adanya, FMS menolak FRAUD_NOT_ACCEPTED, tetap NEEDS_ADMIN dengan alasan FMS', function () {
    [$pesanan, , $baris] = fraudCatat(['transaction_status' => 'capture', 'payment_type' => 'credit_card'], ['fraud_status']);
    fraudPalsukanMidtrans(fraudObjek($pesanan, ['transaction_status' => 'capture', 'payment_type' => 'credit_card', 'fraud_status' => 'challenge']));

    $hasil = app(FmsKirimUlang::class)->kirimUlang($baris, F::superAdmin(), bangunUlang: true);
    $rekam = FX::palsukan([FX::galat(422, 'VALIDATION', 'FRAUD_NOT_ACCEPTED', ['fieldErrors' => ['payment.midtrans.fraudStatus' => 'Harus accept untuk status capture']])]);
    fraudKirim();

    $segar = fraudSegar($baris);
    expect(fraudMidtransPayload($hasil)['fraudStatus'])->toBe('challenge')
        ->and($rekam)->toHaveCount(1)
        ->and($rekam[0]->body())->toContain('"fraudStatus":"challenge"')
        ->and($segar->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN)
        ->and($segar->alasan)->toBe('FRAUD_NOT_ACCEPTED');
});

it('bangun ulang atas baris settlement TIDAK memanggil Midtrans (fraudStatus opsional untuk settlement) dan membuang kunci fraudStatus yang tidak diketahui', function () {
    [, , $baris] = fraudCatat();
    DB::table('fms_outbox')->where('id', $baris->id)->update(['status_sinkron' => FmsOutbox::NEEDS_ADMIN, 'alasan' => 'PRICE_MISMATCH', 'next_attempt_at' => null]);
    fraudTidakAdaPanggilanMidtrans();

    $hasil = app(FmsKirimUlang::class)->kirimUlang(fraudSegar($baris), F::superAdmin(), bangunUlang: true);

    expect($hasil->status_sinkron)->toBe(FmsOutbox::PENDING)
        ->and(fraudMidtransPayload($hasil))->not->toHaveKey('fraudStatus');
});

it('bangun ulang atas baris capture yang SUDAH berstatus capture di buku memanggil Midtrans satu kali walau id transaksi tersimpan', function () {
    [$pesanan, , $baris] = fraudCatat(['transaction_status' => 'capture', 'payment_type' => 'credit_card', 'fraud_status' => 'accept']);
    DB::table('fms_outbox')->where('id', $baris->id)->update(['status_sinkron' => FmsOutbox::NEEDS_ADMIN, 'alasan' => 'PRICE_MISMATCH', 'next_attempt_at' => null]);
    fraudPalsukanMidtrans(fraudObjek($pesanan, ['transaction_status' => 'settlement', 'payment_type' => 'credit_card', 'fraud_status' => 'accept']), 1);

    $hasil = app(FmsKirimUlang::class)->kirimUlang(fraudSegar($baris), F::superAdmin(), bangunUlang: true);

    // Status di buku (capture) menang atas status Midtrans saat ini (settlement); fraud status diambil dari Midtrans.
    expect(fraudMidtransPayload($hasil)['transactionStatus'])->toBe('capture')
        ->and(fraudMidtransPayload($hasil)['fraudStatus'])->toBe('accept');
});

it('baris tanpa payload (FRAUD_STATUS_TIDAK_DIKETAHUI): "Kirim ulang" biasa ditolak dan menunjuk "Bangun ulang & kirim"; hanya super-admin yang dapat membangun ulang', function () {
    [$pesanan, , $baris] = fraudCatat(['transaction_status' => 'capture', 'payment_type' => 'credit_card'], ['fraud_status']);
    fraudTidakAdaPanggilanMidtrans();

    expect(fn () => app(FmsPenanganan::class)->kirimUlang($baris, F::admin()))
        ->toThrow(FmsPenangananDitolak::class, 'Bangun ulang & kirim')
        ->and(fn () => app(FmsPenanganan::class)->bangunUlangDanKirim($baris, F::admin()))
        ->toThrow(FmsPenangananDitolak::class)
        ->and(fraudSegar($baris)->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN)
        ->and(fraudSegar($baris)->resend_seq)->toBe(1);

    // Sesudah Midtrans menjawab accept, super-admin berhasil.
    fraudPalsukanMidtrans(fraudObjek($pesanan, ['transaction_status' => 'capture', 'payment_type' => 'credit_card', 'fraud_status' => 'accept']));

    expect(app(FmsPenanganan::class)->bangunUlangDanKirim($baris, F::superAdmin())->status_sinkron)->toBe(FmsOutbox::PENDING);
});

it('pencocokan celah: capture yang terlewat hook mengambil fraud_status dari Midtrans; accept = PENDING (tanpa email), tidak diketahui = NEEDS_ADMIN', function (?string $fraud, string $status) {
    config(['fms.enabled' => false]);
    $pesanan = F::pesanan('FULL', ['admin_fee' => 4440, 'nama' => 'Budi Santoso', 'email' => 'budi@example.com', 'no_hp' => '081234567890']);
    $buku = F::layanan()->catatDariMidtrans($pesanan, fraudObjek($pesanan, ['transaction_status' => 'capture', 'payment_type' => 'credit_card', 'fraud_status' => 'accept']))->fresh();
    FX::aktifkan();
    $this->travelTo(now()->addMinutes(10));
    $balasan = fraudObjek($pesanan, ['transaction_status' => 'capture', 'payment_type' => 'credit_card', 'fraud_status' => $fraud], $fraud === null ? ['fraud_status'] : []);
    fraudPalsukanMidtrans($balasan);

    Artisan::call('fms:cocokkan-outbox');

    $baris = FmsOutbox::query()->where('pembayaran_pesanan_id', $buku->id)->sole();
    expect($baris->status_sinkron)->toBe($status)
        ->and($baris->status_email)->toBe(FmsOutbox::EMAIL_DILEWATI)
        ->and($baris->alasan)->toBe($status === FmsOutbox::NEEDS_ADMIN ? FmsPayloadHasil::FRAUD_STATUS_TIDAK_DIKETAHUI : null);

    if ($status === FmsOutbox::PENDING) {
        expect(fraudMidtransPayload($baris))->toMatchArray(['transactionStatus' => 'capture', 'fraudStatus' => 'accept']);
    }
})->with([
    'accept' => ['accept', FmsOutbox::PENDING],
    'Midtrans tidak mengirim fraud_status' => [null, FmsOutbox::NEEDS_ADMIN],
]);

it('pencocokan celah: baris settlement tidak memanggil Midtrans (id transaksi tersimpan di buku)', function () {
    config(['fms.enabled' => false]);
    $pesanan = F::pesanan('FULL', ['admin_fee' => 4440, 'nama' => 'Budi Santoso', 'email' => 'budi@example.com', 'no_hp' => '081234567890']);
    F::layanan()->catatDariMidtrans($pesanan, fraudObjek($pesanan));
    FX::aktifkan();
    $this->travelTo(now()->addMinutes(10));
    fraudTidakAdaPanggilanMidtrans();

    Artisan::call('fms:cocokkan-outbox');

    $baris = FmsOutbox::query()->sole();
    expect($baris->status_sinkron)->toBe(FmsOutbox::PENDING)
        ->and(fraudMidtransPayload($baris))->not->toHaveKey('fraudStatus');
});

// ----------------------------------------------------------------------------------------------------------------------
// Penolakan baru dari FMS v1.2: FRAUD_NOT_ACCEPTED dan TAX_PROFILE_MISMATCH
// ----------------------------------------------------------------------------------------------------------------------

it('FMS menjawab 422 FRAUD_NOT_ACCEPTED: NEEDS_ADMIN permanen (satu permintaan, tanpa coba lagi otomatis), alasan dari katalog, bukan teks bebas FMS', function () {
    [$pesanan, , $baris] = fraudCatat(['transaction_status' => 'capture', 'payment_type' => 'credit_card', 'fraud_status' => 'accept']);
    $rekam = FX::palsukan([FX::galat(422, 'VALIDATION', 'FRAUD_NOT_ACCEPTED', ['fieldErrors' => ['payment.midtrans.fraudStatus' => 'Harus accept untuk status capture']])]);

    fraudKirim();
    $this->travelTo(now()->addDays(1));
    fraudKirim();

    $segar = fraudSegar($baris);
    expect($rekam)->toHaveCount(1)
        ->and($segar->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN)
        ->and($segar->alasan)->toBe('FRAUD_NOT_ACCEPTED')
        ->and($segar->last_http_status)->toBe(422)
        ->and($segar->next_attempt_at)->toBeNull()
        ->and($segar->pesan_terakhir)->toBe(FmsAlasan::pesan('FRAUD_NOT_ACCEPTED'))
        ->and($segar->pesan_terakhir)->not->toContain('budi@example.com')->not->toContain((string) $pesanan->uuid)
        ->and(FmsAlasan::dapatDiperbaikiDiWeb('FRAUD_NOT_ACCEPTED'))->toBeTrue()
        ->and(FmsAlasan::dapatDiperbaikiDiFms('FRAUD_NOT_ACCEPTED'))->toBeFalse();
});

it('FMS menjawab 422 TAX_PROFILE_MISMATCH: NEEDS_ADMIN permanen; setelah Administrator FMS mengoreksi profil pajak, Kirim ulang (kunci :r2, badan sama) mendapat 200 dan SENT', function () {
    [$pesanan, , $baris] = fraudCatat();
    $rekam = FX::palsukan([FX::galat(422, 'VALIDATION', 'TAX_PROFILE_MISMATCH')]);

    fraudKirim();
    $this->travelTo(now()->addDays(1));
    fraudKirim();

    $ditolak = fraudSegar($baris);
    expect($rekam)->toHaveCount(1)
        ->and($ditolak->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN)
        ->and($ditolak->alasan)->toBe('TAX_PROFILE_MISMATCH')
        ->and($ditolak->pesan_terakhir)->toBe(FmsAlasan::pesan('TAX_PROFILE_MISMATCH'))
        ->and(FmsAlasan::dapatDiperbaikiDiFms('TAX_PROFILE_MISMATCH'))->toBeTrue()
        ->and(FmsAlasan::dapatDiperbaikiDiWeb('TAX_PROFILE_MISMATCH'))->toBeFalse();

    // Administrator FMS menghapus centang PKP; admin web menekan "Kirim ulang" (badan beku yang sama, kunci baru).
    $dikirimUlang = app(FmsPenanganan::class)->kirimUlang($ditolak, F::admin());
    $rekam2 = FX::palsukan([FX::sukses(200)]);
    fraudKirim();

    expect($dikirimUlang->idempotency_key)->toBe('wp:midtrans:'.$pesanan->uuid.':r2')
        ->and($dikirimUlang->payload)->toBe($ditolak->payload)
        ->and($rekam2[0]->header('Idempotency-Key'))->toBe(['wp:midtrans:'.$pesanan->uuid.':r2'])
        ->and($rekam2[0]->body())->toBe($ditolak->payload)
        ->and(fraudSegar($baris)->status_sinkron)->toBe(FmsOutbox::SENT);
});

it('TAX_PROFILE_MISMATCH: bila Finance sudah menekan "Proses ulang" di FMS, pemeriksa status menutup baris menjadi SENT tanpa kirim ulang', function () {
    [, , $baris] = fraudCatat();
    FX::palsukan([FX::galat(422, 'VALIDATION', 'TAX_PROFILE_MISMATCH')]);
    fraudKirim();

    $ditolak = fraudSegar($baris);
    FX::palsukan([[200, ['data' => [
        'invoice' => FX::sukses()[1]['data']['invoice'],
        'payments' => [['id' => 'a1b2c3d4-0000-4000-8000-000000000009', 'externalId' => $ditolak->event_id, 'amount' => 1500000, 'paymentDate' => '2026-12-08', 'paidAt' => '2026-12-08T09:30:00+07:00', 'reversed' => false, 'refunded' => 0]],
        'lastChangedAt' => '2026-12-08T03:00:00.000Z',
    ]], ['X-Request-Id' => 'req-status-pkp']]]);

    Artisan::call('fms:periksa-status');

    expect(fraudSegar($baris)->status_sinkron)->toBe(FmsOutbox::SENT)
        ->and(fraudSegar($baris)->alasan)->toBeNull();
});

// ----------------------------------------------------------------------------------------------------------------------
// Tampilan admin: alasan v1.2 punya penjelasan Indonesia, siapa yang memperbaiki, dan tombol yang sesuai
// ----------------------------------------------------------------------------------------------------------------------

it('panel detail pesanan menjelaskan alasan v1.2 (apa artinya, siapa yang memperbaiki) dan menyediakan "Bangun ulang & kirim" untuk super-admin', function (string $alasan, array $ada, bool $dariFms) {
    if ($dariFms) {
        [, , $baris] = fraudCatat();
        FX::palsukan([FX::galat(422, 'VALIDATION', $alasan)]);
        fraudKirim();
    } else {
        [, , $baris] = fraudCatat(['transaction_status' => 'capture', 'payment_type' => 'credit_card'], ['fraud_status']);
    }

    expect(fraudSegar($baris)->alasan)->toBe($alasan);

    $html = test()->actingAs(F::superAdmin())->get(route('admin.pesan-program.show', $baris->pesan_program_id))->assertOk()->getContent();

    expect($html)->toContain('<code>'.$alasan.'</code>')->toContain('Perlu tindakan');

    foreach ($ada as $potongan) {
        expect($html)->toContain($potongan);
    }

    expect($html)->toContain('data-aksi-fms="bangun-ulang"');
})->with([
    'FRAUD_NOT_ACCEPTED: Midtrans memutuskan, admin web membangun ulang' => ['FRAUD_NOT_ACCEPTED', ['dasbor Midtrans', 'admin web (data pesanan atau buku pembayaran)'], true],
    'TAX_PROFILE_MISMATCH: profil pajak dikoreksi di FMS' => ['TAX_PROFILE_MISMATCH', ['Ubah profil pajak', 'Finance atau Administrator di FMS'], true],
    'FRAUD_STATUS_TIDAK_DIKETAHUI: lokal, tidak dikirim' => ['FRAUD_STATUS_TIDAK_DIKETAHUI', ['tidak mengirim pembayaran ini', 'admin web (data pesanan atau buku pembayaran)'], false],
]);

it('halaman "Sinkron FMS" mencantumkan baris FRAUD_STATUS_TIDAK_DIKETAHUI dan FRAUD_NOT_ACCEPTED sebagai perlu tindakan (badge dan daftar satu definisi)', function () {
    [, , $lokal] = fraudCatat(['transaction_status' => 'capture', 'payment_type' => 'credit_card'], ['fraud_status']);
    [, , $ditolak] = fraudCatat(['transaction_status' => 'capture', 'payment_type' => 'credit_card', 'fraud_status' => 'accept'], [], 'FULL', ['nama' => 'Siti Aminah', 'email' => 'siti@example.com']);
    FX::palsukan([FX::galat(422, 'VALIDATION', 'FRAUD_NOT_ACCEPTED')]);
    fraudKirim();

    expect(FmsOutbox::query()->perluTindakan()->pluck('alasan')->sort()->values()->all())->toBe(['FRAUD_NOT_ACCEPTED', 'FRAUD_STATUS_TIDAK_DIKETAHUI']);

    $html = test()->actingAs(F::admin())->get(route('admin.fms.index'))->assertOk()->getContent();

    expect($html)->toContain('FRAUD_NOT_ACCEPTED')->toContain('FRAUD_STATUS_TIDAK_DIKETAHUI')
        ->and(fraudSegar($ditolak)->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN)
        ->and(fraudSegar($lokal)->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN);
});
