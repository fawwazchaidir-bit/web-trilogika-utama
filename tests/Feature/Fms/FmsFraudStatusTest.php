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
use Illuminate\Support\Facades\Mail;
use Mockery\MockInterface;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\FmsFixtures as FX;
use Tests\Support\PembayaranFixtures as F;

/**
 * Kontrak FMS v1.2 (keputusan CEO #113): payment.midtrans.fraudStatus. FMS hanya menerima transactionStatus "capture" bila
 * fraudStatus = "accept" dan tidak menganggap "tanpa kabar" sebagai accept, jadi web meneruskan fraud_status Midtrans apa
 * adanya (settlement) dan TIDAK PERNAH menebak "accept": capture yang fraud status-nya tidak diketahui menjadi NEEDS_ADMIN
 * lokal (FRAUD_STATUS_TIDAK_DIKETAHUI) dan dipulihkan "Bangun ulang & kirim" lewat fetchStatus Midtrans.
 *
 * K6 Opsi 2 (keputusan CEO 24 Des 2026): capture dengan fraud_status challenge atau deny juga DITAHAN di web (NEEDS_ADMIN,
 * alasan lokal FRAUD_BELUM_ACCEPT, tanpa payload, nol permintaan HTTP ke FMS); capture + accept dan settlement (fraud status
 * apa pun) tidak berubah. Penolakan FMS 422 FRAUD_NOT_ACCEPTED tinggal jaring pengaman. Perilaku pembayaran web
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

/** Pesan penahanan yang dibangun FmsPayloadBuilder untuk capture berfraud_status $fraud: pembanding pesan yang tersimpan di baris. */
function fraudPesanTahan(PesanProgram $pesanan, PembayaranPesanan $buku, string $fraud): string
{
    return (string) fraudBangun($pesanan, $buku, fraudObjek($pesanan, ['transaction_status' => 'capture', 'payment_type' => 'credit_card', 'fraud_status' => $fraud]))->pesan;
}

/** Pesan penolakan aksi admin (FmsKirimUlangDitolak atau FmsPenangananDitolak); gagal bila aksinya justru berhasil. */
function fraudPesanTolak(Closure $aksi): string
{
    try {
        $aksi();
    } catch (FmsKirimUlangDitolak|FmsPenangananDitolak $e) {
        return $e->getMessage();
    }

    throw new RuntimeException('Aksi seharusnya ditolak, tetapi berhasil.');
}

/**
 * Kontrol positif untuk asersi "nol permintaan HTTP": dipanggil SESUDAH asersi itu. Membuat satu pesanan lunas yang sah
 * dikirim (capture + accept), menjalankan pengirim, lalu memastikan tepat satu permintaan keluar dan isinya pesanan kontrol
 * itu, bukan baris yang ditahan. Dengan begitu "tidak ada permintaan" sebelumnya terbukti bukan karena pengirim tidak berjalan.
 *
 * @param  list<FmsOutbox>  $ditahan
 */
function fraudKontrolPositif(array $ditahan): void
{
    [$pesananKontrol] = fraudCatat(['transaction_status' => 'capture', 'payment_type' => 'credit_card', 'fraud_status' => 'accept'], [], 'FULL', ['nama' => 'Kontrol Positif', 'email' => 'kontrol@example.com']);
    $rekam = FX::palsukan([FX::sukses(201)]);

    fraudKirim();

    expect($rekam)->toHaveCount(1)->and($rekam[0]->body())->toContain((string) $pesananKontrol->uuid);

    foreach ($ditahan as $baris) {
        expect($rekam[0]->body())->not->toContain((string) $baris->order_uuid);
    }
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

it('K6 Opsi 2: capture + challenge atau deny ditahan oleh pembangun (FRAUD_BELUM_ACCEPT): tanpa payload, NEEDS_ADMIN, pesan menyebut fraud_status tanpa data pribadi', function (string $fraud) {
    [$pesanan, $buku] = fraudCatat(['transaction_status' => 'capture', 'payment_type' => 'credit_card', 'fraud_status' => 'accept']);
    $hasil = fraudBangun($pesanan, $buku, fraudObjek($pesanan, ['transaction_status' => 'capture', 'payment_type' => 'credit_card', 'fraud_status' => $fraud]));

    expect($hasil->siapKirim())->toBeFalse()
        ->and($hasil->json)->toBeNull()
        ->and($hasil->data())->toBeNull()
        ->and($hasil->sha256())->toBeNull()
        ->and($hasil->statusAwal())->toBe(FmsOutbox::NEEDS_ADMIN)
        ->and($hasil->alasan)->toBe(FmsPayloadHasil::FRAUD_BELUM_ACCEPT)
        ->and(FmsPayloadHasil::FRAUD_BELUM_ACCEPT)->toBe('FRAUD_BELUM_ACCEPT')
        ->and($hasil->pesan)->toContain('capture')->toContain('fraud_status "'.$fraud.'"')->toContain('Midtrans')->toContain('"accept"')
        ->and($hasil->pesan)->toContain('Web menahannya dan tidak mengirim ke FMS')->toContain('dasbor Midtrans')->toContain('Bangun ulang & kirim')->toContain('tandai ditangani manual')
        // Pesan disimpan di outbox (varchar 500) dan tampil di halaman admin: tidak boleh memuat nama, email, telepon, instansi, atau id.
        ->and(mb_strlen($hasil->pesan))->toBeLessThanOrEqual(500)
        ->and($hasil->pesan)->not->toContain('Budi')->not->toContain('budi@example.com')->not->toContain('081234567890')->not->toContain('PT Maju Jaya')
        ->and($hasil->pesan)->not->toContain((string) $buku->midtrans_transaction_id)->not->toContain((string) $pesanan->uuid);
})->with(['challenge', 'deny']);

it('K6 Opsi 2: pesan untuk deny menyebut status lunas di web perlu dikoreksi admin (tidak otomatis); fraud_status dinormalkan sebelum dibaca', function () {
    [$pesanan, $buku] = fraudCatat(['transaction_status' => 'capture', 'payment_type' => 'credit_card', 'fraud_status' => 'accept']);
    $deny = fraudBangun($pesanan, $buku, fraudObjek($pesanan, ['transaction_status' => 'capture', 'payment_type' => 'credit_card', 'fraud_status' => 'deny']));
    $challenge = fraudBangun($pesanan, $buku, fraudObjek($pesanan, ['transaction_status' => 'capture', 'payment_type' => 'credit_card', 'fraud_status' => ' CHALLENGE ']));

    expect($deny->pesan)->toContain('Status lunas di web perlu dikoreksi admin')->toContain('tidak mengoreksinya otomatis')
        ->and($deny->pesan)->not->toContain('fraud_status "challenge"')
        // fraud_status dinormalkan (huruf kecil, spasi dibuang) sebelum dibaca, sama seperti untuk accept.
        ->and($challenge->alasan)->toBe(FmsPayloadHasil::FRAUD_BELUM_ACCEPT)
        ->and($challenge->pesan)->toContain('fraud_status "challenge"')->not->toContain('fraud_status "deny"');
});

it('K6 Opsi 2: capture + challenge atau deny yang (di luar dugaan) sudah tercatat lewat hook: baris NEEDS_ADMIN/FRAUD_BELUM_ACCEPT tanpa payload, nol permintaan HTTP ke FMS', function (string $fraud) {
    Http::fake();

    [$pesanan, $buku, $outbox] = fraudCatat(['transaction_status' => 'capture', 'payment_type' => 'credit_card', 'fraud_status' => $fraud]);

    expect($outbox->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN)
        ->and($outbox->alasan)->toBe(FmsPayloadHasil::FRAUD_BELUM_ACCEPT)
        ->and($outbox->payload)->toBeNull()
        ->and($outbox->payload_sha256)->toBeNull()
        ->and($outbox->next_attempt_at)->toBeNull()
        ->and($outbox->resend_seq)->toBe(1)
        ->and($outbox->pesan_terakhir)->toContain('fraud_status "'.$fraud.'"')
        // Yang tersimpan (dan dibaca admin) adalah pesan pembangun utuh, bukan potongan awalnya.
        ->and($outbox->pesan_terakhir)->toBe(fraudPesanTahan($pesanan, $buku, $fraud))
        ->and($outbox->pesan_terakhir)->not->toContain('Budi')->not->toContain('budi@example.com')->not->toContain((string) $buku->midtrans_transaction_id)
        // Pembayaran di buku tetap tercatat (perilaku uang tidak berubah).
        ->and($buku->midtrans_transaction_status)->toBe('capture')
        ->and($buku->nominal)->toBe(1500000);

    // Tidak ada yang dikirim: command pengirim tidak mengambil baris tanpa payload, kini maupun sehari kemudian.
    fraudKirim();
    $this->travelTo(now()->addDays(1));
    fraudKirim();

    Http::assertNothingSent();
    expect(fraudSegar($outbox)->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN)->and(fraudSegar($outbox)->alasan)->toBe(FmsPayloadHasil::FRAUD_BELUM_ACCEPT);

    if ($fraud === 'deny') {
        expect($outbox->pesan_terakhir)->toContain('Status lunas di web perlu dikoreksi admin');
    }

    // Kontrol positif: pengirim yang sama memang mengirim pesanan lunas (capture + accept), tetapi tidak baris yang ditahan.
    fraudKontrolPositif([$outbox]);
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

it('settlement dengan fraud_status challenge atau deny dikirim apa adanya (hanya informasi di FMS; hasil settlement tidak berubah), untuk QRIS maupun kartu kredit', function (string $fraud, string $metode) {
    [, , $outbox] = fraudCatat(['fraud_status' => $fraud, 'payment_type' => $metode]);

    expect($outbox->status_sinkron)->toBe(FmsOutbox::PENDING)
        ->and($outbox->alasan)->toBeNull()
        ->and(fraudMidtransPayload($outbox)['transactionStatus'])->toBe('settlement')
        ->and(fraudMidtransPayload($outbox)['fraudStatus'])->toBe($fraud);
})->with([
    'challenge, QRIS' => ['challenge', 'qris'],
    'deny, QRIS' => ['deny', 'qris'],
    'challenge, kartu kredit' => ['challenge', 'credit_card'],
    'deny, kartu kredit' => ['deny', 'credit_card'],
]);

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

it('bangun ulang yang masih tidak mendapat fraud status (Midtrans tidak mengirim atau 404 asli): tetap NEEDS_ADMIN, kunci tidak terbuang', function (object|array|null $balasan) {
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
]);

it('bangun ulang atas capture tanpa fraud status saat Midtrans tidak menjawab (jaringan putus): ditolak tanpa menyimpulkan apa pun, baris persis seperti semula', function () {
    // Dulu 'jaringan putus' ikut dataset di atas dan membuat alasan baris ditimpa menjadi "tidak diketahui" lagi. Kini gangguan sesaat
    // bukan jawaban: baris dibiarkan, dan pesannya menyuruh mencoba lagi (bukan memeriksa dasbor Midtrans).
    [, , $baris] = fraudCatat(['transaction_status' => 'capture', 'payment_type' => 'credit_card'], ['fraud_status']);
    $sebelum = fraudSegar($baris)->getAttributes();
    fraudPalsukanMidtrans(new RuntimeException('jaringan putus'));
    $this->travelTo(now()->addMinutes(3)); // sentuhan sekecil apa pun pada baris (updated_at) akan terlihat

    expect(fn () => app(FmsKirimUlang::class)->kirimUlang($baris, F::superAdmin(), bangunUlang: true))
        ->toThrow(FmsKirimUlangDitolak::class, 'Midtrans tidak menjawab');

    expect(fraudSegar($baris)->getAttributes())->toBe($sebelum);
});

it('K6 Opsi 2: bangun ulang atas capture yang kini challenge atau deny di Midtrans tetap ditahan (FRAUD_BELUM_ACCEPT): nol HTTP ke FMS, kunci idempotensi tidak terbuang', function (string $fraud) {
    Http::fake();
    [$pesanan, $buku, $baris] = fraudCatat(['transaction_status' => 'capture', 'payment_type' => 'credit_card'], ['fraud_status']);
    expect($baris->alasan)->toBe(FmsPayloadHasil::FRAUD_STATUS_TIDAK_DIKETAHUI);
    $kunciAwal = $baris->idempotency_key;
    $pesanDiharapkan = fraudPesanTahan($pesanan, $buku, $fraud);
    fraudPalsukanMidtrans(fraudObjek($pesanan, ['transaction_status' => 'capture', 'payment_type' => 'credit_card', 'fraud_status' => $fraud]), 2);

    // Pertama dari FRAUD_STATUS_TIDAK_DIKETAHUI: alasan pindah ke FRAUD_BELUM_ACCEPT; lalu diulang atas baris FRAUD_BELUM_ACCEPT itu sendiri.
    foreach ([1, 2] as $putaran) {
        expect(fn () => app(FmsKirimUlang::class)->kirimUlang(fraudSegar($baris), F::superAdmin(), bangunUlang: true))
            ->toThrow(FmsKirimUlangDitolak::class, 'fraud_status "'.$fraud.'"');

        $segar = fraudSegar($baris);
        expect($segar->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN)
            ->and($segar->alasan)->toBe(FmsPayloadHasil::FRAUD_BELUM_ACCEPT)
            ->and($segar->payload)->toBeNull()
            ->and($segar->payload_sha256)->toBeNull()
            ->and($segar->next_attempt_at)->toBeNull()
            ->and($segar->resend_seq)->toBe(1)
            ->and($segar->idempotency_key)->toBe($kunciAwal)
            ->and($segar->pesan_terakhir)->toContain('fraud_status "'.$fraud.'"')
            // Yang tersimpan adalah pesan pembangun utuh (untuk deny termasuk kalimat koreksi status lunas), bukan potongannya.
            ->and($segar->pesan_terakhir)->toBe($pesanDiharapkan)
            ->and($segar->riwayat()->count())->toBe(0);
    }

    // Tombol yang sama lewat FmsPenanganan (yang dipakai controller): ditolak dengan pesan alasan, tanpa jejak "dibangun ulang".
    fraudPalsukanMidtrans(fraudObjek($pesanan, ['transaction_status' => 'capture', 'payment_type' => 'credit_card', 'fraud_status' => $fraud]));

    expect(fn () => app(FmsPenanganan::class)->bangunUlangDanKirim(fraudSegar($baris), F::superAdmin()))->toThrow(FmsPenangananDitolak::class, 'fraud_status "'.$fraud.'"');

    // Jejak "dibangun ulang" tidak ada: tidak ada entri Log Aktivitas, tidak ada riwayat percobaan, tidak ada penanda pembuat ulang.
    expect(Activity::query()->where('event', FmsPenanganan::EVENT_PAYLOAD_DIBANGUN_ULANG)->count())->toBe(0)
        ->and(fraudSegar($baris)->riwayat()->count())->toBe(0)
        ->and(fraudSegar($baris)->dibuat_ulang_oleh)->toBeNull();

    // Sesudah itu pun tidak ada yang dikirim ke FMS.
    fraudKirim();
    Http::assertNothingSent();
    expect(fraudSegar($baris)->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN)->and(fraudSegar($baris)->resend_seq)->toBe(1);

    // Kontrol positif: pengirim yang sama memang mengirim pesanan lunas, tetapi tidak baris yang ditahan.
    fraudKontrolPositif([$baris]);
})->with(['challenge', 'deny']);

it('K6 Opsi 2: bentuk nyata Midtrans untuk kartu yang ditolak (transaction_status "deny" + fraud_status "deny") pada buku capture tetap ditahan (FRAUD_BELUM_ACCEPT): nol HTTP ke FMS', function () {
    Http::fake();
    [$pesanan, $buku, $baris] = fraudCatat(['transaction_status' => 'capture', 'payment_type' => 'credit_card'], ['fraud_status']);
    $ditolak = fraudObjek($pesanan, ['transaction_status' => 'deny', 'payment_type' => 'credit_card', 'fraud_status' => 'deny']);

    // Pembangun: status di buku (capture) menang atas status Midtrans (deny); fraud_status deny menahannya.
    $hasil = fraudBangun($pesanan, $buku, $ditolak);

    expect($hasil->siapKirim())->toBeFalse()
        ->and($hasil->alasan)->toBe(FmsPayloadHasil::FRAUD_BELUM_ACCEPT)
        ->and($hasil->json)->toBeNull()
        ->and($hasil->pesan)->toContain('fraud_status "deny"')->toContain('Status lunas di web perlu dikoreksi admin');

    // Bangun ulang dengan jawaban Midtrans berbentuk sama: tetap ditahan, kunci tidak dinaikkan, tidak ada yang dikirim.
    fraudPalsukanMidtrans($ditolak);

    expect(fn () => app(FmsKirimUlang::class)->kirimUlang($baris, F::superAdmin(), bangunUlang: true))->toThrow(FmsKirimUlangDitolak::class, 'fraud_status "deny"');

    $segar = fraudSegar($baris);
    expect($segar->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN)
        ->and($segar->alasan)->toBe(FmsPayloadHasil::FRAUD_BELUM_ACCEPT)
        ->and($segar->payload)->toBeNull()
        ->and($segar->resend_seq)->toBe(1);

    fraudKirim();
    Http::assertNothingSent();

    fraudKontrolPositif([$baris]);
});

it('pesan penolakan "Bangun ulang & kirim" untuk alasan yang diputuskan Midtrans mengarah ke dasbor Midtrans, bukan "Perbaiki datanya" (hanya di pesan penolakan, tidak disimpan di baris)', function (?string $fraud) {
    $ubah = ['transaction_status' => 'capture', 'payment_type' => 'credit_card'] + ($fraud !== null ? ['fraud_status' => $fraud] : []);
    $hapus = $fraud === null ? ['fraud_status'] : [];
    [$pesanan, , $baris] = fraudCatat($ubah, $hapus);
    fraudPalsukanMidtrans(fraudObjek($pesanan, $ubah, $hapus), 2);

    // Lewat layanan dan lewat FmsPenanganan (yang dipakai controller dan tampil sebagai pesan galat di halaman admin).
    $pesanLayanan = fraudPesanTolak(fn () => app(FmsKirimUlang::class)->kirimUlang($baris, F::superAdmin(), bangunUlang: true));
    $pesanAdmin = fraudPesanTolak(fn () => app(FmsPenanganan::class)->bangunUlangDanKirim(fraudSegar($baris), F::superAdmin()));

    foreach ([$pesanLayanan, $pesanAdmin] as $pesan) {
        expect($pesan)->toEndWith(' Keputusan ada di Midtrans, bukan pada data web: periksa transaksinya di dasbor Midtrans, lalu coba lagi setelah statusnya berubah.')
            ->not->toContain('Perbaiki datanya');
    }

    // Akhiran hanya untuk pesan penolakan: yang tersimpan di baris tetap pesan pembangun.
    expect(fraudSegar($baris)->pesan_terakhir)->not->toContain('Keputusan ada di Midtrans')->not->toContain('Perbaiki datanya')
        ->and(fraudSegar($baris)->alasan)->toBe($fraud === null ? FmsPayloadHasil::FRAUD_STATUS_TIDAK_DIKETAHUI : FmsPayloadHasil::FRAUD_BELUM_ACCEPT);
})->with([
    'FRAUD_BELUM_ACCEPT (challenge)' => ['challenge'],
    'FRAUD_BELUM_ACCEPT (deny)' => ['deny'],
    'FRAUD_STATUS_TIDAK_DIKETAHUI (Midtrans tidak mengirim fraud_status)' => [null],
]);

it('pesan penolakan "Bangun ulang & kirim" untuk alasan data (email tidak sah) tetap berakhiran lama "Perbaiki datanya lalu coba lagi."', function () {
    [, , $baris] = fraudCatat([], [], 'FULL', ['email' => 'bukan-email']);
    expect($baris->alasan)->toBe(FmsPayloadHasil::EMAIL_TIDAK_VALID);
    fraudTidakAdaPanggilanMidtrans();

    $pesan = fraudPesanTolak(fn () => app(FmsKirimUlang::class)->kirimUlang($baris, F::superAdmin(), bangunUlang: true));

    expect($pesan)->toEndWith(' Perbaiki datanya lalu coba lagi.')->not->toContain('Keputusan ada di Midtrans');
});

it('"Kirim ulang" biasa atas baris tanpa payload: alasan yang diputuskan Midtrans diarahkan ke Midtrans (bukan memperbaiki data); alasan data tetap diarahkan memperbaiki data', function () {
    [, , $fraud] = fraudCatat(['transaction_status' => 'capture', 'payment_type' => 'credit_card', 'fraud_status' => 'challenge']);
    [, , $data] = fraudCatat([], [], 'FULL', ['nama' => 'Siti Aminah', 'email' => 'bukan-email']);
    fraudTidakAdaPanggilanMidtrans();

    $pesanFraud = fraudPesanTolak(fn () => app(FmsPenanganan::class)->kirimUlang($fraud, F::admin()));
    $pesanData = fraudPesanTolak(fn () => app(FmsPenanganan::class)->kirimUlang($data, F::admin()));

    expect($pesanFraud)->toContain('belum "accept"')->toContain('Keputusan ada di Midtrans, bukan pada data web')->toContain('Bangun ulang & kirim')
        ->not->toContain('memperbaiki datanya')
        ->and($pesanData)->toContain('memperbaiki datanya')->toContain('Bangun ulang & kirim')->not->toContain('Keputusan ada di Midtrans');
});

it('langkah setelah perbaiki email: baris yang ditahan karena status Midtrans (FRAUD_*) tidak disarankan "Bangun ulang & kirim ... dengan email yang benar"; baris beremail tidak sah tetap disarankan', function () {
    [, , $belumAccept] = fraudCatat(['transaction_status' => 'capture', 'payment_type' => 'credit_card', 'fraud_status' => 'deny']);
    [, , $tidakDiketahui] = fraudCatat(['transaction_status' => 'capture', 'payment_type' => 'credit_card'], ['fraud_status'], 'FULL', ['nama' => 'Siti Aminah', 'email' => 'siti@example.com']);
    [, , $emailSalah] = fraudCatat([], [], 'FULL', ['nama' => 'Andi Wijaya', 'email' => 'bukan-email']);

    expect($belumAccept->alasan)->toBe(FmsPayloadHasil::FRAUD_BELUM_ACCEPT)
        ->and($tidakDiketahui->alasan)->toBe(FmsPayloadHasil::FRAUD_STATUS_TIDAK_DIKETAHUI)
        ->and(FmsPenanganan::langkahSetelahPerbaikiEmail($belumAccept))->toBeNull()
        ->and(FmsPenanganan::langkahSetelahPerbaikiEmail($tidakDiketahui))->toBeNull()
        ->and(FmsPenanganan::langkahSetelahPerbaikiEmail($emailSalah))->toContain('Bangun ulang & kirim');
});

it('K6 Opsi 2: bangun ulang atas baris FRAUD_BELUM_ACCEPT yang kini accept di Midtrans (capture atau settlement) terkirim dengan kunci :r2 dan fraudStatus accept', function (string $semula, string $kini) {
    [$pesanan, $buku, $baris] = fraudCatat(['transaction_status' => 'capture', 'payment_type' => 'credit_card', 'fraud_status' => $semula]);
    expect($baris->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN)->and($baris->alasan)->toBe(FmsPayloadHasil::FRAUD_BELUM_ACCEPT)->and($baris->payload)->toBeNull();

    // Midtrans kemudian menyetujui kartunya (accept, atau settlement seperti yang dijanjikan teks pesan): super-admin memilih
    // "Bangun ulang & kirim". Status di buku (capture) menang atas status Midtrans saat ini, jadi yang dikirim tetap capture + accept.
    fraudPalsukanMidtrans(fraudObjek($pesanan, ['transaction_status' => $kini, 'payment_type' => 'credit_card', 'fraud_status' => 'accept']));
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
        ->and(fraudSegar($baris)->status_sinkron)->toBe(FmsOutbox::SENT)
        // Pemulihan yang berhasil tercatat sekali di Log Aktivitas (kebalikan dari penolakan, yang tidak meninggalkan jejak).
        ->and(Activity::query()->where('event', FmsPenanganan::EVENT_PAYLOAD_DIBANGUN_ULANG)->count())->toBe(1);
})->with([
    'semula challenge, kini capture' => ['challenge', 'capture'],
    'semula challenge, kini settlement' => ['challenge', 'settlement'],
    'semula deny, kini capture' => ['deny', 'capture'],
    'semula deny, kini settlement' => ['deny', 'settlement'],
]);

it('FMS tetap menolak 422 FRAUD_NOT_ACCEPTED (jaring pengaman: payload capture + challenge yang sudah ada di antrean): NEEDS_ADMIN dengan alasan FMS, tanpa coba lagi', function () {
    [, , $baris] = fraudCatat(['transaction_status' => 'capture', 'payment_type' => 'credit_card', 'fraud_status' => 'accept']);
    // Baris lama yang terlanjur PENDING berisi capture + challenge (dibangun sebelum K6 Opsi 2): FMS menolaknya.
    $payload = json_decode((string) $baris->payload, true);
    $payload['payment']['midtrans']['fraudStatus'] = 'challenge';
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    DB::table('fms_outbox')->where('id', $baris->id)->update(['payload' => $json, 'payload_sha256' => hash('sha256', $json)]);
    $rekam = FX::palsukan([FX::galat(422, 'VALIDATION', 'FRAUD_NOT_ACCEPTED', ['fieldErrors' => ['payment.midtrans.fraudStatus' => 'Harus accept untuk status capture']])]);

    fraudKirim();
    $this->travelTo(now()->addDays(1));
    fraudKirim();

    $segar = fraudSegar($baris);
    expect($rekam)->toHaveCount(1)
        ->and($rekam[0]->body())->toContain('"fraudStatus":"challenge"')
        ->and($segar->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN)
        ->and($segar->alasan)->toBe('FRAUD_NOT_ACCEPTED')
        ->and($segar->next_attempt_at)->toBeNull();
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

it('K6 Opsi 2: pencocokan celah untuk capture + challenge atau deny: NEEDS_ADMIN/FRAUD_BELUM_ACCEPT tanpa payload, tanpa email, nol HTTP ke FMS', function (string $fraud) {
    config(['fms.enabled' => false]);
    $pesanan = F::pesanan('FULL', ['admin_fee' => 4440, 'nama' => 'Budi Santoso', 'email' => 'budi@example.com', 'no_hp' => '081234567890']);
    $buku = F::layanan()->catatDariMidtrans($pesanan, fraudObjek($pesanan, ['transaction_status' => 'capture', 'payment_type' => 'credit_card', 'fraud_status' => 'accept']))->fresh();
    FX::aktifkan();
    config(['fms.email_enabled' => true]);
    $this->travelTo(now()->addMinutes(10));
    Http::fake();
    Mail::fake();
    $pesanDiharapkan = fraudPesanTahan($pesanan, $buku, $fraud);
    fraudPalsukanMidtrans(fraudObjek($pesanan, ['transaction_status' => 'capture', 'payment_type' => 'credit_card', 'fraud_status' => $fraud]));

    expect(Artisan::call('fms:cocokkan-outbox'))->toBe(0);
    $keluaran = Artisan::output();

    $baris = FmsOutbox::query()->where('pembayaran_pesanan_id', $buku->id)->sole();
    expect($baris->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN)
        ->and($baris->alasan)->toBe(FmsPayloadHasil::FRAUD_BELUM_ACCEPT)
        ->and($baris->payload)->toBeNull()
        ->and($baris->payload_sha256)->toBeNull()
        ->and($baris->next_attempt_at)->toBeNull()
        ->and($baris->resend_seq)->toBe(1)
        ->and($baris->status_email)->toBe(FmsOutbox::EMAIL_DILEWATI)
        ->and($baris->email_sent_at)->toBeNull()
        ->and($baris->pesan_terakhir)->toContain('fraud_status "'.$fraud.'"')
        // Yang tersimpan (dan dibaca admin) adalah pesan pembangun utuh, bukan potongan awalnya.
        ->and($baris->pesan_terakhir)->toBe($pesanDiharapkan)
        ->and($baris->pesan_terakhir)->not->toContain('Budi')->not->toContain('budi@example.com')
        ->and($keluaran)->not->toContain('budi@example.com')->not->toContain('Budi');

    // Pengirim sinkron dan pengirim email tidak menyentuh baris ini: nol permintaan HTTP, nol email.
    fraudKirim();
    Artisan::call('fms:kirim-email');
    // Putaran pencocokan berikutnya idempoten: baris yang sudah ada tidak ditimpa.
    Artisan::call('fms:cocokkan-outbox');

    Http::assertNothingSent();
    Mail::assertNothingSent();
    Mail::assertNothingQueued();
    expect(FmsOutbox::query()->count())->toBe(1)->and(fraudSegar($baris)->alasan)->toBe(FmsPayloadHasil::FRAUD_BELUM_ACCEPT);

    // Kontrol positif: pengirim yang sama memang mengirim pesanan lunas, tetapi tidak baris yang ditahan.
    fraudKontrolPositif([$baris]);
})->with(['challenge', 'deny']);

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

it('K6 Opsi 2: panel detail pesanan menampilkan FRAUD_BELUM_ACCEPT sebagai perlu tindakan: penjelasan katalog, pesan baris, tombol "Bangun ulang & kirim" dan "Tandai ditangani manual" hanya untuk super-admin', function (string $fraud) {
    [, , $baris] = fraudCatat(['transaction_status' => 'capture', 'payment_type' => 'credit_card', 'fraud_status' => $fraud]);

    expect($baris->alasan)->toBe(FmsPayloadHasil::FRAUD_BELUM_ACCEPT);

    $super = test()->actingAs(F::superAdmin())->get(route('admin.pesan-program.show', $baris->pesan_program_id))->assertOk()->getContent();
    $admin = test()->actingAs(F::admin())->get(route('admin.pesan-program.show', $baris->pesan_program_id))->assertOk()->getContent();

    expect($super)->toContain('<code>FRAUD_BELUM_ACCEPT</code>')->toContain('Perlu tindakan')
        ->toContain('dasbor Midtrans')->toContain('Web menahannya dan tidak mengirim ke FMS')->toContain('status lunas di web perlu dikoreksi admin')
        ->toContain('admin web (data pesanan atau buku pembayaran)')
        // pesan khusus baris tampil di samping penjelasan katalog: pakai kalimat yang hanya ada di pesan baris (tidak ada di katalog)
        ->toContain($fraud === 'deny' ? 'tidak mengoreksinya otomatis' : 'Bila Midtrans sudah mengubahnya menjadi accept atau settlement')
        ->toContain('data-aksi-fms="bangun-ulang"')->toContain('data-aksi-fms="tandai-selesai"')->toContain('Tandai ditangani manual')
        // tidak ada payload, jadi "Kirim ulang" biasa tidak ditawarkan
        ->not->toContain('data-aksi-fms="kirim-ulang"');
    // Admin biasa melihat alasannya, tetapi kedua tombol (dan "Kirim ulang", karena tanpa payload) hanya milik super-admin.
    expect($admin)->toContain('<code>FRAUD_BELUM_ACCEPT</code>')->toContain('Perlu tindakan')
        ->not->toContain('data-aksi-fms="bangun-ulang"')->not->toContain('data-aksi-fms="tandai-selesai"')->not->toContain('data-aksi-fms="kirim-ulang"');
})->with(['challenge', 'deny']);

it('K6 Opsi 2: halaman "Sinkron FMS" mencantumkan FRAUD_BELUM_ACCEPT sebagai perlu tindakan (daftar dan badge sidebar memakai satu definisi scope perluTindakan) dengan tombol yang benar', function () {
    [, , $challenge] = fraudCatat(['transaction_status' => 'capture', 'payment_type' => 'credit_card', 'fraud_status' => 'challenge']);
    [, , $deny] = fraudCatat(['transaction_status' => 'capture', 'payment_type' => 'credit_card', 'fraud_status' => 'deny'], [], 'FULL', ['nama' => 'Siti Aminah', 'email' => 'siti@example.com']);
    [, , $lunas] = fraudCatat(['transaction_status' => 'capture', 'payment_type' => 'credit_card', 'fraud_status' => 'accept'], [], 'FULL', ['nama' => 'Andi Wijaya', 'email' => 'andi@example.com']);

    expect(FmsOutbox::query()->perluTindakan()->pluck('alasan')->all())->toBe([FmsPayloadHasil::FRAUD_BELUM_ACCEPT, FmsPayloadHasil::FRAUD_BELUM_ACCEPT])
        ->and(FmsOutbox::query()->perluTindakan()->pluck('id')->sort()->values()->all())->toBe([$challenge->id, $deny->id])
        ->and($lunas->status_sinkron)->toBe(FmsOutbox::PENDING);

    $super = test()->actingAs(F::superAdmin())->get(route('admin.fms.index'))->assertOk()->getContent();
    $admin = test()->actingAs(F::admin())->get(route('admin.fms.index'))->assertOk()->getContent();

    expect($super)->toContain('FRAUD_BELUM_ACCEPT')->toContain('data-fms-id="'.$challenge->id.'"')->toContain('data-fms-id="'.$deny->id.'"')
        ->not->toContain('data-fms-id="'.$lunas->id.'"')
        ->and(substr_count($super, 'data-aksi-fms="bangun-ulang"'))->toBe(2)
        ->and(substr_count($super, 'data-aksi-fms="tandai-selesai"'))->toBe(2)
        ->and($super)->not->toContain('data-aksi-fms="kirim-ulang"')
        ->and($super)->toContain('data-total-fms="2"')
        ->and($super)->toMatch('/data-badge-fms="menu"[^>]*>\s*2\s*</')
        ->and($admin)->toContain('FRAUD_BELUM_ACCEPT')->not->toContain('data-aksi-fms="bangun-ulang"')->not->toContain('data-aksi-fms="tandai-selesai"');
});

it('K6 Opsi 2: baris FRAUD_BELUM_ACCEPT dapat ditandai ditangani manual (super-admin) tanpa permintaan ke FMS, dan keluar dari daftar perlu tindakan', function () {
    Http::fake();
    [, , $baris] = fraudCatat(['transaction_status' => 'capture', 'payment_type' => 'credit_card', 'fraud_status' => 'deny']);

    $hasil = app(FmsPenanganan::class)->tandaiSelesai($baris, F::superAdmin(), 'Midtrans tetap deny; status lunas pesanan dikoreksi admin.');

    expect($hasil->status_sinkron)->toBe(FmsOutbox::DISMISSED)
        ->and(FmsOutbox::query()->perluTindakan()->count())->toBe(0);
    Http::assertNothingSent();
});
