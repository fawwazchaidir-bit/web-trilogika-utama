<?php

use App\Services\Fms\FmsAlasan;
use App\Services\Fms\FmsKeputusan;
use App\Services\Fms\FmsKlasifikasi;
use App\Services\Fms\FmsResponse;
use Tests\Support\FmsKontrak;

/**
 * Tabel klasifikasi respons FMS -> keputusan pengirim, lengkap untuk setiap kode HTTP, code, dan reason di kontrak v1.2
 * (§3 kode respons, §7 katalog error, §17.7 ringkasan tindakan). Kelas yang diuji murni: tanpa database, jam, atau
 * jaringan. Pesan bebas FMS sengaja berisi data pribadi untuk membuktikan ia tidak pernah dipakai.
 */
const KLASIFIKASI_PESAN_BEBAS = 'Pesan bebas untuk budi@example.com Budi Santoso 081234567890';

/**
 * Delapan belas alasan kotak Pengecualian FMS beserta status HTTP-nya (kontrak v1.2 §7: 13 dari v1.0, tiga dari v1.1, dua dari v1.2).
 * Tes "daftar delapan belas alasan di kode sama dengan kontrak v1.2" membandingkannya dengan kutipan kontrak secara programatik.
 */
const KLASIFIKASI_DELAPAN_BELAS = [
    'ACCOUNT_NOT_CONFIGURED' => 409,
    'NUMBERING_NOT_CONFIRMED' => 409,
    'BOOKS_CLOSED' => 409,
    'ACCOUNT_OPENING_DATE' => 409,
    'PRICE_MISMATCH' => 422,
    'REGISTRATION_MISMATCH' => 422,
    'OVERPAYMENT' => 422,
    'EXTERNAL_ID_REUSED' => 422,
    'KIND_MISMATCH' => 422,
    'KIND_NOT_SUPPORTED' => 422,
    'PAID_AT_IN_FUTURE' => 422,
    'INVOICE_CANCELLED' => 409,
    'INVOICE_NUMBER_COLLISION' => 409,
    'PROGRAM_PERIOD_REQUIRED' => 422,
    'PROGRAM_PERIOD_INVALID' => 422,
    'SETTLED_BY_CREDIT_NOTE' => 409,
    'FRAUD_NOT_ACCEPTED' => 422,
    'TAX_PROFILE_MISMATCH' => 422,
];

/**
 * @param  array<string, mixed>|null  $json
 * @param  list<string>  $jalur
 */
function klasResp(int $status, ?string $code = null, ?string $reason = null, ?array $json = null, ?int $retryAfter = null, array $jalur = [], bool $jaringan = false): FmsResponse
{
    return new FmsResponse(
        status: $status,
        json: $json,
        code: $code,
        reason: $reason,
        pesan: KLASIFIKASI_PESAN_BEBAS,
        jalurFieldErrors: $jalur,
        retryAfter: $retryAfter,
        requestId: 'req-uji',
        replay: false,
        jaringanGagal: $jaringan,
        durasiMs: 12,
    );
}

function klasNilai(FmsResponse $respons, ?string $alasanSebelumnya = null): FmsKeputusan
{
    return (new FmsKlasifikasi)->nilai($respons, $alasanSebelumnya);
}

function klasSukses(int $status): FmsResponse
{
    return klasResp($status, json: ['data' => ['invoice' => ['number' => '00457', 'documentType' => 'INVOICE'], 'payment' => []]]);
}

it('200 dan 201 yang membawa invoice adalah SUKSES (sama), termasuk jawaban yang diputar ulang', function (int $status) {
    $keputusan = klasNilai(klasSukses($status));

    expect($keputusan->sukses())->toBeTrue()
        ->and($keputusan->sirkuit)->toBeFalse()
        ->and($keputusan->alasan)->toBeNull();
})->with([200, 201]);

it('200 atau 201 tanpa data invoice (halaman proxy, badan kosong) BUKAN sukses: dicoba lagi paling banyak 3 kali', function (?array $json) {
    $keputusan = klasNilai(klasResp(200, json: $json));

    expect($keputusan->cobaLagi())->toBeTrue()
        ->and($keputusan->alasan)->toBe('RESPONS_TIDAK_DIKENAL')
        ->and($keputusan->batasPercobaan)->toBe(FmsKlasifikasi::BATAS_RESPONS_TIDAK_DIKENAL)
        ->and($keputusan->sirkuit)->toBeFalse();
})->with([
    'tanpa badan JSON' => [null],
    'data kosong' => [['data' => []]],
    'invoice tanpa nomor' => [['data' => ['invoice' => ['number' => '']]]],
    'invoice bukan larik' => [['data' => ['invoice' => 'x']]],
]);

it('tidak ada jawaban (timeout, DNS, TLS) = COBA_LAGI dengan kunci sama dan dihitung sebagai kegagalan koneksi', function () {
    $keputusan = klasNilai(klasResp(0, jaringan: true));

    expect($keputusan->cobaLagi())->toBeTrue()
        ->and($keputusan->alasan)->toBe('JARINGAN')
        ->and($keputusan->koneksiGagal)->toBeTrue()
        ->and($keputusan->hitungPercobaan)->toBeTrue()
        ->and($keputusan->sirkuit)->toBeFalse();
});

it('401 dan 403 (HMAC, jam, nonce, IP, scope) membuka sirkuit tanpa menghabiskan percobaan, alasan = kode FMS', function (int $status, string $code) {
    $keputusan = klasNilai(klasResp($status, $code));

    expect($keputusan->cobaLagi())->toBeTrue()
        ->and($keputusan->sirkuit)->toBeTrue()
        ->and($keputusan->hitungPercobaan)->toBeFalse()
        ->and($keputusan->alasan)->toBe($code);
})->with([
    '401 AUTH_FAILED' => [401, 'AUTH_FAILED'],
    '401 TIMESTAMP_SKEW' => [401, 'TIMESTAMP_SKEW'],
    '401 NONCE_REPLAYED' => [401, 'NONCE_REPLAYED'],
    '403 FORBIDDEN' => [403, 'FORBIDDEN'],
    '403 FORBIDDEN_IP' => [403, 'FORBIDDEN_IP'],
]);

it('401/403 tanpa kode tetap membuka sirkuit dengan alasan AUTH_FAILED', function () {
    $keputusan = klasNilai(klasResp(401));

    expect($keputusan->sirkuit)->toBeTrue()->and($keputusan->alasan)->toBe('AUTH_FAILED');
});

it('429 membuka sirkuit dan meneruskan Retry-After', function () {
    $keputusan = klasNilai(klasResp(429, 'RATE_LIMITED', retryAfter: 90));

    expect($keputusan->sirkuit)->toBeTrue()
        ->and($keputusan->hitungPercobaan)->toBeFalse()
        ->and($keputusan->alasan)->toBe('RATE_LIMITED')
        ->and($keputusan->retryAfterDetik)->toBe(90);
});

it('503 (mis. INTEGRATION_DISABLED) membuka sirkuit; 5xx lain hanya dicoba lagi dengan backoff tanpa sirkuit', function () {
    $tutup = klasNilai(klasResp(503, 'INTEGRATION_DISABLED'));
    expect($tutup->sirkuit)->toBeTrue()->and($tutup->alasan)->toBe('INTEGRATION_DISABLED');

    foreach ([500, 502, 504, 599] as $status) {
        $biasa = klasNilai(klasResp($status, 'INTERNAL'));
        expect($biasa->cobaLagi())->toBeTrue()
            ->and($biasa->sirkuit)->toBeFalse()
            ->and($biasa->hitungPercobaan)->toBeTrue()
            ->and($biasa->alasan)->toBe('HTTP_'.$status);
    }
});

it('408 dan 425 diperlakukan sebagai gangguan sementara', function (int $status) {
    $keputusan = klasNilai(klasResp($status));

    expect($keputusan->cobaLagi())->toBeTrue()->and($keputusan->sirkuit)->toBeFalse();
})->with([408, 425]);

it('409 IDEMPOTENCY_IN_PROGRESS (sebagai reason atau sebagai code) = coba lagi dengan kunci sama dan Retry-After', function (?string $code, ?string $reason) {
    $keputusan = klasNilai(klasResp(409, $code, $reason, retryAfter: 2));

    expect($keputusan->cobaLagi())->toBeTrue()
        ->and($keputusan->alasan)->toBe('IDEMPOTENCY_IN_PROGRESS')
        ->and($keputusan->retryAfterDetik)->toBe(2)
        ->and($keputusan->sirkuit)->toBeFalse();
})->with([
    'reason pada code CONFLICT (kontrak §7)' => ['CONFLICT', 'IDEMPOTENCY_IN_PROGRESS'],
    'code saja (lapisan mesin machine-route)' => ['IDEMPOTENCY_IN_PROGRESS', null],
]);

it('409 CONCURRENT_DUPLICATE: sekali pindah ke kunci baru, setelah itu hanya coba lagi biasa', function () {
    $pertama = klasNilai(klasResp(409, 'CONFLICT', 'CONCURRENT_DUPLICATE'));

    expect($pertama->kunciBaru())->toBeTrue()
        ->and($pertama->alasan)->toBe('CONCURRENT_DUPLICATE')
        ->and($pertama->hitungPercobaan)->toBeFalse()
        ->and($pertama->jedaTetapDetik)->toBe(FmsKlasifikasi::JEDA_KUNCI_BARU_DETIK);

    $kedua = klasNilai(klasResp(409, 'CONFLICT', 'CONCURRENT_DUPLICATE'), 'CONCURRENT_DUPLICATE');

    expect($kedua->cobaLagi())->toBeTrue()->and($kedua->kunciBaru())->toBeFalse()->and($kedua->sirkuit)->toBeFalse();
});

it('setiap dari 18 alasan Pengecualian FMS = PERLU_ADMIN dengan alasan itu (status sesuai kontrak)', function (string $reason, int $status) {
    $keputusan = klasNilai(klasResp($status, $status === 409 ? 'CONFLICT' : 'VALIDATION', $reason));

    expect($keputusan->perluAdmin())->toBeTrue()
        ->and($keputusan->alasan)->toBe($reason)
        ->and($keputusan->pesan)->toBe(FmsAlasan::pesan($reason))
        ->and($keputusan->sirkuit)->toBeFalse();
})->with(array_map(fn (string $r, int $s) => [$r, $s], array_keys(KLASIFIKASI_DELAPAN_BELAS), KLASIFIKASI_DELAPAN_BELAS));

it('alasan Pengecualian tetap PERLU_ADMIN walau status 409/422 tertukar (kontrak dapat bergeser antar versi)', function (string $reason) {
    foreach ([409, 422] as $status) {
        expect(klasNilai(klasResp($status, 'CONFLICT', $reason))->perluAdmin())->toBeTrue();
    }
})->with(array_keys(KLASIFIKASI_DELAPAN_BELAS));

it('daftar delapan belas alasan di kode sama dengan kontrak v1.2 §7 (dibaca programatik dari kutipan kontrak)', function () {
    $kontrak = FmsKontrak::daftarReasonKotak();

    expect(FmsKontrak::jumlahReasonVersiTerbaru())->toBe(18)
        ->and($kontrak)->toHaveCount(18)
        ->and(FmsAlasan::PENGECUALIAN_FMS)->toHaveCount(18)
        ->and(FmsAlasan::PENGECUALIAN_FMS)->toEqualCanonicalizing($kontrak)
        ->and(array_keys(KLASIFIKASI_DELAPAN_BELAS))->toEqualCanonicalizing($kontrak)
        // Tabel kontrak: status HTTP tiap alasan dan kolom "Pengecualian" = ya untuk tepat kedelapan belas alasan itu.
        ->and(KLASIFIKASI_DELAPAN_BELAS)->toEqual(FmsKontrak::statusReasonKotak());

    $masukKotak = array_keys(array_filter(FmsKontrak::tabelPerReason(), fn (array $baris) => $baris['pengecualian'] === 'ya'));

    expect($masukKotak)->toEqualCanonicalizing($kontrak);
});

it('FRAUD_NOT_ACCEPTED dan TAX_PROFILE_MISMATCH (v1.2) adalah 422 VALIDATION yang permanen: NEEDS_ADMIN, tanpa coba lagi, tanpa sirkuit', function (string $reason) {
    $keputusan = klasNilai(klasResp(422, 'VALIDATION', $reason, jalur: ['payment.midtrans.fraudStatus']));

    expect($keputusan->perluAdmin())->toBeTrue()
        ->and($keputusan->cobaLagi())->toBeFalse()
        ->and($keputusan->kunciBaru())->toBeFalse()
        ->and($keputusan->abaikan())->toBeFalse()
        ->and($keputusan->sirkuit)->toBeFalse()
        ->and($keputusan->alasan)->toBe($reason)
        // Pesan berasal dari katalog (bukan teks bebas FMS yang berisi data pribadi) dan tidak memuat path field.
        ->and($keputusan->pesan)->toBe(FmsAlasan::pesan($reason))
        ->and($keputusan->pesan)->not->toContain('budi@example.com')->not->toContain('payment.midtrans');

    // Sifat di kontrak §7 untuk kedua alasan: permanen, masuk Pengecualian.
    expect(FmsKontrak::tabelPerReason()[$reason]['pengecualian'])->toBe('ya')
        ->and(FmsKontrak::tabelPerReason()[$reason]['sifat'])->toContain('Permanen');
})->with(['FRAUD_NOT_ACCEPTED', 'TAX_PROFILE_MISMATCH']);

it('422 BEFORE_GO_LIVE = ABAIKAN (IGNORED), bukan masalah admin', function () {
    $keputusan = klasNilai(klasResp(422, 'VALIDATION', 'BEFORE_GO_LIVE'));

    expect($keputusan->abaikan())->toBeTrue()->and($keputusan->alasan)->toBe('BEFORE_GO_LIVE');
});

it('422 VALIDATION tanpa reason = bug klien: PERLU_ADMIN, pesan memuat hanya PATH fieldErrors (bukan nilainya)', function () {
    $keputusan = klasNilai(klasResp(422, 'VALIDATION', null, jalur: ['registration.participant.email', 'payment.paidAt', 'a b<script>']));

    expect($keputusan->perluAdmin())->toBeTrue()
        ->and($keputusan->alasan)->toBe('VALIDATION')
        ->and($keputusan->pesan)->toContain('registration.participant.email')->toContain('payment.paidAt')
        ->and($keputusan->pesan)->not->toContain('<script>')->not->toContain(' b<')
        ->and($keputusan->pesan)->not->toContain('budi@example.com');
});

it('422 tanpa code dan tanpa reason diperlakukan seperti VALIDATION', function () {
    expect(klasNilai(klasResp(422))->alasan)->toBe('VALIDATION');
});

it('422 IDEMPOTENCY_KEY_REUSED = PERLU_ADMIN (bug klien)', function () {
    $keputusan = klasNilai(klasResp(422, 'IDEMPOTENCY_KEY_REUSED'));

    expect($keputusan->perluAdmin())->toBeTrue()->and($keputusan->alasan)->toBe('IDEMPOTENCY_KEY_REUSED');
});

it('400 (format, kunci idempotensi) dan 413 = PERLU_ADMIN tanpa retry', function (int $status, ?string $code, string $alasan) {
    $keputusan = klasNilai(klasResp($status, $code));

    expect($keputusan->perluAdmin())->toBeTrue()->and($keputusan->alasan)->toBe($alasan)->and($keputusan->sirkuit)->toBeFalse();
})->with([
    '400 BAD_REQUEST' => [400, 'BAD_REQUEST', 'BAD_REQUEST'],
    '400 IDEMPOTENCY_KEY_INVALID' => [400, 'IDEMPOTENCY_KEY_INVALID', 'IDEMPOTENCY_KEY_INVALID'],
    '400 IDEMPOTENCY_KEY_REQUIRED' => [400, 'IDEMPOTENCY_KEY_REQUIRED', 'IDEMPOTENCY_KEY_REQUIRED'],
    '400 kode asing' => [400, 'SESUATU_BARU', 'BAD_REQUEST'],
    '413 PAYLOAD_TOO_LARGE' => [413, 'PAYLOAD_TOO_LARGE', 'PAYLOAD_TOO_LARGE'],
]);

it('409 INVOICE_NOT_ISSUED dan CLIENT_INACTIVE = PERLU_ADMIN (laporkan ke tim FMS)', function (string $reason) {
    $keputusan = klasNilai(klasResp(409, 'CONFLICT', $reason));

    expect($keputusan->perluAdmin())->toBeTrue()->and($keputusan->alasan)->toBe($reason);
})->with(['INVOICE_NOT_ISSUED', 'CLIENT_INACTIVE']);

it('reason baru yang belum dikenal web pada 4xx = penolakan permanen (PERLU_ADMIN), kodenya ditampilkan apa adanya', function (int $status) {
    $keputusan = klasNilai(klasResp($status, 'CONFLICT', 'ALASAN_BARU_V2'));

    expect($keputusan->perluAdmin())->toBeTrue()
        ->and($keputusan->alasan)->toBe('ALASAN_BARU_V2')
        ->and($keputusan->pesan)->toContain('ALASAN_BARU_V2')->toContain('belum dikenal');
})->with([409, 422]);

it('URL atau konfigurasi salah (3xx tanpa redirect, 404, 405 pada POST) membuka sirkuit, bukan membakar percobaan tiap baris', function (int $status) {
    $keputusan = klasNilai(klasResp($status));

    expect($keputusan->cobaLagi())->toBeTrue()
        ->and($keputusan->sirkuit)->toBeTrue()
        ->and($keputusan->hitungPercobaan)->toBeFalse()
        ->and($keputusan->alasan)->toBe('KONFIGURASI_URL');
})->with([301, 302, 307, 404, 405]);

it('status asing tanpa reason (mis. 418) dicoba lagi paling banyak 3 kali lalu menunggu admin', function () {
    $keputusan = klasNilai(klasResp(418));

    expect($keputusan->cobaLagi())->toBeTrue()
        ->and($keputusan->alasan)->toBe('RESPONS_TIDAK_DIKENAL')
        ->and($keputusan->batasPercobaan)->toBe(3)
        ->and($keputusan->sirkuit)->toBeFalse();
});

it('pesan keputusan tidak pernah memuat teks bebas FMS, apa pun responsnya', function () {
    $respons = [
        klasResp(401, 'AUTH_FAILED'), klasResp(403, 'FORBIDDEN_IP'), klasResp(429, 'RATE_LIMITED'), klasResp(503, 'INTEGRATION_DISABLED'),
        klasResp(500), klasResp(409, 'CONFLICT', 'IDEMPOTENCY_IN_PROGRESS'), klasResp(409, 'CONFLICT', 'CONCURRENT_DUPLICATE'),
        klasResp(422, 'VALIDATION', 'PRICE_MISMATCH'), klasResp(422, 'VALIDATION', 'BEFORE_GO_LIVE'), klasResp(422, 'VALIDATION', null, jalur: ['a.b']),
        klasResp(400, 'BAD_REQUEST'), klasResp(413), klasResp(404), klasResp(418), klasResp(422, 'CONFLICT', 'REASON_BARU'), klasResp(0, jaringan: true),
        klasSukses(201), klasResp(200),
    ];

    foreach ($respons as $r) {
        $keputusan = klasNilai($r);
        $teks = (string) $keputusan->pesan.(string) $keputusan->alasan;

        expect($teks)->not->toContain('budi@example.com')->not->toContain('Budi Santoso')->not->toContain('081234567890');
    }
});

it('alasan dari FMS yang bukan kode sah (spasi, huruf kecil bebas, terlalu panjang) tidak pernah menjadi alasan tersimpan', function () {
    $keputusan = klasNilai(klasResp(422, 'VALIDATION', 'pesan bebas dengan spasi dan data budi@example.com'));

    // reason tidak sah dibuang; yang tersisa code VALIDATION -> diperlakukan sebagai VALIDATION tanpa reason.
    expect($keputusan->alasan)->toBe('VALIDATION')
        ->and(FmsAlasan::bersihkanKode(str_repeat('A', 61)))->toBeNull()
        ->and(FmsAlasan::bersihkanKode('abc_def'))->toBe('ABC_DEF')
        ->and(FmsAlasan::bersihkanKode('a b'))->toBeNull()
        ->and(FmsAlasan::bersihkanKode(null))->toBeNull()
        ->and(FmsAlasan::bersihkanKode(123))->toBeNull();
});
