<?php

use App\Console\Commands\AuditPaidOrders;
use App\Models\PesanProgram;
use App\Models\Program;
use App\Services\Payment\MidtransPaymentService;
use App\Support\DashboardMetrics;
use Illuminate\Support\Facades\Log;
use Midtrans\Config as MidtransConfig;
use Midtrans\MT_Tests;

require_once __DIR__.'/../../Support/MT_Tests.php';

/**
 * Batas waktu curl untuk MidtransPaymentService::fetchStatus.
 *
 * SDK Midtrans 2.6.1 tidak memasang timeout curl sama sekali, padahal fetchStatus dipanggil dari webhook, callback
 * browser, payments:sync-pending (CLI tanpa max_execution_time, sampai 200 pesanan per putaran), dan aksi Kirim ulang
 * FMS yang memanggilnya di dalam transaksi database berkunci. Jaringan yang macet menahan semuanya tanpa batas.
 *
 * Dua jenis bukti:
 * - Opsi curl yang SUNGGUH dikirim SDK, dibaca dari stub HTTP bawaan SDK (MT_Tests::$lastHttpRequest['curl']):
 *   batas waktu terpasang, header Authorization tidak hilang, opsi pemanggil dipertahankan, opsi dikembalikan.
 * - curl SUNGGUHAN ke soket lokal yang menerima koneksi tetapi tidak pernah menjawab: berhenti oleh batas waktu dan
 *   dilempar sebagai exception (bukan null, yang berarti "belum ada transaksi" dan dipakai sebagai gerbang pembatalan);
 *   sync() menjadi RESULT_ERROR dan webhook membalas 503 supaya Midtrans mengirim ulang.
 *
 * Tidak ada jaringan nyata: stub tidak membuka koneksi, dan soket lokal hanya di 127.0.0.1.
 */
beforeEach(function () {
    MT_Tests::reset();
    config([
        'midtrans.server_key' => 'SB-Mid-server-TEST',
        'midtrans.status_connect_timeout' => 5,
        'midtrans.status_timeout' => 10,
    ]);

    $this->kunciServerAsli = MidtransConfig::$serverKey;
    $this->produksiAsli = MidtransConfig::$isProduction;
    $this->opsiCurlAsli = MidtransConfig::$curlOptions;
    MidtransConfig::$serverKey = 'SB-Mid-server-TEST';
    MidtransConfig::$isProduction = false;
    MidtransConfig::$curlOptions = [];
    $this->soketMacet = null;
});

afterEach(function () {
    MT_Tests::reset();
    MidtransConfig::$serverKey = $this->kunciServerAsli;
    MidtransConfig::$isProduction = $this->produksiAsli;
    MidtransConfig::$curlOptions = $this->opsiCurlAsli;

    if (is_resource($this->soketMacet)) {
        fclose($this->soketMacet);
    }
});

/** Stub HTTP SDK menjawab $badan (array dijadikan JSON); opsi curl akhir tercatat di MT_Tests::$lastHttpRequest['curl']. */
function fbwStubJawab(array|string $badan): void
{
    MT_Tests::$stubHttp = true;
    MT_Tests::$stubHttpResponse = is_array($badan) ? json_encode($badan) : $badan;
}

/** Opsi curl yang terakhir dikirim SDK (setelah digabung dengan MidtransConfig::$curlOptions). */
function fbwOpsiTerkirim(): array
{
    return MT_Tests::$lastHttpRequest['curl'];
}

/** Header Authorization yang harus selalu ikut terkirim (kunci server uji). */
function fbwAuthorization(): string
{
    return 'Authorization: Basic '.base64_encode('SB-Mid-server-TEST:');
}

/** Exception yang dilempar fetchStatus (null bila tidak melempar). */
function fbwTangkap(string $orderId): ?Throwable
{
    try {
        app(MidtransPaymentService::class)->fetchStatus($orderId);
    } catch (Throwable $e) {
        return $e;
    }

    return null;
}

/**
 * Soket lokal yang menerima koneksi (backlog kernel) tetapi tidak pernah membaca atau menjawab, lalu arahkan SDK ke sana.
 * Proxy lingkungan dimatikan agar tidak ada jaringan sungguhan yang tersentuh.
 */
function fbwArahkanKeServerMacet(): void
{
    $soket = stream_socket_server('tcp://127.0.0.1:0', $kodeGalat, $pesanGalat);
    expect($soket)->not->toBeFalse();

    test()->soketMacet = $soket;
    $alamat = stream_socket_get_name($soket, false);

    // CURLOPT_LOW_SPEED_*: jaring pengaman tes saja. Bila batas waktu fetchStatus hilang, curl berhenti sendiri setelah 15 detik
    // tanpa data (asersi durasi di tes gagal), bukan menggantung selamanya. Tidak menyentuh CURLOPT_TIMEOUT yang sedang diuji.
    MidtransConfig::$curlOptions = [
        CURLOPT_HTTPHEADER => [],
        CURLOPT_URL => 'http://'.$alamat.'/',
        CURLOPT_PROXY => '',
        CURLOPT_LOW_SPEED_LIMIT => 1,
        CURLOPT_LOW_SPEED_TIME => 15,
    ];
}

function fbwPesanan(): PesanProgram
{
    $program = Program::firstOrCreate(['title' => 'Program Batas Waktu'], ['harga' => 1000000, 'content' => 'x', 'status' => 'active']);

    return PesanProgram::unguarded(fn () => PesanProgram::create([
        'id_program' => $program->id,
        'nama' => 'Peserta Batas Waktu', 'email' => 'batas.waktu@example.test', 'no_hp' => '081300011122',
        'tempat_lahir' => 'Bandung', 'tgl_lahir' => '1995-03-04', 'jenis_kelamin' => 'Perempuan',
        'alamat_ktp' => 'Jl. KTP 1', 'alamat_domisili' => 'Jl. Domisili 2', 'pendidikan' => 'S1',
        'status' => 'process_full', 'harga' => 1000000, 'admin_fee' => 0,
        'order_id' => 'fbw-order-1',
    ]));
}

// ---------------------------------------------------------------------
// Opsi curl yang sungguh dikirim SDK
// ---------------------------------------------------------------------

test('bawaan: batas waktu koneksi 5 detik dan total 10 detik terpasang di opsi curl SDK', function () {
    fbwStubJawab(['status_code' => '201', 'transaction_status' => 'pending', 'order_id' => 'fbw-1']);

    $hasil = app(MidtransPaymentService::class)->fetchStatus('fbw-1');

    expect($hasil->transaction_status)->toBe('pending')
        ->and(fbwOpsiTerkirim()[CURLOPT_CONNECTTIMEOUT])->toBe(5)
        ->and(fbwOpsiTerkirim()[CURLOPT_TIMEOUT])->toBe(10)
        ->and(MidtransPaymentService::CONNECT_TIMEOUT_STATUS_BAWAAN)->toBe(5)
        ->and(MidtransPaymentService::TIMEOUT_STATUS_BAWAAN)->toBe(10);
});

test('nilai di config/midtrans.php: koneksi 5 detik, total 10 detik', function () {
    // beforeEach menimpa config dengan nilai yang sama; baca berkas aslinya supaya salah ketik kunci tertangkap.
    $aslinya = require config_path('midtrans.php');

    expect($aslinya['status_connect_timeout'])->toBe(5)
        ->and($aslinya['status_timeout'])->toBe(10);
});

test('batas waktu tidak menghilangkan header Authorization dan header bawaan SDK', function () {
    fbwStubJawab(['status_code' => '201', 'transaction_status' => 'pending']);

    app(MidtransPaymentService::class)->fetchStatus('fbw-2');

    $header = fbwOpsiTerkirim()[CURLOPT_HTTPHEADER];
    expect($header)->toContain(fbwAuthorization())
        ->and($header)->toContain('Accept: application/json')
        ->and($header)->toContain('Content-Type: application/json')
        ->and(MT_Tests::$lastHttpRequest['server_key'])->toBe('SB-Mid-server-TEST');
});

test('config mengubah batas waktu; nilai sah dipakai apa adanya', function (mixed $nilai, int $diharapkan) {
    config(['midtrans.status_connect_timeout' => $nilai, 'midtrans.status_timeout' => $nilai]);
    fbwStubJawab(['status_code' => '201', 'transaction_status' => 'pending']);

    app(MidtransPaymentService::class)->fetchStatus('fbw-4');

    expect(fbwOpsiTerkirim()[CURLOPT_CONNECTTIMEOUT])->toBe($diharapkan)
        ->and(fbwOpsiTerkirim()[CURLOPT_TIMEOUT])->toBe($diharapkan);
})->with([
    'satu detik (batas bawah sah)' => [1, 1],
    'tiga detik' => [3, 3],
    'string angka' => ['7', 7],
]);

test('nilai config kosong, nol, negatif, atau bukan angka memakai bawaan karena curl memaknai 0 sebagai tanpa batas', function (mixed $nilai) {
    config(['midtrans.status_connect_timeout' => $nilai, 'midtrans.status_timeout' => $nilai]);
    fbwStubJawab(['status_code' => '201', 'transaction_status' => 'pending']);

    app(MidtransPaymentService::class)->fetchStatus('fbw-5');

    expect(fbwOpsiTerkirim()[CURLOPT_CONNECTTIMEOUT])->toBe(5)
        ->and(fbwOpsiTerkirim()[CURLOPT_TIMEOUT])->toBe(10);
})->with([
    'nol' => [0],
    'negatif' => [-3],
    'kosong' => [''],
    'null' => [null],
    'bukan angka' => ['abc'],
]);

test('opsi curl yang sudah dipasang pemanggil dipertahankan untuk koneksi DAN total, header pemanggil ikut terkirim', function () {
    MidtransConfig::$curlOptions = [CURLOPT_HTTPHEADER => ['X-Uji: ya'], CURLOPT_CONNECTTIMEOUT => 1, CURLOPT_TIMEOUT => 2];
    fbwStubJawab(['status_code' => '201', 'transaction_status' => 'pending']);

    app(MidtransPaymentService::class)->fetchStatus('fbw-3');

    expect(fbwOpsiTerkirim()[CURLOPT_CONNECTTIMEOUT])->toBe(1)
        ->and(fbwOpsiTerkirim()[CURLOPT_TIMEOUT])->toBe(2)
        ->and(fbwOpsiTerkirim()[CURLOPT_HTTPHEADER])->toContain('X-Uji: ya')
        ->and(fbwOpsiTerkirim()[CURLOPT_HTTPHEADER])->toContain(fbwAuthorization());
});

test('batas pemanggil nyata dipertahankan: DashboardMetrics lebih ketat, AuditPaidOrders sengaja lebih longgar', function (string $kelas, int $koneksi, int $total) {
    // Persis opsi yang dipasang kedua pemanggil itu sebelum memanggil fetchStatus (lihat periksaKeMidtrans dan pasangBatasWaktuMidtrans).
    $awal = [CURLOPT_HTTPHEADER => [], CURLOPT_CONNECTTIMEOUT => $kelas::CONNECT_TIMEOUT_MIDTRANS, CURLOPT_TIMEOUT => $kelas::TIMEOUT_MIDTRANS];
    MidtransConfig::$curlOptions = $awal;
    fbwStubJawab(['status_code' => '201', 'transaction_status' => 'pending']);

    app(MidtransPaymentService::class)->fetchStatus('fbw-pemanggil');

    expect(fbwOpsiTerkirim()[CURLOPT_CONNECTTIMEOUT])->toBe($koneksi)
        ->and(fbwOpsiTerkirim()[CURLOPT_TIMEOUT])->toBe($total)
        ->and(MidtransConfig::$curlOptions)->toBe($awal);
})->with([
    'DashboardMetrics 3/8' => [DashboardMetrics::class, 3, 8],
    'AuditPaidOrders 5/15' => [AuditPaidOrders::class, 5, 15],
]);

// ---------------------------------------------------------------------
// Opsi curl dikembalikan seperti semula (alur lain tidak terkena batas waktu)
// ---------------------------------------------------------------------

test('opsi curl SDK dikembalikan seperti semula setelah sukses', function (array $awal) {
    MidtransConfig::$curlOptions = $awal;
    fbwStubJawab(['status_code' => '200', 'transaction_status' => 'settlement']);

    $hasil = app(MidtransPaymentService::class)->fetchStatus('fbw-6');

    expect($hasil->transaction_status)->toBe('settlement')
        ->and(MidtransConfig::$curlOptions)->toBe($awal);
})->with([
    'opsi awal kosong' => [[]],
    'opsi awal berisi' => [[CURLOPT_HTTPHEADER => ['X-Uji: ya'], CURLOPT_TIMEOUT => 2]],
]);

test('404 asli berarti belum ada transaksi (null) dan opsi curl dikembalikan', function () {
    MidtransConfig::$curlOptions = [CURLOPT_HTTPHEADER => ['X-Uji: ya']];
    fbwStubJawab(['status_code' => '404', 'status_message' => 'Transaction doesn\'t exist.']);

    $hasil = app(MidtransPaymentService::class)->fetchStatus('fbw-404');

    expect($hasil)->toBeNull()
        ->and(MidtransConfig::$curlOptions)->toBe([CURLOPT_HTTPHEADER => ['X-Uji: ya']]);
});

test('galat 500 dilempar dengan kodenya dan opsi curl dikembalikan', function () {
    MidtransConfig::$curlOptions = [CURLOPT_HTTPHEADER => []];
    fbwStubJawab(['status_code' => '500', 'status_message' => 'Internal error']);

    $dilempar = fbwTangkap('fbw-500');

    expect($dilempar)->toBeInstanceOf(Throwable::class)
        ->and($dilempar->getCode())->toBe(500)
        ->and(MidtransConfig::$curlOptions)->toBe([CURLOPT_HTTPHEADER => []]);
});

test('respons 200 yang bukan objek JSON dilempar sebagai UnexpectedValueException dan opsi curl tetap dikembalikan', function (string $badan) {
    $awal = [CURLOPT_HTTPHEADER => ['X-Uji: ya'], CURLOPT_CONNECTTIMEOUT => 1, CURLOPT_TIMEOUT => 2];
    MidtransConfig::$curlOptions = $awal;
    fbwStubJawab($badan);

    $dilempar = fbwTangkap('fbw-bukan-objek');

    // Jalan keluar ini berada SESUDAH blok try/catch/finally; opsi harus sudah pulih sebelum exception dilempar.
    expect($dilempar)->toBeInstanceOf(UnexpectedValueException::class)
        ->and(MidtransConfig::$curlOptions)->toBe($awal);
})->with([
    'body kosong' => [''],
    'JSON null' => ['null'],
    'skalar' => ['123'],
    'halaman HTML pemeliharaan' => ['<html><body>Maintenance</body></html>'],
]);

test('dua panggilan berurutan mengirim opsi yang sama dan keadaan pemanggil pulih di antaranya', function () {
    $awal = [CURLOPT_HTTPHEADER => ['X-Uji: ya']];
    MidtransConfig::$curlOptions = $awal;
    fbwStubJawab(['status_code' => '201', 'transaction_status' => 'pending']);
    $layanan = app(MidtransPaymentService::class);

    $layanan->fetchStatus('fbw-ulang-1');
    $pertama = fbwOpsiTerkirim();
    $antara = MidtransConfig::$curlOptions;

    $layanan->fetchStatus('fbw-ulang-2');
    $kedua = fbwOpsiTerkirim();

    // CURLOPT_URL berbeda karena order_id berbeda; selebihnya harus sama persis.
    unset($pertama[CURLOPT_URL], $kedua[CURLOPT_URL]);
    expect($antara)->toBe($awal)
        ->and($kedua)->toBe($pertama)
        ->and($kedua[CURLOPT_TIMEOUT])->toBe(10)
        ->and(MidtransConfig::$curlOptions)->toBe($awal);
});

// ---------------------------------------------------------------------
// curl sungguhan ke soket yang tidak menjawab
// ---------------------------------------------------------------------

test('jaringan yang tidak menjawab dihentikan batas waktu dan dilempar sebagai exception, bukan null', function () {
    config(['midtrans.status_connect_timeout' => 1, 'midtrans.status_timeout' => 1]);
    fbwArahkanKeServerMacet();
    $awal = MidtransConfig::$curlOptions;

    $mulai = hrtime(true);
    $dilempar = null;
    $hasil = 'belum';
    try {
        $hasil = app(MidtransPaymentService::class)->fetchStatus('fbw-macet');
    } catch (Throwable $e) {
        $dilempar = $e;
    }
    $lama = (hrtime(true) - $mulai) / 1e9;

    // Tanpa batas waktu, panggilan ini tidak pernah kembali. null akan terbaca "belum ada transaksi" (gerbang pembatalan).
    // Batas atas 8 detik membedakan batas 1 detik ini dari bawaan 10 detik dan dari jaring pengaman 15 detik.
    expect($dilempar)->toBeInstanceOf(Throwable::class)
        ->and($hasil)->toBe('belum')
        ->and($dilempar->getCode())->toBe(CURLE_OPERATION_TIMEDOUT)
        ->and($dilempar->getMessage())->toMatch('/timed out/i')
        ->and($lama)->toBeGreaterThan(0.8)
        ->and($lama)->toBeLessThan(8.0)
        ->and(MidtransConfig::$curlOptions)->toBe($awal);
});

test('sync() pada jaringan yang tidak menjawab menghasilkan error, pesanan tidak diubah sama sekali', function () {
    config(['midtrans.status_connect_timeout' => 1, 'midtrans.status_timeout' => 1]);
    Log::spy();
    $pesanan = fbwPesanan();
    fbwArahkanKeServerMacet();

    $mulai = hrtime(true);
    $hasil = app(MidtransPaymentService::class)->sync($pesanan);
    $lama = (hrtime(true) - $mulai) / 1e9;

    $segar = $pesanan->fresh();
    expect($hasil)->toBe(MidtransPaymentService::RESULT_ERROR)
        ->and($lama)->toBeLessThan(8.0)
        ->and($segar->status)->toBe('process_full')
        ->and($segar->midtrans_status)->toBeNull()
        ->and($segar->payment_synced_at)->toBeNull();

    Log::shouldHaveReceived('warning')->withArgs(fn (string $pesan) => str_contains($pesan, 'Midtrans sync gagal menghubungi API'))->once();
});

test('webhook Midtrans membalas 503 saat API tidak menjawab, supaya Midtrans mengirim ulang, dan pesanan tidak diubah', function () {
    config(['midtrans.status_connect_timeout' => 1, 'midtrans.status_timeout' => 1]);
    $pesanan = fbwPesanan();
    fbwArahkanKeServerMacet();

    $payload = ['order_id' => $pesanan->order_id, 'status_code' => '200', 'gross_amount' => '1000000.00', 'transaction_status' => 'settlement'];
    $payload['signature_key'] = hash('sha512', $payload['order_id'].$payload['status_code'].$payload['gross_amount'].'SB-Mid-server-TEST');

    $mulai = hrtime(true);
    $respons = test()->postJson(route('midtrans.notification'), $payload);
    $lama = (hrtime(true) - $mulai) / 1e9;

    $segar = $pesanan->fresh();
    $respons->assertStatus(503)->assertJson(['message' => 'Temporary error, please retry']);
    expect($lama)->toBeLessThan(8.0)
        ->and($segar->status)->toBe('process_full')
        ->and($segar->midtrans_status)->toBeNull();
});
