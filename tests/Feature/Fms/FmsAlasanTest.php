<?php

use App\Services\Fms\FmsAlasan;

/**
 * Katalog alasan: setiap dari 16 alasan kontrak v1.1 punya pesan Indonesia, ditetapkan dapat diperbaiki dari web atau dari
 * FMS (atau keduanya, atau manual/teknis), dan alasan tak dikenal ditangani aman.
 */
const ALASAN_ENAM_BELAS = [
    'ACCOUNT_NOT_CONFIGURED', 'NUMBERING_NOT_CONFIRMED', 'BOOKS_CLOSED', 'ACCOUNT_OPENING_DATE', 'PRICE_MISMATCH', 'REGISTRATION_MISMATCH',
    'OVERPAYMENT', 'EXTERNAL_ID_REUSED', 'KIND_MISMATCH', 'KIND_NOT_SUPPORTED', 'PAID_AT_IN_FUTURE', 'INVOICE_CANCELLED',
    'INVOICE_NUMBER_COLLISION', 'PROGRAM_PERIOD_REQUIRED', 'PROGRAM_PERIOD_INVALID', 'SETTLED_BY_CREDIT_NOTE',
];

it('setiap alasan kontrak dikenal dan punya pesan Indonesia yang bukan pesan umum', function (string $alasan) {
    expect(FmsAlasan::dikenal($alasan))->toBeTrue()
        ->and(FmsAlasan::pengecualianFms($alasan))->toBeTrue()
        ->and(FmsAlasan::pesan($alasan))->not->toContain('belum dikenal web')
        ->and(mb_strlen(FmsAlasan::pesan($alasan)))->toBeGreaterThan(40)
        ->and(mb_strlen(FmsAlasan::pesan($alasan)))->toBeLessThanOrEqual(500);
})->with(ALASAN_ENAM_BELAS);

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
    // Perbaikan data/ledger/jam di web lalu bangun ulang dan kirim ulang.
    'PRICE_MISMATCH' => ['PRICE_MISMATCH', true, false],
    'REGISTRATION_MISMATCH' => ['REGISTRATION_MISMATCH', true, false],
    'KIND_MISMATCH' => ['KIND_MISMATCH', true, false],
    'PAID_AT_IN_FUTURE' => ['PAID_AT_IN_FUTURE', true, false],
    'PROGRAM_PERIOD_INVALID (Proses ulang di FMS tidak membantu)' => ['PROGRAM_PERIOD_INVALID', true, false],
    // Keduanya: jadwal diperbaiki di web ATAU produk ditandai "diakui saat terbit" di FMS.
    'PROGRAM_PERIOD_REQUIRED' => ['PROGRAM_PERIOD_REQUIRED', true, true],
    // Bukan perbaikan teknis di salah satu sisi: Finance menangani manual, atau bug klien.
    'OVERPAYMENT' => ['OVERPAYMENT', false, false],
    'INVOICE_CANCELLED' => ['INVOICE_CANCELLED', false, false],
    'KIND_NOT_SUPPORTED' => ['KIND_NOT_SUPPORTED', false, false],
    'EXTERNAL_ID_REUSED' => ['EXTERNAL_ID_REUSED', false, false],
]);

it('bangun ulang dari data terkini disarankan untuk EMAIL_TIDAK_VALID, VALIDATION, PRICE_MISMATCH, dan PROGRAM_PERIOD_*', function (string $alasan, bool $disarankan) {
    expect(FmsAlasan::disarankanBangunUlang($alasan))->toBe($disarankan);
})->with([
    ['EMAIL_TIDAK_VALID', true], ['VALIDATION', true], ['PRICE_MISMATCH', true], ['PROGRAM_PERIOD_REQUIRED', true], ['PROGRAM_PERIOD_INVALID', true],
    ['DATA_TIDAK_LENGKAP', true], ['PAYLOAD_RUSAK', true],
    ['ACCOUNT_NOT_CONFIGURED', false], ['BOOKS_CLOSED', false], ['OVERPAYMENT', false], ['SETTLED_BY_CREDIT_NOTE', false], ['RETRY_HABIS', false],
]);

it('kode lokal dan penolakan non-Pengecualian juga punya pesan', function (string $alasan) {
    expect(FmsAlasan::dikenal($alasan))->toBeTrue()->and(FmsAlasan::pengecualianFms($alasan))->toBeFalse()->and(FmsAlasan::pesan($alasan))->not->toContain('belum dikenal web');
})->with([
    'BEFORE_GO_LIVE', 'VALIDATION', 'IDEMPOTENCY_KEY_REUSED', 'BAD_REQUEST', 'IDEMPOTENCY_KEY_INVALID', 'IDEMPOTENCY_KEY_REQUIRED', 'PAYLOAD_TOO_LARGE',
    'INVOICE_NOT_ISSUED', 'CLIENT_INACTIVE', 'RETRY_HABIS', 'RESPONS_TIDAK_DIKENAL', 'PAYLOAD_RUSAK', 'KUNCI_TIDAK_VALID', 'PEMBAYARAN_DIBATALKAN',
    'PEMBAYARAN_DIREFUND', 'EMAIL_TIDAK_VALID', 'NAMA_TIDAK_VALID', 'DATA_TIDAK_LENGKAP', 'HARGA_TIDAK_VALID', 'ID_TIDAK_VALID', 'JENIS_TIDAK_DIDUKUNG',
]);

it('penyebab gangguan sementara yang tersimpan di baris FAILED_RETRYABLE juga punya pesan', function (string $alasan) {
    expect(FmsAlasan::pesan($alasan))->not->toContain('belum dikenal web')->and(mb_strlen(FmsAlasan::pesan($alasan)))->toBeGreaterThan(30);
})->with([
    'JARINGAN', 'GALAT_PROGRAM', 'IDEMPOTENCY_IN_PROGRESS', 'CONCURRENT_DUPLICATE', 'RATE_LIMITED', 'AUTH_FAILED', 'TIMESTAMP_SKEW', 'NONCE_REPLAYED',
    'FORBIDDEN', 'FORBIDDEN_IP', 'INTEGRATION_DISABLED', 'LAYANAN_TIDAK_TERSEDIA', 'KONFIGURASI_URL', 'HTTP_500', 'HTTP_502', 'HTTP_504',
]);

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
