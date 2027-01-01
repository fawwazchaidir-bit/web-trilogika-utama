<?php

use App\Services\Fms\FmsSigner;

/**
 * Penanda tangan FMS1-HMAC-SHA256. Vektor emas di bawah TETAP dan diverifikasi silang pada saat dikunci terhadap:
 *  - kode FMS pada commit kontrak (src/lib/integration/signing.ts) dan tes FMS (tests/unit/integration-signing.test.ts),
 *  - implementasi ulang algoritmanya di Node, dan
 *  - `openssl dgst -sha256 -hmac` atas string kanonik yang sama.
 * Jangan mengubah nilainya tanpa mengubah kontrak: satu byte berbeda = AUTH_FAILED di produksi.
 */
const SIGNER_RAHASIA = 'fmss_test-secret';

const SIGNER_NONCE = 'abcdefghijklmnop0123456789';

const SIGNER_BADAN = '{"nama":"Budi","jumlah":150000}';

const SIGNER_KANONIK = "FMS1-HMAC-SHA256\nPOST\n/api/integration/v1/demo\na=%C3%A9%20%21&a=1&b=2\n1790000000\nabcdefghijklmnop0123456789\ndd4f747734879562489488dc4a73adb1316fa50a188b0a14972434fb77093f86";

const SIGNER_TANDA_TANGAN = 'a70c7bfcd6ecd57efd951934949329c4b5e1c770411ddb127afe47ac2be06501';

const SIGNER_TANDA_TANGAN_GET_KOSONG = 'f79de4ee547a404e113d4bb44dca757d1c4bdce77402479013c8f7abfa02425c';

const SIGNER_SHA256_KOSONG = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';

it('vektor emas 1: string kanonik dan tanda tangan POST dengan query berulang dan karakter khusus', function () {
    $query = ['b' => '2', 'a' => ['1', 'é !']];

    expect(FmsSigner::stringKanonik('post', '/api/integration/v1/demo', $query, 1790000000, SIGNER_NONCE, SIGNER_BADAN))->toBe(SIGNER_KANONIK)
        ->and(FmsSigner::tandaTangan(SIGNER_RAHASIA, 'post', '/api/integration/v1/demo', $query, 1790000000, SIGNER_NONCE, SIGNER_BADAN))->toBe(SIGNER_TANDA_TANGAN)
        ->and(hash_hmac('sha256', SIGNER_KANONIK, SIGNER_RAHASIA))->toBe(SIGNER_TANDA_TANGAN);
});

it('vektor emas 1 dari string query mentah (arti URLSearchParams: persen didekode, spasi literal tetap)', function () {
    // String yang sama persis dengan yang dipakai tes FMS: "b=2&a=1&a=%C3%A9 !".
    expect(FmsSigner::queryKanonikDariString('b=2&a=1&a=%C3%A9 !'))->toBe('a=%C3%A9%20%21&a=1&b=2')
        ->and(FmsSigner::queryKanonikDariString('?b=2&a=1&a=%C3%A9%20%21'))->toBe('a=%C3%A9%20%21&a=1&b=2')
        ->and(FmsSigner::tandaTangan(SIGNER_RAHASIA, 'POST', '/api/integration/v1/demo', 'b=2&a=1&a=%C3%A9 !', '1790000000', SIGNER_NONCE, SIGNER_BADAN))
        ->toBe(SIGNER_TANDA_TANGAN);
});

it('vektor emas 2: GET dengan badan kosong dan query kosong (baris query tetap ada, kosong)', function () {
    expect(hash('sha256', ''))->toBe(SIGNER_SHA256_KOSONG)
        ->and(FmsSigner::stringKanonik('GET', '/api/integration/v1/ping', [], 1790000000, SIGNER_NONCE))
        ->toBe("FMS1-HMAC-SHA256\nGET\n/api/integration/v1/ping\n\n1790000000\nabcdefghijklmnop0123456789\n".SIGNER_SHA256_KOSONG)
        ->and(FmsSigner::tandaTangan(SIGNER_RAHASIA, 'GET', '/api/integration/v1/ping', [], 1790000000, SIGNER_NONCE))
        ->toBe(SIGNER_TANDA_TANGAN_GET_KOSONG);
});

it('vektor emas 2 dihitung ulang dari string kanonik tanpa memakai kelas (HMAC-SHA256 langsung)', function () {
    $kanonik = implode("\n", ['FMS1-HMAC-SHA256', 'GET', '/api/integration/v1/ping', '', '1790000000', SIGNER_NONCE, hash('sha256', '')]);

    expect(hash_hmac('sha256', $kanonik, SIGNER_RAHASIA))->toBe(SIGNER_TANDA_TANGAN_GET_KOSONG);
});

it('query numerik berbeda panjang diurut menurut BYTE (a=10 sebelum a=9), bukan menurut angka', function () {
    // Sisi FMS membandingkan teks ("10" < "9"). Operator <=> PHP membandingkan string numerik sebagai angka dan akan
    // menghasilkan a=9&a=10: itulah perangkap pada contoh klien FMS.
    expect(FmsSigner::queryKanonik(['a' => ['9', '10']]))->toBe('a=10&a=9')
        ->and(FmsSigner::queryKanonik(['a' => ['10', '9']]))->toBe('a=10&a=9')
        ->and(FmsSigner::queryKanonikDariString('a=10&a=9'))->toBe('a=10&a=9')
        ->and(FmsSigner::queryKanonikDariString('a=9&a=10'))->toBe('a=10&a=9')
        ->and(['a', '10'] <=> ['a', '9'])->toBe(1);
});

it('nama kunci numerik juga diurut menurut byte, dan nilai diurut setelah nama', function () {
    expect(FmsSigner::queryKanonik([9 => 'x', 10 => 'y']))->toBe('10=y&9=x')
        ->and(FmsSigner::queryKanonik(['b' => '1', 'a' => '2', 'a2' => '0']))->toBe('a=2&a2=0&b=1')
        ->and(FmsSigner::queryKanonik(['a' => ['b', 'a', 'B']]))->toBe('a=B&a=a&a=b');
});

it('pengodean persen RFC 3986: huruf besar, spasi %20, !\'()* ikut dikodekan, ~ tidak', function () {
    expect(FmsSigner::queryKanonik(['q' => 'a b']))->toBe('q=a%20b')
        ->and(FmsSigner::queryKanonik(['q' => "!'()*"]))->toBe('q=%21%27%28%29%2A')
        ->and(FmsSigner::queryKanonik(['q' => '~-_.']))->toBe('q=~-_.')
        ->and(FmsSigner::queryKanonik(['q' => 'é']))->toBe('q=%C3%A9')
        ->and(FmsSigner::queryKanonik(['nama lain' => 'a&b=c']))->toBe('nama%20lain=a%26b%3Dc')
        ->and(FmsSigner::queryKanonik(['x' => '']))->toBe('x=')
        ->and(FmsSigner::queryKanonik(['x' => null]))->toBe('x=')
        ->and(FmsSigner::queryKanonik([]))->toBe('');
});

it('string query mentah: "+" berarti spasi, pasangan tanpa "=" bernilai kosong, "?" di depan dan "&" kosong diabaikan', function () {
    expect(FmsSigner::queryKanonikDariString('q=a+b'))->toBe('q=a%20b')
        ->and(FmsSigner::queryKanonikDariString('x'))->toBe('x=')
        ->and(FmsSigner::queryKanonikDariString('x='))->toBe('x=')
        ->and(FmsSigner::queryKanonikDariString('q=!\'()*'))->toBe('q=%21%27%28%29%2A')
        ->and(FmsSigner::queryKanonikDariString('?a=1&&b=2&'))->toBe('a=1&b=2')
        ->and(FmsSigner::queryKanonikDariString('q=a=b'))->toBe('q=a%3Db')
        ->and(FmsSigner::queryKanonikDariString(''))->toBe('')
        ->and(FmsSigner::queryKanonikDariString('?'))->toBe('');
});

it('urutan parameter dari pengirim tidak memengaruhi tanda tangan', function () {
    $n = str_repeat('n', 16);

    expect(FmsSigner::tandaTangan('s', 'GET', '/p', 'a=1&b=2', 1, $n))
        ->toBe(FmsSigner::tandaTangan('s', 'GET', '/p', 'b=2&a=1', 1, $n))
        ->and(FmsSigner::tandaTangan('s', 'GET', '/p', ['a' => '1', 'b' => '2'], 1, $n))
        ->toBe(FmsSigner::tandaTangan('s', 'GET', '/p', ['b' => '2', 'a' => '1'], 1, $n));
});

it('setiap bagian permintaan terikat pada tanda tangan', function (array $ubah) {
    $dasar = [
        'rahasia' => 's3cret', 'method' => 'POST', 'path' => '/api/integration/v1/x', 'query' => ['a' => '1'],
        'timestamp' => 1790000000, 'nonce' => 'abcdefghijklmnop', 'badan' => '{"a":1}',
    ];
    $hitung = fn (array $p) => FmsSigner::tandaTangan($p['rahasia'], $p['method'], $p['path'], $p['query'], $p['timestamp'], $p['nonce'], $p['badan']);

    expect($hitung($ubah + $dasar))->not->toBe($hitung($dasar));
})->with([
    'rahasia' => [['rahasia' => 'lain']],
    'metode' => [['method' => 'PUT']],
    'path' => [['path' => '/api/integration/v1/y']],
    'query' => [['query' => ['a' => '2']]],
    'timestamp' => [['timestamp' => 1790000001]],
    'nonce' => [['nonce' => 'abcdefghijklmnoq']],
    'badan (satu byte)' => [['badan' => '{"a":2}']],
    'badan (spasi di akhir)' => [['badan' => '{"a":1} ']],
]);

it('metode tidak peka huruf besar/kecil, tetapi path peka', function () {
    expect(FmsSigner::tandaTangan('s', 'post', '/p', [], 1, str_repeat('n', 16), 'x'))
        ->toBe(FmsSigner::tandaTangan('s', 'POST', '/p', [], 1, str_repeat('n', 16), 'x'))
        ->and(FmsSigner::tandaTangan('s', 'POST', '/P', [], 1, str_repeat('n', 16), 'x'))
        ->not->toBe(FmsSigner::tandaTangan('s', 'POST', '/p', [], 1, str_repeat('n', 16), 'x'));
});

it('tidak ada tabrakan antar-bidang: menggeser batas path/query dan nonce/timestamp mengubah tanda tangan', function () {
    $n = str_repeat('n', 16);

    expect(FmsSigner::tandaTangan('s', 'GET', '/a', ['b' => '1'], 1, $n))
        ->not->toBe(FmsSigner::tandaTangan('s', 'GET', '/a?b=1', [], 1, $n))
        ->and(FmsSigner::tandaTangan('s', 'GET', '/a', [], 1, '1'.$n))
        ->not->toBe(FmsSigner::tandaTangan('s', 'GET', '/a', [], '', $n.'1'));
});

it('timestamp sebagai angka atau string menghasilkan tanda tangan yang sama', function () {
    expect(FmsSigner::tandaTangan('s', 'GET', '/p', [], 1790000000, SIGNER_NONCE))
        ->toBe(FmsSigner::tandaTangan('s', 'GET', '/p', [], '1790000000', SIGNER_NONCE));
});

it('rahasia kosong ditolak: tanda tangan dengan kunci kosong tidak boleh pernah keluar', function () {
    expect(fn () => FmsSigner::tandaTangan('', 'GET', '/p', [], 1, SIGNER_NONCE))->toThrow(InvalidArgumentException::class);
});

it('tanda tangan berupa 64 heksa huruf kecil dan dibandingkan waktu-konstan tanpa melempar pada format salah', function () {
    $a = str_repeat('a', 64);

    expect(SIGNER_TANDA_TANGAN)->toMatch(FmsSigner::POLA_TANDA_TANGAN)
        ->and(FmsSigner::samaDenganAman($a, $a))->toBeTrue()
        ->and(FmsSigner::samaDenganAman($a, str_repeat('b', 64)))->toBeFalse()
        ->and(FmsSigner::samaDenganAman($a, str_repeat('a', 63)))->toBeFalse()
        ->and(FmsSigner::samaDenganAman($a, str_repeat('z', 64)))->toBeFalse()
        ->and(FmsSigner::samaDenganAman(strtoupper($a), strtoupper($a)))->toBeFalse()
        ->and(FmsSigner::samaDenganAman('', ''))->toBeFalse();
});

it('pola nonce dan kunci idempotensi sama dengan sisi FMS', function () {
    expect(str_repeat('a', 16))->toMatch(FmsSigner::POLA_NONCE)
        ->and(bin2hex(random_bytes(16)))->toMatch(FmsSigner::POLA_NONCE)
        ->and(str_repeat('a', 15))->not->toMatch(FmsSigner::POLA_NONCE)
        ->and(str_repeat('a', 65))->not->toMatch(FmsSigner::POLA_NONCE)
        ->and('abc def ghijklmnop')->not->toMatch(FmsSigner::POLA_NONCE)
        ->and('wp:midtrans:9b1f2c1e-3a45-4c0e-9d3b-0f6a7e1b2c3d')->toMatch(FmsSigner::POLA_IDEMPOTENCY_KEY)
        ->and('wp:midtrans:9b1f2c1e-3a45-4c0e-9d3b-0f6a7e1b2c3d:r2')->toMatch(FmsSigner::POLA_IDEMPOTENCY_KEY)
        ->and('pendek')->not->toMatch(FmsSigner::POLA_IDEMPOTENCY_KEY)
        ->and('a b c d e f g h')->not->toMatch(FmsSigner::POLA_IDEMPOTENCY_KEY)
        ->and(str_repeat('a', 129))->not->toMatch(FmsSigner::POLA_IDEMPOTENCY_KEY);
});
