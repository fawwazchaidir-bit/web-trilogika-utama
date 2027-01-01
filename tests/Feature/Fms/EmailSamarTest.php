<?php

use App\Support\EmailSamar;

/**
 * Penyamaran email untuk Log Aktivitas (keputusan pemilik R-3, pola sama dengan NikSamar). Pembantunya murni (tanpa
 * database, jaringan, atau waktu), jadi yang dijaga di sini hanya bentuk keluarannya: huruf pertama bagian lokal + "***" +
 * "@" + domain apa adanya, "-" untuk masukan yang bukan alamat email yang wajar, tidak pernah melempar, dan tidak pernah
 * membocorkan bagian lokal selain huruf pertama. Pemakaiannya di aksi admin FMS dijaga FmsPerbaikiEmailTest dan
 * FmsEmailTidakBocorTest.
 */
dataset('email yang disamarkan', [
    'email normal' => ['budi.santoso@gmail.com', 'b***@gmail.com'],
    'subdomain tetap utuh' => ['budi@mail.kantor.co.id', 'b***@mail.kantor.co.id'],
    'subdomain bertingkat dan strip' => ['budi@mail.sub-domain.example.co.id', 'b***@mail.sub-domain.example.co.id'],
    'satu huruf' => ['a@x.id', 'a***@x.id'],
    'bagian lokal dua huruf: bentuk sama, tidak tampak lebih pendek' => ['ab@contoh.com', 'a***@contoh.com'],
    'plus-addressing: tag sesudah plus ikut hilang' => ['budi+promo@example.com', 'b***@example.com'],
    'huruf besar: huruf pertama dan domain apa adanya' => ['Budi.Santoso@Example.COM', 'B***@Example.COM'],
    'angka di depan bagian lokal' => ['08123456789@example.com', '0***@example.com'],
    'tanda baca di depan bagian lokal' => ['_budi@example.com', '_***@example.com'],
    'apostrof di bagian lokal' => ["o'brien@example.com", 'o***@example.com'],
    'huruf beraksen' => ['émile@example.com', 'é***@example.com'],
    'aksara non-Latin dan domain IDN' => ['山田太郎@例え.jp', '山***@例え.jp'],
    'domain punycode' => ['budi@xn--80ak6aa92e.com', 'b***@xn--80ak6aa92e.com'],
    'spasi di pinggir dibuang' => ["  budi@example.com \n", 'b***@example.com'],
    'bagian lokal sepanjang batas 64 karakter' => [str_repeat('x', 64).'@example.com', 'x***@example.com'],
]);

dataset('email yang tidak dapat disamarkan', [
    'null' => [null],
    'kosong' => [''],
    'hanya spasi' => ["  \t\n"],
    'tanpa at' => ['bukan-email'],
    'tanpa at tetapi berbentuk domain' => ['budi.example.com'],
    'bagian lokal kosong' => ['@example.com'],
    'bagian lokal kosong setelah dirapikan' => ['   @example.com'],
    'domain kosong' => ['budi@'],
    'domain hanya spasi' => ['budi@   '],
    'hanya at' => ['@'],
    'banyak at' => ['a@b@example.com'],
    'bagian lokal bertanda kutip memuat at' => ['"budi@kantor"@example.com'],
    'spasi di bagian lokal' => ['budi santoso@example.com'],
    'spasi di domain' => ['budi@exa mple.com'],
    'isian bebas yang kebetulan memuat at' => ['Budi Santoso 0812 @ gmail'],
    'domain tanpa titik' => ['budi@localhost'],
    'domain tanpa akhiran' => ['budi@gmail'],
    'domain berakhiran satu huruf' => ['budi@example.c'],
    'domain berakhiran angka' => ['budi@example.123'],
    'domain diawali strip' => ['budi@-example.com'],
    'domain diawali titik' => ['budi@.example.com'],
    'domain berakhiran titik' => ['budi@example.com.'],
    'domain titik berurutan' => ['budi@example..com'],
    'domain memuat garis miring' => ['budi@example.com/path'],
    'domain berupa IP dalam kurung' => ['budi@[192.168.0.1]'],
    'dibungkus tanda kurung sudut' => ['<budi@example.com>'],
    'byte UTF-8 rusak di bagian lokal' => ["\xC3\x28budi@example.com"],
    'byte UTF-8 rusak di domain' => ["budi@exa\xFFmple.com"],
    'byte NUL di bagian lokal' => ["bu\0di@example.com"],
    'karakter pertama spasi tanpa lebar' => ["\u{200B}budi@example.com"],
    'karakter pertama spasi keras' => ["\u{00A0}budi@example.com"],
    'karakter pertama kontrol' => ["\x01budi@example.com"],
    'bagian lokal 65 karakter' => [str_repeat('x', 65).'@example.com'],
    'label domain 64 karakter' => ['budi@'.str_repeat('a', 64).'.com'],
    'seluruh alamat lebih dari 254 karakter' => [str_repeat('x', 60).'@'.str_repeat('a.', 100).'com'],
]);

it('menyamarkan alamat yang sah: huruf pertama bagian lokal, tiga bintang tetap, domain apa adanya', function (string $masukan, string $harapan) {
    expect(EmailSamar::samarkan($masukan))->toBe($harapan);
})->with('email yang disamarkan');

it('masukan kosong atau yang bukan alamat email yang wajar menjadi tanda strip', function (?string $masukan) {
    expect(EmailSamar::samarkan($masukan))->toBe('-');
})->with('email yang tidak dapat disamarkan');

it('tidak pernah membocorkan bagian lokal selain huruf pertama', function (string $masukan, string $sisa) {
    $hasil = EmailSamar::samarkan($masukan);

    expect($hasil)->toStartWith(mb_substr($masukan, 0, 1).'***@')
        ->and($hasil)->not->toContain($sisa)
        ->and(mb_strlen(explode('@', $hasil)[0]))->toBe(4);
})->with([
    'nama lengkap' => ['budi.santoso@example.com', 'udi'],
    'dengan angka' => ['budi1987@example.com', '1987'],
    'dengan tag plus' => ['budi+promo-desember@example.com', 'promo'],
    'aksara non-Latin' => ['山田太郎@example.jp', '田太郎'],
]);

it('penyamaran dua kali menghasilkan nilai yang sama (stabil bila log dibaca lalu disamarkan lagi)', function () {
    $sekali = EmailSamar::samarkan('Budi.Santoso@Example.COM');

    expect($sekali)->toBe('B***@Example.COM')
        ->and(EmailSamar::samarkan($sekali))->toBe($sekali)
        ->and(EmailSamar::samarkan('-'))->toBe('-');
});

it('tidak pernah melempar: ribuan byte acak (termasuk UTF-8 rusak dan at) selalu menjadi teks UTF-8 sah berbentuk aman', function () {
    mt_srand(20261222);
    $menyimpang = [];

    for ($i = 0; $i < 2000; $i++) {
        $panjang = mt_rand(0, 40);
        $masukan = '';

        for ($j = 0; $j < $panjang; $j++) {
            // Sebagian besar byte acak, dengan at dan titik disisipkan lebih sering supaya cabang pemisah ikut teruji.
            $masukan .= match (mt_rand(0, 5)) {
                0 => '@',
                1 => '.',
                default => chr(mt_rand(0, 255)),
            };
        }

        $hasil = EmailSamar::samarkan($masukan);
        $aman = mb_check_encoding($hasil, 'UTF-8') && ($hasil === '-' || preg_match('/^.\*\*\*@[^@\s]+$/us', $hasil) === 1);

        if (! $aman) {
            $menyimpang[] = bin2hex($masukan);
        }
    }

    expect($menyimpang)->toBe([]);
});

it('alamat sah yang diacak bagian lokalnya selalu menyisakan hanya huruf pertama', function () {
    mt_srand(20261222);
    $huruf = 'abcdefghijklmnopqrstuvwxyz0123456789._+-';

    for ($i = 0; $i < 300; $i++) {
        $lokal = substr($huruf, mt_rand(0, 25), 1).substr(str_shuffle($huruf), 0, mt_rand(4, 30));
        $email = $lokal.'@contoh-peserta.test';
        $hasil = EmailSamar::samarkan($email);

        expect($hasil)->toBe($lokal[0].'***@contoh-peserta.test');
    }
});

it('samarkanDalamTeks menyamarkan setiap alamat di teks bebas dan membiarkan sisanya', function (string $teks, string $harapan) {
    expect(EmailSamar::samarkanDalamTeks($teks))->toBe($harapan);
})->with([
    'tanpa alamat tidak berubah' => ['Finance sudah mencatat manual di FMS', 'Finance sudah mencatat manual di FMS'],
    'satu alamat di tengah kalimat' => ['Peserta kirim ulang dari budi.s@gmail.com kemarin', 'Peserta kirim ulang dari b***@gmail.com kemarin'],
    'alamat di akhir kalimat dengan titik' => ['Dicatat atas nama budi.s@gmail.com.', 'Dicatat atas nama b***@gmail.com.'],
    'dua alamat dipisah koma dan kurung' => ['cc: (a@b.co),c@d.co', 'cc: (a***@b.co),c***@d.co'],
    'sebutan akun yang bukan email dibiarkan' => ['hubungi @admin FMS', 'hubungi @admin FMS'],
    'calon alamat tanpa akhiran domain disembunyikan' => ['salah ketik budi@gmail lalu diperbaiki', 'salah ketik - lalu diperbaiki'],
    'kosong' => ['', ''],
]);

it('samarkanDalamTeks tidak melempar untuk null atau teks UTF-8 rusak dan tidak meloloskan at pada teks rusak', function () {
    expect(EmailSamar::samarkanDalamTeks(null))->toBe('')
        ->and(EmailSamar::samarkanDalamTeks("budi\xFF@gmail.com"))->toBe('-')
        ->and(EmailSamar::samarkanDalamTeks("tanpa at \xFF"))->toBe("tanpa at \xFF");
});
