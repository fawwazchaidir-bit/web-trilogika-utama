<?php

use App\Services\Fms\FmsClient;
use App\Services\Fms\FmsKonfigurasi;
use App\Services\Fms\FmsResponse;
use App\Services\Fms\FmsSigner;
use App\Services\Fms\FmsTidakDikonfigurasi;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Support\FmsFixtures;

/**
 * Klien HTTP FMS dengan Http::fake: badan yang dikirim PERSIS string yang ditandatangani, header otentikasi lengkap,
 * nonce baru tiap percobaan, tanpa redirect dan tanpa retry bawaan, kegagalan jaringan menjadi hasil (bukan exception).
 * Tidak ada jaringan nyata.
 */
const KLIEN_ORDER_ID = '9b1f2c1e-3a45-4c0e-9d3b-0f6a7e1b2c3d';

const KLIEN_KUNCI = 'wp:midtrans:9b1f2c1e-3a45-4c0e-9d3b-0f6a7e1b2c3d';

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-12-08 10:00:00', 'Asia/Jakarta'));
});

function fmsKlien(): FmsClient
{
    return new FmsClient(FmsFixtures::BASE_URL, FmsFixtures::KEY_ID, FmsFixtures::RAHASIA);
}

/** Badan beku dengan karakter yang rawan di-encode ulang: huruf non-ASCII dan garis miring. */
function fmsBadanUji(): string
{
    return json_encode(['registration' => ['participant' => ['name' => 'Budi Santoso é']], 'catatan' => 'a/b', 'jumlah' => 150000], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
}

/** @return list<array{0: Request, 1: array<string, mixed>}> permintaan beserta opsi Guzzle yang sampai ke handler */
function fmsFakeMerekam(array $balasan = ['data' => ['ok' => true]], int $status = 201, array $header = []): ArrayObject
{
    $rekam = new ArrayObject;

    Http::fake(function (Request $request, array $opsi) use ($rekam, $balasan, $status, $header) {
        $rekam->append([$request, $opsi]);

        return Http::response($balasan, $status, $header);
    });

    return $rekam;
}

it('POST: URL, metode, header otentikasi, kunci idempotensi, dan badan persis string yang diberikan', function () {
    $rekam = fmsFakeMerekam();
    $badan = fmsBadanUji();

    $hasil = fmsKlien()->kirimPembayaran($badan, KLIEN_KUNCI);

    expect($rekam)->toHaveCount(1);
    /** @var Request $r */
    [$r] = $rekam[0];

    expect($r->method())->toBe('POST')
        ->and($r->url())->toBe('https://keuangan.example.id/api/integration/v1/participant-payments')
        ->and($r->body())->toBe($badan)
        ->and($r->body())->toContain('é')->toContain('a/b')
        ->and($r->header('X-FMS-Key'))->toBe([FmsFixtures::KEY_ID])
        ->and($r->header('X-FMS-Timestamp'))->toBe([(string) Carbon::now()->getTimestamp()])
        ->and($r->header('X-FMS-Nonce')[0])->toMatch(FmsSigner::POLA_NONCE)
        ->and($r->header('X-FMS-Signature')[0])->toMatch(FmsSigner::POLA_TANDA_TANGAN)
        ->and($r->header('Idempotency-Key'))->toBe([KLIEN_KUNCI])
        ->and($r->header('Content-Type'))->toBe(['application/json'])
        ->and($r->header('Accept'))->toBe(['application/json'])
        ->and($hasil)->toBeInstanceOf(FmsResponse::class)
        ->and($hasil->berhasil())->toBeTrue()
        ->and($hasil->status)->toBe(201)
        ->and($hasil->data())->toBe(['ok' => true]);
});

it('menghitung ulang tanda tangan dari header dan badan yang terekam (cocok dengan algoritma FMS)', function () {
    $rekam = fmsFakeMerekam();
    $badan = fmsBadanUji();

    fmsKlien()->kirimPembayaran($badan, KLIEN_KUNCI);
    [$r] = $rekam[0];

    $hitung = FmsSigner::tandaTangan(
        FmsFixtures::RAHASIA,
        $r->method(),
        (string) parse_url($r->url(), PHP_URL_PATH),
        (string) parse_url($r->url(), PHP_URL_QUERY),
        $r->header('X-FMS-Timestamp')[0],
        $r->header('X-FMS-Nonce')[0],
        $r->body(),
    );

    expect($r->header('X-FMS-Signature')[0])->toBe($hitung);
});

it('badan satu byte berbeda menghasilkan tanda tangan yang berbeda (tanda tangan terikat pada badan terkirim)', function () {
    $rekam = fmsFakeMerekam();

    fmsKlien()->kirimPembayaran(fmsBadanUji(), KLIEN_KUNCI);
    [$r] = $rekam[0];

    $badanLain = $r->body().' ';
    $tandaTanganBadanLain = FmsSigner::tandaTangan(FmsFixtures::RAHASIA, 'POST', '/api/integration/v1/participant-payments', '', $r->header('X-FMS-Timestamp')[0], $r->header('X-FMS-Nonce')[0], $badanLain);

    expect($tandaTanganBadanLain)->not->toBe($r->header('X-FMS-Signature')[0]);
});

it('GET status: tanpa kunci idempotensi, badan kosong, path memuat orderId huruf kecil, tanda tangan atas badan kosong', function () {
    $rekam = fmsFakeMerekam(['data' => ['invoice' => []]], 200);

    $hasil = fmsKlien()->status(strtoupper(KLIEN_ORDER_ID));
    [$r] = $rekam[0];

    expect($r->method())->toBe('GET')
        ->and($r->url())->toBe('https://keuangan.example.id/api/integration/v1/participant-payments/'.KLIEN_ORDER_ID)
        ->and($r->body())->toBe('')
        ->and($r->hasHeader('Idempotency-Key'))->toBeFalse()
        ->and($r->header('X-FMS-Signature')[0])->toBe(FmsSigner::tandaTangan(
            FmsFixtures::RAHASIA, 'GET', '/api/integration/v1/participant-payments/'.KLIEN_ORDER_ID, [], $r->header('X-FMS-Timestamp')[0], $r->header('X-FMS-Nonce')[0], '',
        ))
        ->and($hasil->status)->toBe(200);
});

it('GET pdf: path /pdf dan batas waktu PDF yang lebih longgar', function () {
    $rekam = fmsFakeMerekam(['data' => ['contentBase64' => 'JVBERi0x']], 200);

    fmsKlien()->pdf(KLIEN_ORDER_ID);
    [$r, $opsi] = $rekam[0];

    expect($r->url())->toBe('https://keuangan.example.id/api/integration/v1/participant-payments/'.KLIEN_ORDER_ID.'/pdf')
        ->and($opsi['timeout'])->toBe(30)
        ->and($opsi['connect_timeout'])->toBe(5);
});

it('batas waktu POST dan status mengikuti konfigurasi (penyambungan 5 dtk, permintaan 15 dtk)', function () {
    $rekam = fmsFakeMerekam();

    fmsKlien()->kirimPembayaran(fmsBadanUji(), KLIEN_KUNCI);
    fmsKlien()->status(KLIEN_ORDER_ID);

    foreach ($rekam as [, $opsi]) {
        expect($opsi['connect_timeout'])->toBe(5)->and($opsi['timeout'])->toBe(15);
    }
});

it('tanpa redirect: pengalihan tidak diikuti dan dikembalikan apa adanya', function () {
    $rekam = fmsFakeMerekam([], 302, ['Location' => 'https://lain.example.id/']);

    $hasil = fmsKlien()->kirimPembayaran(fmsBadanUji(), KLIEN_KUNCI);

    expect($rekam)->toHaveCount(1)
        ->and($rekam[0][1]['allow_redirects'])->toBeFalse()
        ->and($hasil->status)->toBe(302)
        ->and($hasil->berhasil())->toBeFalse();
});

it('tanpa retry bawaan: respons 500 hanya satu permintaan', function () {
    $rekam = fmsFakeMerekam(['error' => ['code' => 'INTERNAL']], 500);

    $hasil = fmsKlien()->kirimPembayaran(fmsBadanUji(), KLIEN_KUNCI);

    expect($rekam)->toHaveCount(1)
        ->and($hasil->status)->toBe(500)
        ->and($hasil->berhasil())->toBeFalse();
});

it('nonce dan tanda tangan BARU di setiap percobaan, walau badan dan kunci idempotensi sama', function () {
    $rekam = fmsFakeMerekam();
    $badan = fmsBadanUji();

    fmsKlien()->kirimPembayaran($badan, KLIEN_KUNCI);
    fmsKlien()->kirimPembayaran($badan, KLIEN_KUNCI);
    [$pertama] = $rekam[0];
    [$kedua] = $rekam[1];

    expect($pertama->header('X-FMS-Nonce'))->not->toBe($kedua->header('X-FMS-Nonce'))
        ->and($pertama->header('X-FMS-Signature'))->not->toBe($kedua->header('X-FMS-Signature'))
        ->and($pertama->header('Idempotency-Key'))->toBe($kedua->header('Idempotency-Key'))
        ->and($pertama->body())->toBe($kedua->body());
});

it('rahasia tidak pernah ikut terkirim (URL, header, maupun badan)', function () {
    $rekam = fmsFakeMerekam();

    fmsKlien()->kirimPembayaran(fmsBadanUji(), KLIEN_KUNCI);
    [$r] = $rekam[0];

    expect($r->url().json_encode($r->headers()).$r->body())->not->toContain(FmsFixtures::RAHASIA);
});

it('timeout atau koneksi putus menjadi hasil berstatus 0, bukan exception', function () {
    Http::fake(fn () => throw new ConnectionException('cURL error 28: Operation timed out after 15001 milliseconds'));

    $hasil = fmsKlien()->kirimPembayaran(fmsBadanUji(), KLIEN_KUNCI);

    expect($hasil->status)->toBe(0)
        ->and($hasil->jaringanGagal)->toBeTrue()
        ->and($hasil->berhasil())->toBeFalse()
        ->and($hasil->pesan)->toContain('timed out')
        ->and($hasil->json)->toBeNull()
        ->and($hasil->reason)->toBeNull();
});

it('balasan error: code, reason, pesan, request id, replay, dan HANYA jalur fieldErrors yang disimpan', function () {
    fmsFakeMerekam([
        'error' => [
            'code' => 'VALIDATION',
            'message' => 'Data pesanan tidak sah.',
            'reason' => 'PRICE_MISMATCH',
            'fieldErrors' => ['registration.participant.email' => 'nilai-sensitif-budi@example.com tidak valid'],
        ],
    ], 422, ['X-Request-Id' => 'req_0123456789', 'Retry-After' => '30', 'Idempotent-Replay' => 'true']);

    $hasil = fmsKlien()->kirimPembayaran(fmsBadanUji(), KLIEN_KUNCI);

    expect($hasil->status)->toBe(422)
        ->and($hasil->code)->toBe('VALIDATION')
        ->and($hasil->reason)->toBe('PRICE_MISMATCH')
        ->and($hasil->pesan)->toBe('Data pesanan tidak sah.')
        ->and($hasil->jalurFieldErrors)->toBe(['registration.participant.email'])
        ->and($hasil->requestId)->toBe('req_0123456789')
        ->and($hasil->retryAfter)->toBe(30)
        ->and($hasil->replay)->toBeTrue()
        ->and($hasil->jaringanGagal)->toBeFalse()
        ->and(json_encode([$hasil->pesan, $hasil->jalurFieldErrors, $hasil->code, $hasil->reason]))->not->toContain('nilai-sensitif');
});

it('Retry-After berupa tanggal HTTP diubah menjadi detik, dibatasi satu hari, dan nilai aneh diabaikan', function (string $nilai, ?int $diharapkan) {
    fmsFakeMerekam(['error' => ['code' => 'RATE_LIMITED']], 429, ['Retry-After' => $nilai]);

    expect(fmsKlien()->kirimPembayaran(fmsBadanUji(), KLIEN_KUNCI)->retryAfter)->toBe($diharapkan);
})->with([
    'detik' => ['45', 45],
    'tanggal HTTP 90 detik lagi' => ['Tue, 08 Dec 2026 03:01:30 GMT', 90],
    'tanggal lampau' => ['Tue, 08 Dec 2026 03:00:00 GMT', 0],
    'dibatasi sehari' => ['9999999', 86400],
    'bukan angka maupun tanggal' => ['nanti-saja', null],
]);

it('badan balasan bukan JSON tidak melempar: json null dan tanpa kode', function () {
    Http::fake(['*' => Http::response('<html>Bad Gateway</html>', 502)]);

    $hasil = fmsKlien()->kirimPembayaran(fmsBadanUji(), KLIEN_KUNCI);

    expect($hasil->status)->toBe(502)
        ->and($hasil->json)->toBeNull()
        ->and($hasil->code)->toBeNull()
        ->and($hasil->data())->toBeNull();
});

it('kunci idempotensi yang tidak memenuhi pola FMS ditolak sebelum ada permintaan', function (string $kunci) {
    Http::fake();

    expect(fn () => fmsKlien()->kirimPembayaran(fmsBadanUji(), $kunci))->toThrow(InvalidArgumentException::class);

    Http::assertNothingSent();
})->with([
    'terlalu pendek' => ['pendek'],
    'ada spasi' => ['wp:midtrans: abc'],
    'terlalu panjang' => [str_repeat('a', 129)],
    'karakter terlarang' => ['wp:midtrans:a/b/c/d/e'],
]);

it('orderId yang bukan UUID ditolak sebelum ada permintaan (path ikut ditandatangani)', function (string $orderId) {
    Http::fake();

    expect(fn () => fmsKlien()->status($orderId))->toThrow(InvalidArgumentException::class)
        ->and(fn () => fmsKlien()->pdf($orderId))->toThrow(InvalidArgumentException::class);

    Http::assertNothingSent();
})->with([
    'kosong' => [''],
    'bukan uuid' => ['order-123'],
    'traversal path' => ['../../admin'],
    'uuid dengan sisipan' => [KLIEN_ORDER_ID.'/refunds'],
]);

it('klien tidak mencatat apa pun ke log (badan memuat data pribadi, header memuat tanda tangan)', function () {
    Log::spy();
    fmsFakeMerekam(['error' => ['code' => 'VALIDATION', 'reason' => 'BOOKS_CLOSED']], 409);

    fmsKlien()->kirimPembayaran(fmsBadanUji(), KLIEN_KUNCI);
    fmsKlien()->status(KLIEN_ORDER_ID);

    foreach (['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'] as $tingkat) {
        Log::shouldNotHaveReceived($tingkat);
    }
});

it('dariKonfigurasi memakai origin yang sudah dinormalkan dan batas waktu config', function () {
    FmsFixtures::aktifkan(['base_url' => 'https://Keuangan.Example.ID/', 'timeout' => 9, 'connect_timeout' => 2, 'pdf_timeout' => 21]);
    $rekam = fmsFakeMerekam();

    FmsClient::dariKonfigurasi()->kirimPembayaran(fmsBadanUji(), KLIEN_KUNCI);
    FmsClient::dariKonfigurasi()->pdf(KLIEN_ORDER_ID);

    expect($rekam[0][0]->url())->toStartWith('https://keuangan.example.id/api/integration/v1/')
        ->and($rekam[0][1]['timeout'])->toBe(9)
        ->and($rekam[0][1]['connect_timeout'])->toBe(2)
        ->and($rekam[1][1]['timeout'])->toBe(21);
});

it('dariKonfigurasi melempar FmsTidakDikonfigurasi dengan nama kunci (bukan nilai) bila konfigurasi kurang', function () {
    FmsFixtures::aktifkan(['key_id' => '', 'go_live_date' => '']);

    try {
        FmsClient::dariKonfigurasi();
        $this->fail('Seharusnya melempar FmsTidakDikonfigurasi.');
    } catch (FmsTidakDikonfigurasi $e) {
        expect($e->getMessage())->toContain('FMS_KEY_ID')->toContain('FMS_GO_LIVE_DATE')
            ->not->toContain(FmsFixtures::RAHASIA)
            ->not->toContain('keuangan.example.id');
    }
});

it('container membuat FmsClient dari konfigurasi hanya bila lengkap', function () {
    FmsFixtures::aktifkan();
    expect(app(FmsClient::class))->toBeInstanceOf(FmsClient::class);

    FmsFixtures::aktifkan(['secret' => '']);
    expect(fn () => app(FmsClient::class))->toThrow(FmsTidakDikonfigurasi::class);
});

it('rahasia tidak tercetak oleh var_dump/dd pada objek klien', function () {
    ob_start();
    var_dump(fmsKlien());
    $keluaran = (string) ob_get_clean();

    expect($keluaran)->not->toContain(FmsFixtures::RAHASIA)->toContain(FmsFixtures::KEY_ID);
});

it('klien tidak dibuat dari konfigurasi yang mati: FmsKonfigurasi menjadi penjaga di pemanggil', function () {
    FmsFixtures::aktifkan(['enabled' => false]);

    expect(app(FmsKonfigurasi::class)->aktif())->toBeFalse();
});
