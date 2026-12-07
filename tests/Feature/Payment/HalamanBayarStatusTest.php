<?php

use App\Models\PesanProgram;
use App\Models\Program;
use App\Services\Payment\MidtransPaymentService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * R1: halaman bayar (/pay-program/{uuid}) bercabang menurut status pesanan. Pesanan lunas, dibatalkan,
 * atau kedaluwarsa tidak boleh menampilkan "Bayar sekarang" maupun memuat skrip Snap, dan hitung
 * mundur memakai batas bayar sebenarnya (24 jam), bukan 2 jam.
 */
const R1_SEKARANG = '2026-12-10 09:00:00';

beforeEach(function () {
    Schema::disableForeignKeyConstraints();
    Carbon::setTestNow(R1_SEKARANG);
    config(['payment.payment_window_hours' => 24, 'midtrans.snap_url' => 'https://snap.midtrans.test/snap/snap.js']);
});

afterEach(function () {
    Carbon::setTestNow();
});

function r1Pesanan(string $status, ?Carbon $dibuat = null, array $tambahan = []): PesanProgram
{
    $program = Program::firstOrCreate(
        ['slug' => 'program-bayar'],
        ['title' => 'Program Bayar', 'link' => 'program-bayar', 'harga' => 1000000, 'content' => 'c', 'image' => 'i.jpg', 'status' => 'active'],
    );

    $pesanan = PesanProgram::unguarded(fn () => PesanProgram::create([
        'id_program' => $program->id,
        'nama' => 'Peserta Bayar',
        'email' => 'peserta@example.com',
        'no_hp' => '081234567890',
        'tempat_lahir' => 'Yogyakarta',
        'tgl_lahir' => '1995-01-01',
        'jenis_kelamin' => 'L',
        'alamat_ktp' => 'Jl. Uji',
        'alamat_domisili' => 'Jl. Uji',
        'pendidikan' => 'S1',
        'harga' => 1000000,
        'admin_fee' => 4440,
    ]));

    $pesanan->forceFill(array_merge([
        'status' => $status,
        'snap_token' => 'snap-token-uji',
        'payment_type' => 'bank_transfer',
        'created_at' => $dibuat ?? Carbon::now(),
    ], $tambahan))->saveQuietly();

    return $pesanan->fresh();
}

function r1Halaman(PesanProgram $pesanan): string
{
    return test()->get(route('pay.program', $pesanan->uuid))->assertOk()->getContent();
}

/** Elemen yang hanya ada pada halaman yang boleh dibayar. */
function r1AdaTombolBayar(string $html): bool
{
    return str_contains($html, 'Bayar')
        && str_contains($html, 'sekarang')
        && str_contains($html, 'data-bs-target="#termsModal"');
}

function r1AdaSnap(string $html): bool
{
    return str_contains($html, 'snap.pay(')
        || str_contains($html, 'https://snap.midtrans.test/snap/snap.js')
        || str_contains($html, 'confirm-pay-button');
}

// ---- pesanan yang boleh dibayar ---------------------------------------------------------------------

test('R1: pesanan menunggu bayar menampilkan tombol bayar, modal S&K, skrip Snap, dan hitung mundur', function (string $status) {
    $html = r1Halaman(r1Pesanan($status));

    expect(r1AdaTombolBayar($html))->toBeTrue()
        ->and(r1AdaSnap($html))->toBeTrue()
        ->and($html)->toContain('id="countdown"')
        ->and($html)->toContain('id="termsModal"');
})->with(['process_full', 'process_dp']);

test('R1: hitung mundur memakai batas bayar 24 jam sejak pesanan dibuat, bukan 2 jam', function () {
    $dibuat = Carbon::parse(R1_SEKARANG)->subHours(3);
    $html = r1Halaman(r1Pesanan('process_full', $dibuat));

    expect($html)
        ->toContain(json_encode($dibuat->copy()->addHours(24)->toIso8601String()))
        ->not->toContain(json_encode($dibuat->copy()->addHours(2)->toIso8601String()));
});

test('R1: saat hitung mundur habis tombol bayar dimatikan dan ditandai agar popup Snap tidak membukanya lagi', function () {
    $html = r1Halaman(r1Pesanan('process_full'));

    expect($html)
        ->toContain("document.getElementById(\"countdown\").innerHTML = \"Waktu habis\";")
        ->toContain("b.dataset.waktuHabis = '1'; b.disabled = true;");
});

test('R1: pesanan berumur lebih dari 2 jam tetapi kurang dari 24 jam masih bisa dibayar', function () {
    $html = r1Halaman(r1Pesanan('process_full', Carbon::parse(R1_SEKARANG)->subHours(23)->subMinutes(59)));

    expect(r1AdaTombolBayar($html))->toBeTrue()
        ->and(r1AdaSnap($html))->toBeTrue();
});

test('R1: jendela bayar dapat diatur lewat config payment.payment_window_hours', function () {
    config(['payment.payment_window_hours' => 12]);
    $dibuat = Carbon::parse(R1_SEKARANG)->subHour();

    $html = r1Halaman(r1Pesanan('process_full', $dibuat));

    expect($html)->toContain(json_encode($dibuat->copy()->addHours(12)->toIso8601String()));

    // Dengan jendela 12 jam, pesanan 13 jam lalu sudah lewat batas.
    $lewat = r1Halaman(r1Pesanan('process_full', Carbon::parse(R1_SEKARANG)->subHours(13)));
    expect(r1AdaTombolBayar($lewat))->toBeFalse();
});

test('R1: config bawaan jendela bayar adalah 24 jam', function () {
    // Dibaca dari berkas config (beforeEach menimpa nilainya saat runtime) dan harus ada di .env.example.
    expect((require config_path('payment.php'))['payment_window_hours'])->toBe(24)
        ->and(file_get_contents(base_path('.env.example')))->toContain("PAYMENT_WINDOW_HOURS=24\n");
});

test('R1: jam di hitung mundur tidak dimodulo hari agar jendela 24 jam tampil benar', function () {
    $html = r1Halaman(r1Pesanan('process_full'));

    expect($html)->toContain('Math.floor(distance / (1000 * 60 * 60))')
        ->and($html)->not->toContain('distance % (1000 * 60 * 60 * 24)');
});

// ---- kedaluwarsa ------------------------------------------------------------------------------------

test('R1: pesanan menunggu bayar yang lewat 24 jam tanpa tombol bayar dan tanpa skrip Snap', function () {
    $html = r1Halaman(r1Pesanan('process_full', Carbon::parse(R1_SEKARANG)->subHours(25)));

    expect(r1AdaTombolBayar($html))->toBeFalse()
        ->and(r1AdaSnap($html))->toBeFalse()
        ->and($html)->not->toContain('id="countdown"')
        ->and($html)->not->toContain('id="termsModal"')
        ->and($html)->toContain('Batas waktu pembayaran berakhir')
        ->and($html)->toContain('Daftar Ulang')
        ->and($html)->toContain(route('mendaftar.program', 'program-bayar'));
});

test('R1: tepat di batas 24 jam pesanan dianggap kedaluwarsa', function () {
    $html = r1Halaman(r1Pesanan('process_dp', Carbon::parse(R1_SEKARANG)->subHours(24)));

    expect(r1AdaTombolBayar($html))->toBeFalse()
        ->and($html)->toContain('Batas waktu pembayaran berakhir');
});

// ---- lunas ------------------------------------------------------------------------------------------

test('R1: pesanan lunas menampilkan "Pembayaran lunas" tanpa tombol bayar dan tanpa skrip Snap', function (string $status) {
    $html = r1Halaman(r1Pesanan($status));

    expect($html)->toContain('Pembayaran lunas')
        ->and(r1AdaTombolBayar($html))->toBeFalse()
        ->and(r1AdaSnap($html))->toBeFalse()
        ->and($html)->not->toContain('id="countdown"');
})->with([MidtransPaymentService::STATUS_PAID_FULL, 'full']);

test('R1: pesanan dengan DP diterima menampilkan info DP tanpa tombol bayar', function (string $status) {
    $html = r1Halaman(r1Pesanan($status));

    expect($html)->toContain('DP sudah diterima')
        ->and(r1AdaTombolBayar($html))->toBeFalse()
        ->and(r1AdaSnap($html))->toBeFalse();
})->with([MidtransPaymentService::STATUS_PAID_DP, 'dp']);

test('R1: pesanan lunas lama (lewat 24 jam) tetap tampil lunas, bukan kedaluwarsa', function () {
    $html = r1Halaman(r1Pesanan('paid_full', Carbon::parse(R1_SEKARANG)->subDays(10)));

    expect($html)->toContain('Pembayaran lunas')
        ->and($html)->not->toContain('Batas waktu pembayaran berakhir');
});

// ---- dibatalkan / status tak dikenal ----------------------------------------------------------------

test('R1: pesanan dibatalkan menampilkan info dibatalkan tanpa tombol bayar dan tanpa skrip Snap', function () {
    $html = r1Halaman(r1Pesanan('canceled'));

    expect($html)->toContain('Pesanan dibatalkan')
        ->and($html)->toContain('Daftar Ulang')
        ->and(r1AdaTombolBayar($html))->toBeFalse()
        ->and(r1AdaSnap($html))->toBeFalse()
        ->and($html)->not->toContain('id="countdown"');
});

test('R1: status tak dikenal (data lama) tidak menampilkan tombol bayar', function () {
    $html = r1Halaman(r1Pesanan('pending'));

    expect($html)->toContain('Pesanan tidak dapat dibayar')
        ->and(r1AdaTombolBayar($html))->toBeFalse()
        ->and(r1AdaSnap($html))->toBeFalse();
});

test('R1: tautan daftar ulang jatuh ke beranda bila program tidak punya link', function () {
    $pesanan = r1Pesanan('canceled');
    \Illuminate\Support\Facades\DB::table('programs')->where('id', $pesanan->id_program)->update(['link' => null]);

    $html = r1Halaman($pesanan);

    expect($html)->toContain('Daftar Ulang')
        ->and($html)->toContain('href="'.url('/').'" class="btn btn-light text-red fw-bold w-100 mt-2"');
});

// ---- keterbacaan judul kartu status -----------------------------------------------------------------

test('R1: judul kartu status (lunas, DP, dibatalkan, kedaluwarsa, gratis) memakai text-light agar terbaca di latar merah', function () {
    $kasus = [
        'Pembayaran lunas' => r1Pesanan('paid_full'),
        'DP sudah diterima' => r1Pesanan('paid_dp'),
        'Pesanan dibatalkan' => r1Pesanan('canceled'),
        'Batas waktu pembayaran berakhir' => r1Pesanan('process_full', Carbon::parse(R1_SEKARANG)->subHours(25)),
    ];

    foreach ($kasus as $judul => $pesanan) {
        $html = r1Halaman($pesanan);

        // Tanpa text-light, h5 jatuh ke warna heading global (kontras sekitar 1,1:1 di atas latar merah).
        expect($html)->toMatch('/<h5 class="text-light fw-bold"><i class="bi bi-[a-z-]+ me-2"><\/i>'.preg_quote($judul, '/').'<\/h5>/');
    }

    $gratis = r1Pesanan('paid_full', null, ['payment_type' => 'free', 'harga' => 0, 'admin_fee' => 0]);
    expect(r1Halaman($gratis))->toContain('<h5 class="text-light fw-bold"><i class="bi bi-check-circle-fill me-2"></i>Pendaftaran berhasil</h5>');
});
