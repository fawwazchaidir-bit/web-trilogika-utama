<?php

use App\Services\Fms\FmsAlasan;
use App\Services\Fms\FmsPayloadHasil;
use Tests\Support\FmsKontrak;

/**
 * Katalog alasan: setiap dari 18 alasan kontrak v1.2 punya pesan Indonesia, ditetapkan dapat diperbaiki dari web atau dari
 * FMS (atau keduanya, atau manual/teknis), dan alasan tak dikenal ditangani aman. Daftarnya dibandingkan programatik dengan
 * kutipan kontrak v1.2 (tests/Fixtures/fms/kontrak-v1.2-katalog-error.md).
 */
const ALASAN_DELAPAN_BELAS = [
    'ACCOUNT_NOT_CONFIGURED', 'NUMBERING_NOT_CONFIRMED', 'BOOKS_CLOSED', 'ACCOUNT_OPENING_DATE', 'PRICE_MISMATCH', 'REGISTRATION_MISMATCH',
    'OVERPAYMENT', 'EXTERNAL_ID_REUSED', 'KIND_MISMATCH', 'KIND_NOT_SUPPORTED', 'PAID_AT_IN_FUTURE', 'INVOICE_CANCELLED',
    'INVOICE_NUMBER_COLLISION', 'PROGRAM_PERIOD_REQUIRED', 'PROGRAM_PERIOD_INVALID', 'SETTLED_BY_CREDIT_NOTE',
    'FRAUD_NOT_ACCEPTED', 'TAX_PROFILE_MISMATCH',
];

it('daftar alasan kotak Pengecualian di kode = daftar di kontrak v1.2 (18; dibaca programatik dari kutipan kontrak)', function () {
    expect(FmsKontrak::daftarReasonKotak())->toHaveCount(18)
        ->and(FmsAlasan::PENGECUALIAN_FMS)->toEqualCanonicalizing(FmsKontrak::daftarReasonKotak())
        ->and(ALASAN_DELAPAN_BELAS)->toEqualCanonicalizing(FmsKontrak::daftarReasonKotak())
        ->and(array_unique(FmsAlasan::PENGECUALIAN_FMS))->toHaveCount(18);
});

it('setiap alasan kontrak dikenal dan punya pesan Indonesia yang bukan pesan umum', function (string $alasan) {
    expect(FmsAlasan::dikenal($alasan))->toBeTrue()
        ->and(FmsAlasan::pengecualianFms($alasan))->toBeTrue()
        ->and(FmsAlasan::pesan($alasan))->not->toContain('belum dikenal web')
        ->and(mb_strlen(FmsAlasan::pesan($alasan)))->toBeGreaterThan(40)
        // pesan_terakhir di fms_outbox berkolom 500 karakter (MySQL ketat menolak yang lebih panjang).
        ->and(mb_strlen(FmsAlasan::pesan($alasan)))->toBeLessThanOrEqual(500);
})->with(ALASAN_DELAPAN_BELAS);

it('kode alasan v1.2 yang baru: FRAUD_NOT_ACCEPTED dan TAX_PROFILE_MISMATCH', function () {
    expect(FmsAlasan::FRAUD_NOT_ACCEPTED)->toBe('FRAUD_NOT_ACCEPTED')
        ->and(FmsAlasan::TAX_PROFILE_MISMATCH)->toBe('TAX_PROFILE_MISMATCH')
        ->and(FmsAlasan::bersihkanKode('fraud_not_accepted'))->toBe('FRAUD_NOT_ACCEPTED')
        ->and(FmsAlasan::pesan('FRAUD_NOT_ACCEPTED'))->toContain('fraud_status')->toContain('Midtrans')->toContain('Bangun ulang')
        ->and(FmsAlasan::pesan('TAX_PROFILE_MISMATCH'))->toContain('PKP')->toContain('Ubah profil pajak')->toContain('Proses ulang');
});

it('siapa yang memperbaiki: web, FMS, atau keduanya, sesuai kontrak §7 dan §17.7', function (string $alasan, bool $web, bool $fms) {
    expect(FmsAlasan::dapatDiperbaikiDiWeb($alasan))->toBe($web)->and(FmsAlasan::dapatDiperbaikiDiFms($alasan))->toBe($fms);
})->with([
    // Perbaikan di FMS lalu Finance menekan "Proses ulang".
    'ACCOUNT_NOT_CONFIGURED' => ['ACCOUNT_NOT_CONFIGURED', false, true],
    'NUMBERING_NOT_CONFIRMED' => ['NUMBERING_NOT_CONFIRMED', false, true],
    'BOOKS_CLOSED' => ['BOOKS_CLOSED', false, true],
    'ACCOUNT_OPENING_DATE' => ['ACCOUNT_OPENING_DATE', false, true],
    'INVOICE_NUMBER_COLLISION' => ['INVOICE_NUMBER_COLLISION', false, true],
    'SETTLED_BY_CREDIT_NOTE' => ['SETTLED_BY_CREDIT_NOTE', false, true],
    // v1.2: profil pajak ada di FMS (Administrator mengoreksi), lalu Finance menekan "Proses ulang" atau web "Kirim ulang" dengan kunci baru.
    'TAX_PROFILE_MISMATCH (Administrator FMS memperbaiki profil pajak)' => ['TAX_PROFILE_MISMATCH', false, true],
    // Perbaikan data/ledger/jam di web lalu bangun ulang dan kirim ulang.
    'PRICE_MISMATCH' => ['PRICE_MISMATCH', true, false],
    'REGISTRATION_MISMATCH' => ['REGISTRATION_MISMATCH', true, false],
    'KIND_MISMATCH' => ['KIND_MISMATCH', true, false],
    'PAID_AT_IN_FUTURE' => ['PAID_AT_IN_FUTURE', true, false],
    'PROGRAM_PERIOD_INVALID (Proses ulang di FMS tidak membantu)' => ['PROGRAM_PERIOD_INVALID', true, false],
    // v1.2: Midtrans memutuskan; "Proses ulang" atas isi yang sama ditolak lagi (kontrak: fixableInFms = false), jadi web membangun ulang dari status terbaru.
    'FRAUD_NOT_ACCEPTED (Proses ulang di FMS tidak membantu; web bangun ulang setelah Midtrans memutuskan)' => ['FRAUD_NOT_ACCEPTED', true, false],
    'FRAUD_STATUS_TIDAK_DIKETAHUI (lokal; bangun ulang mengambil status dari Midtrans)' => ['FRAUD_STATUS_TIDAK_DIKETAHUI', true, false],
    // K6 Opsi 2 (keputusan CEO 24 Des 2026): lokal; Midtrans memutuskan, lalu super-admin membangun ulang (atau mengoreksi pesanan dan menandai manual).
    'FRAUD_BELUM_ACCEPT (lokal; capture challenge/deny ditahan, bangun ulang setelah Midtrans memutuskan)' => ['FRAUD_BELUM_ACCEPT', true, false],
    // Keduanya: jadwal diperbaiki di web ATAU produk ditandai "diakui saat terbit" di FMS.
    'PROGRAM_PERIOD_REQUIRED' => ['PROGRAM_PERIOD_REQUIRED', true, true],
    // Bukan perbaikan teknis di salah satu sisi: Finance menangani manual, atau bug klien.
    'OVERPAYMENT' => ['OVERPAYMENT', false, false],
    'INVOICE_CANCELLED' => ['INVOICE_CANCELLED', false, false],
    'KIND_NOT_SUPPORTED' => ['KIND_NOT_SUPPORTED', false, false],
    'EXTERNAL_ID_REUSED' => ['EXTERNAL_ID_REUSED', false, false],
]);

it('bangun ulang dari data terkini disarankan untuk EMAIL_TIDAK_VALID, VALIDATION, PRICE_MISMATCH, PROGRAM_PERIOD_*, dan fraud status kartu', function (string $alasan, bool $disarankan) {
    expect(FmsAlasan::disarankanBangunUlang($alasan))->toBe($disarankan);
})->with([
    ['EMAIL_TIDAK_VALID', true], ['VALIDATION', true], ['PRICE_MISMATCH', true], ['PROGRAM_PERIOD_REQUIRED', true], ['PROGRAM_PERIOD_INVALID', true],
    ['DATA_TIDAK_LENGKAP', true], ['PAYLOAD_RUSAK', true], ['FRAUD_NOT_ACCEPTED', true], ['FRAUD_STATUS_TIDAK_DIKETAHUI', true], ['FRAUD_BELUM_ACCEPT', true],
    ['ACCOUNT_NOT_CONFIGURED', false], ['BOOKS_CLOSED', false], ['OVERPAYMENT', false], ['SETTLED_BY_CREDIT_NOTE', false], ['RETRY_HABIS', false],
    // Profil pajak ada di FMS: data pesanan di web tidak berubah, jadi bangun ulang tidak membantu (kirim ulang badan yang sama setelah dikoreksi).
    ['TAX_PROFILE_MISMATCH', false],
]);

it('alasan lokal FRAUD_STATUS_TIDAK_DIKETAHUI: dikenal, bukan alasan kotak Pengecualian FMS, berpesan Indonesia tanpa data pribadi', function () {
    $alasan = FmsPayloadHasil::FRAUD_STATUS_TIDAK_DIKETAHUI;

    expect($alasan)->toBe('FRAUD_STATUS_TIDAK_DIKETAHUI')
        ->and(FmsAlasan::dikenal($alasan))->toBeTrue()
        ->and(FmsAlasan::pengecualianFms($alasan))->toBeFalse()
        ->and(FmsAlasan::bersihkanKode($alasan))->toBe($alasan)
        ->and(mb_strlen($alasan))->toBeLessThanOrEqual(60)
        ->and(FmsAlasan::pesan($alasan))->toContain('fraud_status')->toContain('Bangun ulang')->not->toContain('belum dikenal web')
        ->and(mb_strlen(FmsAlasan::pesan($alasan)))->toBeLessThanOrEqual(500);
});

it('alasan lokal FRAUD_BELUM_ACCEPT (K6 Opsi 2): dikenal, bukan alasan kotak Pengecualian FMS, pesan umum mencakup challenge dan deny, tanpa data pribadi', function () {
    $alasan = FmsPayloadHasil::FRAUD_BELUM_ACCEPT;
    $pesan = FmsAlasan::pesan($alasan);

    expect($alasan)->toBe('FRAUD_BELUM_ACCEPT')
        ->and(FmsAlasan::dikenal($alasan))->toBeTrue()
        ->and(FmsAlasan::pengecualianFms($alasan))->toBeFalse()
        ->and(FmsAlasan::bersihkanKode($alasan))->toBe($alasan)
        ->and(mb_strlen($alasan))->toBeLessThanOrEqual(60)
        ->and($pesan)->not->toContain('belum dikenal web')
        ->and($pesan)->toContain('fraud_status "challenge" atau "deny"')->toContain('"capture"')->toContain('dasbor Midtrans')
        ->and($pesan)->toContain('Web menahannya dan tidak mengirim ke FMS')->toContain('Bangun ulang & kirim')->toContain('tandai ditangani manual')
        // deny: status lunas di web perlu dikoreksi admin, tidak otomatis (keputusan CEO 24 Des 2026)
        ->and($pesan)->toContain('status lunas di web perlu dikoreksi admin (tidak otomatis)')
        ->and(mb_strlen($pesan))->toBeLessThanOrEqual(500)
        ->and(FmsAlasan::perbaikan($alasan))->toBe(FmsAlasan::PERBAIKI_WEB)
        ->and(FmsAlasan::dapatDiperbaikiDiWeb($alasan))->toBeTrue()
        ->and(FmsAlasan::dapatDiperbaikiDiFms($alasan))->toBeFalse()
        ->and(FmsAlasan::disarankanBangunUlang($alasan))->toBeTrue();
});

it('katalog kode lokal FmsPayloadHasil bertambah satu menjadi 8 (FRAUD_BELUM_ACCEPT) dan semuanya dikenal; katalog 18 alasan FMS tidak berubah', function () {
    // Daftar eksplisit: selisihnya tampil dengan nama kode, bukan hanya angka (dan konstanta non-alasan yang kelak ditambahkan
    // ke FmsPayloadHasil terlihat sebagai selisih yang jelas, bukan sekadar hitungan yang bergeser).
    $diharapkan = [
        'EMAIL_TIDAK_VALID', 'NAMA_TIDAK_VALID', 'DATA_TIDAK_LENGKAP', 'HARGA_TIDAK_VALID', 'ID_TIDAK_VALID', 'JENIS_TIDAK_DIDUKUNG',
        'FRAUD_STATUS_TIDAK_DIKETAHUI', 'FRAUD_BELUM_ACCEPT',
    ];
    $lokal = array_values((new ReflectionClass(FmsPayloadHasil::class))->getConstants());

    expect($lokal)->toEqualCanonicalizing($diharapkan)
        ->and($lokal)->toHaveCount(8)
        ->and($lokal)->toContain('FRAUD_STATUS_TIDAK_DIKETAHUI')->toContain('FRAUD_BELUM_ACCEPT')
        ->and(array_unique($lokal))->toHaveCount(8)
        ->and(array_intersect($lokal, FmsAlasan::PENGECUALIAN_FMS))->toBe([])
        ->and(FmsAlasan::PENGECUALIAN_FMS)->toHaveCount(18)
        ->and(FmsAlasan::PENGECUALIAN_FMS)->not->toContain('FRAUD_BELUM_ACCEPT');

    foreach ($lokal as $kode) {
        expect(FmsAlasan::dikenal($kode))->toBeTrue("Kode lokal {$kode} belum ada di katalog FmsAlasan.")
            ->and(FmsAlasan::pesan($kode))->not->toContain('belum dikenal web');
    }
});

it('ditentukanMidtrans: hanya dua alasan lokal yang diputuskan Midtrans (FRAUD_BELUM_ACCEPT dan FRAUD_STATUS_TIDAK_DIKETAHUI), bukan alasan data maupun alasan FMS', function () {
    expect(FmsAlasan::ditentukanMidtrans(FmsPayloadHasil::FRAUD_BELUM_ACCEPT))->toBeTrue()
        ->and(FmsAlasan::ditentukanMidtrans(FmsPayloadHasil::FRAUD_STATUS_TIDAK_DIKETAHUI))->toBeTrue();

    foreach ([FmsPayloadHasil::EMAIL_TIDAK_VALID, FmsPayloadHasil::DATA_TIDAK_LENGKAP, 'FRAUD_NOT_ACCEPTED', FmsAlasan::PRICE_MISMATCH, 'GALAT_PROGRAM', '', null] as $alasan) {
        expect(FmsAlasan::ditentukanMidtrans($alasan))->toBeFalse();
    }
});

it('kode lokal dan penolakan non-Pengecualian juga punya pesan', function (string $alasan) {
    expect(FmsAlasan::dikenal($alasan))->toBeTrue()->and(FmsAlasan::pengecualianFms($alasan))->toBeFalse()->and(FmsAlasan::pesan($alasan))->not->toContain('belum dikenal web');
})->with([
    'BEFORE_GO_LIVE', 'VALIDATION', 'IDEMPOTENCY_KEY_REUSED', 'BAD_REQUEST', 'IDEMPOTENCY_KEY_INVALID', 'IDEMPOTENCY_KEY_REQUIRED', 'PAYLOAD_TOO_LARGE',
    'INVOICE_NOT_ISSUED', 'CLIENT_INACTIVE', 'RETRY_HABIS', 'RESPONS_TIDAK_DIKENAL', 'PAYLOAD_RUSAK', 'KUNCI_TIDAK_VALID', 'PEMBAYARAN_DIBATALKAN',
    'PEMBAYARAN_DIREFUND', 'EMAIL_TIDAK_VALID', 'NAMA_TIDAK_VALID', 'DATA_TIDAK_LENGKAP', 'HARGA_TIDAK_VALID', 'ID_TIDAK_VALID', 'JENIS_TIDAK_DIDUKUNG',
    'FRAUD_STATUS_TIDAK_DIKETAHUI', 'FRAUD_BELUM_ACCEPT', 'GALAT_PROGRAM',
]);

it('penyebab gangguan sementara yang tersimpan di baris FAILED_RETRYABLE juga punya pesan', function (string $alasan) {
    expect(FmsAlasan::pesan($alasan))->not->toContain('belum dikenal web')->and(mb_strlen(FmsAlasan::pesan($alasan)))->toBeGreaterThan(30);
})->with([
    'JARINGAN', 'GALAT_PROGRAM', 'IDEMPOTENCY_IN_PROGRESS', 'CONCURRENT_DUPLICATE', 'RATE_LIMITED', 'AUTH_FAILED', 'TIMESTAMP_SKEW', 'NONCE_REPLAYED',
    'FORBIDDEN', 'FORBIDDEN_IP', 'INTEGRATION_DISABLED', 'LAYANAN_TIDAK_TERSEDIA', 'KONFIGURASI_URL', 'HTTP_500', 'HTTP_502', 'HTTP_504',
]);

it('GALAT_PROGRAM (alasan akhir NEEDS_ADMIN, R-8): teks persis dari spesifikasi, tanpa pesan galat mentah, perbaikannya teknis, bangun ulang tidak disarankan', function () {
    $pesan = FmsAlasan::pesan(FmsAlasan::GALAT_PROGRAM);

    expect(FmsAlasan::GALAT_PROGRAM)->toBe('GALAT_PROGRAM')
        ->and(FmsAlasan::dikenal(FmsAlasan::GALAT_PROGRAM))->toBeTrue()
        ->and($pesan)->toBe('Terjadi galat program berulang saat mengirim. Hubungi developer; setelah diperbaiki, gunakan Kirim ulang.')
        ->and($pesan)->not->toContain('belum dikenal')->not->toContain('Exception')->not->toContain('SQLSTATE')
        // kolom pesan_terakhir: varchar(500)
        ->and(mb_strlen($pesan))->toBeLessThanOrEqual(500)
        ->and(FmsAlasan::perbaikan(FmsAlasan::GALAT_PROGRAM))->toBe(FmsAlasan::PERBAIKI_TEKNIS)
        ->and(FmsAlasan::dapatDiperbaikiDiWeb(FmsAlasan::GALAT_PROGRAM))->toBeFalse()
        ->and(FmsAlasan::dapatDiperbaikiDiFms(FmsAlasan::GALAT_PROGRAM))->toBeFalse()
        ->and(FmsAlasan::disarankanBangunUlang(FmsAlasan::GALAT_PROGRAM))->toBeFalse()
        ->and(FmsAlasan::pengecualianFms(FmsAlasan::GALAT_PROGRAM))->toBeFalse();
});

it('teks galat program muat di kolomnya dan tidak memuat pesan galat mentah', function (string $isi, int $batas) {
    expect(mb_strlen($isi))->toBeLessThanOrEqual($batas)
        ->and($isi)->not->toContain('Exception')->not->toContain('SQLSTATE')->not->toContain('Stack trace');
})->with([
    // kolom pesan_terakhir dan email_pesan_terakhir: varchar(500); kolom alasan: varchar(60)
    'pesan alasan GALAT_PROGRAM_1' => [fn () => FmsAlasan::pesan('GALAT_PROGRAM_1'), 500],
    'pesan alasan GALAT_PROGRAM_2' => [fn () => FmsAlasan::pesan('GALAT_PROGRAM_2'), 500],
    'pesan alasan akhir GALAT_PROGRAM' => [fn () => FmsAlasan::pesan(FmsAlasan::GALAT_PROGRAM), 500],
    'pesan email antara ke-1' => [fn () => FmsAlasan::pesanGalatEmailKe(1), 500],
    'pesan email antara ke-2' => [fn () => FmsAlasan::pesanGalatEmailKe(2), 500],
    'pesan email akhir' => [fn () => FmsAlasan::PESAN_GALAT_PROGRAM_EMAIL, 500],
    'kode alasan GALAT_PROGRAM_2' => [fn () => FmsAlasan::galatProgramKe(2), 60],
    'kode alasan GALAT_PROGRAM' => [fn () => FmsAlasan::GALAT_PROGRAM, 60],
]);

it('GALAT_PROGRAM_<n> (hitungan galat beruntun di kode alasan): hanya 1 sampai batas - 1 yang sah, selebihnya tidak dihitung dan bukan alasan asing', function () {
    expect(FmsAlasan::MAKS_GALAT_PROGRAM)->toBe(3)
        ->and(FmsAlasan::galatProgramKe(1))->toBe('GALAT_PROGRAM_1')
        ->and(FmsAlasan::galatProgramKe(2))->toBe('GALAT_PROGRAM_2')
        // di luar rentang dijepit supaya kode yang tersimpan selalu dapat dibaca kembali
        ->and(FmsAlasan::galatProgramKe(0))->toBe('GALAT_PROGRAM_1')
        ->and(FmsAlasan::galatProgramKe(9))->toBe('GALAT_PROGRAM_2')
        ->and(FmsAlasan::hitungGalatProgram('GALAT_PROGRAM_1'))->toBe(1)
        ->and(FmsAlasan::hitungGalatProgram('GALAT_PROGRAM_2'))->toBe(2)
        // alasan akhir, batas itu sendiri, dan kode lain bukan hitungan
        ->and(FmsAlasan::hitungGalatProgram('GALAT_PROGRAM'))->toBe(0)
        ->and(FmsAlasan::hitungGalatProgram('GALAT_PROGRAM_3'))->toBe(0)
        ->and(FmsAlasan::hitungGalatProgram('GALAT_PROGRAM_0'))->toBe(0)
        ->and(FmsAlasan::hitungGalatProgram('GALAT_PROGRAM_1X'))->toBe(0)
        ->and(FmsAlasan::hitungGalatProgram('HTTP_502'))->toBe(0)
        ->and(FmsAlasan::hitungGalatProgram(null))->toBe(0)
        ->and(FmsAlasan::pesan('GALAT_PROGRAM_1'))->toContain('ke-1 dari 3')->not->toContain('belum dikenal')
        ->and(FmsAlasan::pesan('GALAT_PROGRAM_2'))->toContain('ke-2 dari 3')
        ->and(FmsAlasan::pesan('GALAT_PROGRAM_3'))->toContain('belum dikenal')
        ->and(FmsAlasan::perbaikan('GALAT_PROGRAM_1'))->toBe(FmsAlasan::PERBAIKI_TEKNIS);
});

it('penanda galat program pada email_pesan_terakhir: hanya awal pesan "GALAT_PROGRAM_<n>: " dengan n 1 sampai batas - 1 yang dihitung', function () {
    expect(FmsAlasan::hitungGalatEmail(FmsAlasan::pesanGalatEmailKe(1)))->toBe(1)
        ->and(FmsAlasan::hitungGalatEmail(FmsAlasan::pesanGalatEmailKe(2)))->toBe(2)
        // di luar rentang dijepit supaya pesan yang tersimpan selalu dapat dibaca kembali
        ->and(FmsAlasan::hitungGalatEmail(FmsAlasan::pesanGalatEmailKe(0)))->toBe(1)
        ->and(FmsAlasan::hitungGalatEmail(FmsAlasan::pesanGalatEmailKe(9)))->toBe(2)
        ->and(FmsAlasan::pesanGalatEmailKe(1))->toStartWith('GALAT_PROGRAM_1: ')->toContain('ke-1 dari 3')
        ->and(FmsAlasan::pesanGalatEmailKe(2))->toContain('ke-2 dari 3')
        // teks akhir, batas itu sendiri, pesan lain, penanda di tengah pesan, tanpa spasi, dan kosong bukan hitungan
        ->and(FmsAlasan::hitungGalatEmail(FmsAlasan::PESAN_GALAT_PROGRAM_EMAIL))->toBe(0)
        ->and(FmsAlasan::hitungGalatEmail('GALAT_PROGRAM_3: x'))->toBe(0)
        ->and(FmsAlasan::hitungGalatEmail('GALAT_PROGRAM_0: x'))->toBe(0)
        ->and(FmsAlasan::hitungGalatEmail('GALAT_PROGRAM_1:x'))->toBe(0)
        ->and(FmsAlasan::hitungGalatEmail('GALAT_PROGRAM_1'))->toBe(0)
        ->and(FmsAlasan::hitungGalatEmail('galat_program_1: x'))->toBe(0)
        ->and(FmsAlasan::hitungGalatEmail(' GALAT_PROGRAM_1: x'))->toBe(0)
        ->and(FmsAlasan::hitungGalatEmail('Pengiriman email gagal (RuntimeException). GALAT_PROGRAM_2: x'))->toBe(0)
        ->and(FmsAlasan::hitungGalatEmail('Pengiriman email gagal (RuntimeException).'))->toBe(0)
        ->and(FmsAlasan::hitungGalatEmail(''))->toBe(0)
        ->and(FmsAlasan::hitungGalatEmail(null))->toBe(0);
});

it('alasan HTTP_<kode> menyebut kodenya dan tidak dianggap alasan asing', function () {
    expect(FmsAlasan::pesan('HTTP_502'))->toContain('HTTP 502')->not->toContain('belum dikenal')
        ->and(FmsAlasan::pesan('HTTP_999'))->toContain('belum dikenal');
});

it('alasan yang tidak dikenal: pesan umum yang menyebut kodenya, dianggap teknis, tidak melempar', function () {
    expect(FmsAlasan::dikenal('KODE_BARU_V9'))->toBeFalse()
        ->and(FmsAlasan::pesan('KODE_BARU_V9'))->toContain('KODE_BARU_V9')->toContain('belum dikenal')
        ->and(FmsAlasan::perbaikan('KODE_BARU_V9'))->toBe(FmsAlasan::PERBAIKI_TEKNIS)
        ->and(FmsAlasan::dapatDiperbaikiDiWeb('KODE_BARU_V9'))->toBeFalse()
        ->and(FmsAlasan::dapatDiperbaikiDiFms('KODE_BARU_V9'))->toBeFalse()
        ->and(FmsAlasan::disarankanBangunUlang('KODE_BARU_V9'))->toBeFalse();
});

it('alasan kosong atau tidak sah tidak pernah memunculkan teks bebas', function (mixed $masuk) {
    expect(FmsAlasan::pesan($masuk))->toBe('Baris ini menunggu tindakan admin; penyebabnya tidak tercatat.');
})->with([[null], [''], ['teks bebas dengan spasi dan budi@example.com'], [str_repeat('A', 80)]]);
