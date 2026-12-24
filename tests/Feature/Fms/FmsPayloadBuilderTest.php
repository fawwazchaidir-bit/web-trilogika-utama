<?php

use App\Models\PembayaranPesanan;
use App\Models\PesanProgram;
use App\Models\ProgramSchedule;
use App\Models\PromoCode;
use App\Services\Fms\FmsPayloadBuilder;
use App\Services\Fms\FmsPayloadHasil;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\FmsFixtures;
use Tests\Support\PembayaranFixtures as F;

/**
 * Pembangun payload kontrak FMS v1.1: seluruh field, turunan harga, tanggal jadwal WIB, aturan jadwal (self-paced,
 * satu sisi, > 366 hari), validasi lokal (nama, email, telepon), id transaksi Midtrans, dan JSON beku yang stabil
 * byte-per-byte. Pembayaran dicatat lewat jalur sebenarnya (PembayaranService::catatDariMidtrans, FMS mati).
 */
beforeEach(function () {
    F::siapkanPeran();
    $this->travelTo(Carbon::parse('2026-12-08 10:00:00', 'Asia/Jakarta'));
});

/** Pesanan yang sudah dibayar lewat Midtrans, dimuat ulang TANPA relasi (builder wajib memuatnya sendiri). */
function fmsPbDibayar(string $jenis = 'FULL', array $atribut = [], array $transaksi = []): array
{
    $pesanan = F::pesanan($jenis, $atribut + ['admin_fee' => 4440, 'nama' => 'Budi Santoso', 'email' => 'Budi@Example.com', 'no_hp' => '081234567890', 'instansi' => 'PT Maju Jaya']);
    $baris = FmsFixtures::catat($pesanan, $transaksi);

    return [PesanProgram::query()->findOrFail($pesanan->id), $baris];
}

function fmsPbBangun(PesanProgram $pesanan, PembayaranPesanan $baris, ?object $transaksi = null): FmsPayloadHasil
{
    return app(FmsPayloadBuilder::class)->bangun($pesanan, $baris, $transaksi);
}

/** Ubah kolom pesanan langsung di tabel (meniru data pendaftar yang aneh) lalu muat ulang tanpa relasi. */
function fmsPbUbahPesanan(PesanProgram $pesanan, array $kolom): PesanProgram
{
    DB::table('pesan_programs')->where('id', $pesanan->id)->update($kolom);

    return PesanProgram::query()->findOrFail($pesanan->id);
}

function fmsPbJadwal(PesanProgram $pesanan, ?string $mulai, ?string $selesai, array $ubah = []): PesanProgram
{
    $jadwal = ProgramSchedule::query()->create($ubah + [
        'program_id' => $pesanan->id_program,
        'start_time' => $mulai,
        'end_time' => $selesai,
        'status' => 'open',
    ]);

    return fmsPbUbahPesanan($pesanan, ['program_schedule_id' => $jadwal->id]);
}

/** Semua jalur titik daun payload, mis. registration.participant.email. */
function fmsPbJalur(array $data, string $awalan = ''): array
{
    $jalur = [];

    foreach ($data as $kunci => $nilai) {
        $jalan = $awalan === '' ? (string) $kunci : $awalan.'.'.$kunci;
        array_push($jalur, ...(is_array($nilai) ? fmsPbJalur($nilai, $jalan) : [$jalan]));
    }

    return $jalur;
}

it('membangun seluruh field kontrak untuk pembayaran penuh, urut seperti kontrak, tanpa field di luar kontrak', function () {
    [$pesanan, $baris] = fmsPbDibayar('FULL');

    $hasil = fmsPbBangun($pesanan, $baris);

    $diharapkan = [
        'registration' => [
            'orderId' => $pesanan->uuid,
            'registeredAt' => '2026-12-08T10:00:00+07:00',
            'participant' => [
                'name' => 'Budi Santoso',
                'email' => 'budi@example.com',
                'phone' => '081234567890',
                'institution' => 'PT Maju Jaya',
            ],
            'program' => ['id' => $pesanan->id_program, 'title' => 'Program Uji Pembayaran', 'scheduleId' => null],
            'pricing' => ['programPrice' => 1500000, 'discountAmount' => 0, 'promoCode' => null, 'totalBill' => 1500000],
        ],
        'payment' => [
            'externalId' => 'midtrans:'.$pesanan->uuid,
            'kind' => 'penuh',
            'amount' => 1500000,
            'serviceFee' => 4440,
            'grossAmount' => 1504440,
            'method' => 'qris',
            'paidAt' => '2026-12-08T09:30:00+07:00',
            'source' => 'midtrans',
            'midtrans' => [
                'orderId' => $pesanan->uuid,
                'transactionId' => $baris->midtrans_transaction_id,
                'transactionStatus' => 'settlement',
            ],
        ],
    ];

    expect($hasil->siapKirim())->toBeTrue()
        ->and($hasil->statusAwal())->toBe('PENDING')
        ->and($hasil->alasan)->toBeNull()
        ->and($hasil->eventId)->toBe('midtrans:'.$pesanan->uuid)
        ->and($hasil->orderUuid)->toBe($pesanan->uuid)
        ->and($hasil->data())->toBe($diharapkan)
        ->and($hasil->json)->toBe(json_encode($diharapkan, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    // 24 titik daun tanpa jadwal (26 bila jadwal terkirim); tidak ada yang lain.
    expect(fmsPbJalur($hasil->data()))->toBe([
        'registration.orderId', 'registration.registeredAt',
        'registration.participant.name', 'registration.participant.email', 'registration.participant.phone', 'registration.participant.institution',
        'registration.program.id', 'registration.program.title', 'registration.program.scheduleId',
        'registration.pricing.programPrice', 'registration.pricing.discountAmount', 'registration.pricing.promoCode', 'registration.pricing.totalBill',
        'payment.externalId', 'payment.kind', 'payment.amount', 'payment.serviceFee', 'payment.grossAmount', 'payment.method',
        'payment.paidAt', 'payment.source',
        'payment.midtrans.orderId', 'payment.midtrans.transactionId', 'payment.midtrans.transactionStatus',
    ]);
});

it('nilai rupiah berupa bilangan bulat JSON dan grossAmount = amount + serviceFee', function () {
    [$pesanan, $baris] = fmsPbDibayar('FULL');

    $data = fmsPbBangun($pesanan, $baris)->data();

    foreach (['programPrice', 'discountAmount', 'totalBill'] as $kunci) {
        expect($data['registration']['pricing'][$kunci])->toBeInt();
    }
    foreach (['amount', 'serviceFee', 'grossAmount'] as $kunci) {
        expect($data['payment'][$kunci])->toBeInt();
    }

    expect($data['payment']['grossAmount'])->toBe($data['payment']['amount'] + $data['payment']['serviceFee'])
        ->and(fmsPbBangun($pesanan, $baris)->json)->toContain('"amount":1500000,"serviceFee":4440,"grossAmount":1504440');
});

it('pembayaran penuh dengan promo: programPrice diturunkan dari total_tagihan + diskon, kode promo ikut', function () {
    $promo = PromoCode::query()->create(['code' => 'ALUMNI25', 'name' => 'Alumni', 'value' => 250000, 'is_percentage' => false, 'is_active' => true]);
    [$pesanan, $baris] = fmsPbDibayar('FULL', ['harga' => 1250000, 'total_tagihan' => 1250000, 'discount_amount' => 250000, 'promo_code_id' => $promo->id]);

    $data = fmsPbBangun($pesanan, $baris)->data();

    expect($data['registration']['pricing'])->toBe([
        'programPrice' => 1500000, 'discountAmount' => 250000, 'promoCode' => 'ALUMNI25', 'totalBill' => 1250000,
    ])
        ->and($data['payment']['amount'])->toBe(1250000)
        ->and($data['payment']['kind'])->toBe('penuh');
});

it('DP: kind dp, amount nominal DP, totalBill harga program penuh, tanpa diskon', function () {
    [$pesanan, $baris] = fmsPbDibayar('DP');

    $data = fmsPbBangun($pesanan, $baris)->data();

    expect($data['payment']['kind'])->toBe('dp')
        ->and($data['payment']['amount'])->toBe(500000)
        ->and($data['payment']['grossAmount'])->toBe(504440)
        ->and($data['registration']['pricing'])->toBe([
            'programPrice' => 1500000, 'discountAmount' => 0, 'promoCode' => null, 'totalBill' => 1500000,
        ]);
});

it('programPrice tidak berubah oleh "anggap lunas" (tagihan turun, diskon naik sama besar)', function () {
    [$pesanan, $baris] = fmsPbDibayar('DP');
    F::layanan()->anggapLunas($pesanan, 'Sisa tagihan dihapus kebijakan lembaga', F::superAdmin());
    $segar = PesanProgram::query()->findOrFail($pesanan->id);

    $pricing = fmsPbBangun($segar, $baris)->data()['registration']['pricing'];

    expect($segar->discount_amount)->toBeGreaterThan(0)
        ->and($pricing['programPrice'])->toBe(1500000)
        ->and($pricing['programPrice'] - $pricing['discountAmount'])->toBe($pricing['totalBill']);
});

it('paidAt dan registeredAt berformat ISO-8601 dengan offset +07:00', function () {
    [$pesanan, $baris] = fmsPbDibayar('FULL', [], ['settlement_time' => '2026-12-08 00:05:09']);

    $data = fmsPbBangun($pesanan, $baris)->data();

    expect($data['payment']['paidAt'])->toBe('2026-12-08T00:05:09+07:00')
        ->and($data['registration']['registeredAt'])->toBe('2026-12-08T10:00:00+07:00')
        ->and($data['payment']['paidAt'])->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+07:00$/');
});

it('method memakai metode buku bila sah, lalu fallback transaksi, payment_type pesanan, payment_method, dan "other"', function () {
    // 1. metode buku sah
    [$pesanan, $baris] = fmsPbDibayar('FULL', [], ['payment_type' => 'bank_transfer']);
    expect(fmsPbBangun($pesanan, $baris)->data()['payment']['method'])->toBe('bank_transfer');

    // 2. metode buku kosong, payment_method pesanan dipakai
    [$pesanan, $baris] = fmsPbDibayar('FULL', ['payment_method' => 'qris'], ['payment_type' => '']);
    expect($baris->metode)->toBeNull()
        ->and(fmsPbBangun($pesanan, $baris)->data()['payment']['method'])->toBe('qris');

    // 3. payment_type pesanan (hasil sinkron Midtrans) didahulukan atas payment_method
    [$pesanan, $baris] = fmsPbDibayar('FULL', ['payment_method' => 'qris'], ['payment_type' => '']);
    $pesanan = fmsPbUbahPesanan($pesanan, ['payment_type' => 'gopay']);
    expect(fmsPbBangun($pesanan, $baris)->data()['payment']['method'])->toBe('gopay');

    // 4. penanda manual/free pada payment_type tidak dianggap metode
    [$pesanan, $baris] = fmsPbDibayar('FULL', [], ['payment_type' => '']);
    $pesanan = fmsPbUbahPesanan($pesanan, ['payment_type' => 'manual']);
    expect(fmsPbBangun($pesanan, $baris)->data()['payment']['method'])->toBe('other');

    // 5. objek transaksi dipakai bila buku kosong
    [$pesanan, $baris] = fmsPbDibayar('FULL', [], ['payment_type' => '']);
    expect(fmsPbBangun($pesanan, $baris, (object) ['payment_type' => 'shopeepay'])->data()['payment']['method'])->toBe('shopeepay');
});

it('method yang tidak memenuhi pola FMS (spasi, simbol, >40 karakter) jatuh ke "other"', function (string $jenis) {
    [$pesanan, $baris] = fmsPbDibayar('FULL', [], ['payment_type' => $jenis]);

    expect(fmsPbBangun($pesanan, $baris)->data()['payment']['method'])->toBe('other');
})->with([
    'ada spasi' => ['e wallet'],
    'ada simbol' => ['bank/transfer'],
    'karakter non-ASCII' => ['kartü'],
]);

it('jadwal: tanggal kalender WIB (YYYY-MM-DD) dari start_time/end_time, keduanya dikirim', function () {
    [$pesanan, $baris] = fmsPbDibayar();
    $pesanan = fmsPbJadwal($pesanan, '2027-02-15 00:30:00', '2027-02-19 23:59:59');

    $program = fmsPbBangun($pesanan, $baris)->data()['registration']['program'];

    expect($program['scheduleId'])->toBe($pesanan->program_schedule_id)
        ->and($program['scheduleStart'])->toBe('2027-02-15')
        ->and($program['scheduleEnd'])->toBe('2027-02-19')
        ->and(array_keys($program))->toBe(['id', 'title', 'scheduleId', 'scheduleStart', 'scheduleEnd']);
});

it('jadwal satu hari (mulai = selesai) dikirim apa adanya', function () {
    [$pesanan, $baris] = fmsPbDibayar();
    $pesanan = fmsPbJadwal($pesanan, '2027-02-15 08:00:00', '2027-02-15 16:00:00');

    $program = fmsPbBangun($pesanan, $baris)->data()['registration']['program'];

    expect($program['scheduleStart'])->toBe('2027-02-15')->and($program['scheduleEnd'])->toBe('2027-02-15');
});

it('tanggal jadwal diturunkan di zona Asia/Jakarta, bukan dari string zona lain', function () {
    [$pesanan, $baris] = fmsPbDibayar();
    $pesanan = fmsPbJadwal($pesanan, '2027-02-14 18:00:00', '2027-02-18 18:00:00');

    $zonaSemula = date_default_timezone_get();

    try {
        // Seolah-olah nilai dibaca dalam UTC: 14 Feb 18:00 UTC = 15 Feb 01:00 WIB (hari pengakuan pendapatan bergeser).
        date_default_timezone_set('UTC');
        $segar = PesanProgram::query()->findOrFail($pesanan->id);
        $program = fmsPbBangun($segar, $baris)->data()['registration']['program'];
    } finally {
        date_default_timezone_set($zonaSemula);
    }

    expect($program['scheduleStart'])->toBe('2027-02-15')->and($program['scheduleEnd'])->toBe('2027-02-19');
});

it('jadwal dihilangkan (kedua kunci) bila belajar mandiri, satu sisi kosong, atau lebih dari 366 hari inklusif', function (?string $mulai, ?string $selesai, array $ubah) {
    [$pesanan, $baris] = fmsPbDibayar();
    $pesanan = fmsPbJadwal($pesanan, $mulai, $selesai, $ubah);

    $program = fmsPbBangun($pesanan, $baris)->data()['registration']['program'];

    expect($program)->not->toHaveKeys(['scheduleStart', 'scheduleEnd'])
        ->and(array_keys($program))->toBe(['id', 'title', 'scheduleId'])
        ->and($program['scheduleId'])->toBe($pesanan->program_schedule_id);
})->with([
    'catatan self-paced bawaan LMS' => ['2027-02-15 00:00:00', '2027-02-19 00:00:00', ['notes' => ProgramSchedule::CATATAN_SELF_PACED]],
    'rentang bawaan LMS 10 tahun' => ['2026-12-20 00:00:00', '2036-12-20 00:00:00', []],
    'tanpa end_time' => ['2027-02-15 00:00:00', null, []],
    'tanpa start_time' => [null, '2027-02-19 00:00:00', []],
    'tanpa keduanya' => [null, null, []],
    '367 hari inklusif' => ['2027-01-01 00:00:00', '2028-01-02 00:00:00', []],
]);

it('jadwal tepat 366 hari inklusif masih dikirim, 365 juga', function (string $selesai) {
    [$pesanan, $baris] = fmsPbDibayar();
    $pesanan = fmsPbJadwal($pesanan, '2027-01-01 00:00:00', $selesai);

    $program = fmsPbBangun($pesanan, $baris)->data()['registration']['program'];

    expect($program['scheduleStart'])->toBe('2027-01-01')->and($program['scheduleEnd'])->toBe(substr($selesai, 0, 10));
})->with([
    '366 hari inklusif' => ['2028-01-01 23:59:59'],
    '365 hari inklusif' => ['2027-12-31 00:00:00'],
]);

it('jadwal terbalik dikirim apa adanya agar FMS menjawab PROGRAM_PERIOD_INVALID (data jadwal keliru di web)', function () {
    [$pesanan, $baris] = fmsPbDibayar();
    $pesanan = fmsPbJadwal($pesanan, '2027-02-19 00:00:00', '2027-02-15 00:00:00');

    $program = fmsPbBangun($pesanan, $baris)->data()['registration']['program'];

    expect($program['scheduleStart'])->toBe('2027-02-19')->and($program['scheduleEnd'])->toBe('2027-02-15');
});

it('scheduleId null bila pesanan tanpa jadwal, dan jadwal yang di-soft-delete tetap dibaca', function () {
    [$pesanan, $baris] = fmsPbDibayar();
    expect(fmsPbBangun($pesanan, $baris)->data()['registration']['program']['scheduleId'])->toBeNull();

    $pesanan = fmsPbJadwal($pesanan, '2027-02-15 00:00:00', '2027-02-19 00:00:00');
    ProgramSchedule::query()->findOrFail($pesanan->program_schedule_id)->delete();

    $program = fmsPbBangun(PesanProgram::query()->findOrFail($pesanan->id), $baris)->data()['registration']['program'];

    expect($program['scheduleStart'])->toBe('2027-02-15');
});

it('nama: spasi dan baris baru dilipat, dipotong 150 karakter, huruf non-Latin utuh', function () {
    [$pesanan, $baris] = fmsPbDibayar();

    $lipat = fmsPbUbahPesanan($pesanan, ['nama' => "  Budi \n\t  Santoso   Núñez  "]);
    expect(fmsPbBangun($lipat, $baris)->data()['registration']['participant']['name'])->toBe('Budi Santoso Núñez');

    $panjang = fmsPbUbahPesanan($pesanan, ['nama' => str_repeat('Abcdefghi ', 30)]);
    $nama = fmsPbBangun($panjang, $baris)->data()['registration']['participant']['name'];
    expect(mb_strlen($nama))->toBeLessThanOrEqual(150)->and($nama)->toStartWith('Abcdefghi Abcdefghi')->and($nama)->not->toEndWith(' ');

    // Potong menurut karakter, bukan byte: tidak ada karakter UTF-8 yang terbelah.
    $unicode = fmsPbUbahPesanan($pesanan, ['nama' => str_repeat('é', 300)]);
    $nama = fmsPbBangun($unicode, $baris)->data()['registration']['participant']['name'];
    expect(mb_strlen($nama))->toBe(150)->and(mb_check_encoding($nama, 'UTF-8'))->toBeTrue();
});

it('nama kurang dari 2 karakter menjadi NEEDS_ADMIN tanpa payload', function (string $nama) {
    [$pesanan, $baris] = fmsPbDibayar();
    $pesanan = fmsPbUbahPesanan($pesanan, ['nama' => $nama]);

    $hasil = fmsPbBangun($pesanan, $baris);

    expect($hasil->siapKirim())->toBeFalse()
        ->and($hasil->json)->toBeNull()
        ->and($hasil->sha256())->toBeNull()
        ->and($hasil->statusAwal())->toBe('NEEDS_ADMIN')
        ->and($hasil->alasan)->toBe(FmsPayloadHasil::NAMA_TIDAK_VALID)
        ->and($hasil->eventId)->toBe('midtrans:'.$pesanan->uuid);
})->with([
    'satu huruf' => ['B'],
    'hanya spasi' => ['     '],
    'spasi di sekitar satu huruf' => ['  B  '],
]);

it('karakter NUL dan UTF-8 rusak dibersihkan sehingga JSON tetap sah', function () {
    [$pesanan, $baris] = fmsPbDibayar();
    $pesanan = fmsPbUbahPesanan($pesanan, ['nama' => "Budi\0 Santoso \xC3\x28 Jaya"]);

    $hasil = fmsPbBangun($pesanan, $baris);

    expect($hasil->siapKirim())->toBeTrue()
        ->and($hasil->data()['registration']['participant']['name'])->not->toContain("\0")
        ->and(mb_check_encoding($hasil->json, 'UTF-8'))->toBeTrue();
});

it('email: huruf kecil, spasi dipangkas, bentuk plus dan subdomain diterima', function (string $mentah, string $diharapkan) {
    [$pesanan, $baris] = fmsPbDibayar();
    $pesanan = fmsPbUbahPesanan($pesanan, ['email' => $mentah]);

    expect(fmsPbBangun($pesanan, $baris)->data()['registration']['participant']['email'])->toBe($diharapkan);
})->with([
    'huruf besar' => ['BUDI@EXAMPLE.COM', 'budi@example.com'],
    'spasi di tepi' => ['  budi@example.com ', 'budi@example.com'],
    'tanda plus' => ['budi+kelas@example.co.id', 'budi+kelas@example.co.id'],
    'subdomain' => ['budi.santoso@mail.kampus.ac.id', 'budi.santoso@mail.kampus.ac.id'],
    'apostrof' => ["o'brien@example.com", "o'brien@example.com"],
]);

it('email tidak sah menjadi NEEDS_ADMIN EMAIL_TIDAK_VALID, tanpa payload, dan pesannya tidak memuat alamat', function (string $email) {
    [$pesanan, $baris] = fmsPbDibayar();
    $pesanan = fmsPbUbahPesanan($pesanan, ['email' => $email]);

    $hasil = fmsPbBangun($pesanan, $baris);

    expect($hasil->siapKirim())->toBeFalse()
        ->and($hasil->json)->toBeNull()
        ->and($hasil->statusAwal())->toBe('NEEDS_ADMIN')
        ->and($hasil->alasan)->toBe(FmsPayloadHasil::EMAIL_TIDAK_VALID)
        ->and($hasil->pesan)->not->toBeEmpty()
        ->and($hasil->pesan)->not->toContain($email === '' ? '@@@' : trim($email));
})->with([
    'tanpa domain' => ['budi'],
    'tanpa TLD' => ['budi@example'],
    'TLD satu huruf' => ['budi@example.c'],
    'dua @' => ['budi@@example.com'],
    'ada spasi di tengah' => ['bu di@example.com'],
    'tanpa nama lokal' => ['@example.com'],
    'titik berurutan' => ['bu..di@example.com'],
    'domain diawali titik' => ['budi@.example.com'],
    'kosong' => [''],
    'lebih dari 200 karakter' => [str_repeat('a', 190).'@example.com'],
]);

it('telepon yang lolos pola FMS dikirim; yang tidak sah dibuang menjadi null tanpa menggagalkan pesanan', function (string $noHp, ?string $diharapkan) {
    [$pesanan, $baris] = fmsPbDibayar();
    $pesanan = fmsPbUbahPesanan($pesanan, ['no_hp' => $noHp]);

    $hasil = fmsPbBangun($pesanan, $baris);

    expect($hasil->siapKirim())->toBeTrue()
        ->and($hasil->data()['registration']['participant']['phone'])->toBe($diharapkan);
})->with([
    'nomor biasa' => ['081234567890', '081234567890'],
    'format internasional' => ['+62 812-3456-7890', '+62 812-3456-7890'],
    'kurung, titik, garis miring' => ['(021) 555.1234/56', '(021) 555.1234/56'],
    'terlalu pendek' => ['1234', null],
    'terlalu panjang' => [str_repeat('1', 31), null],
    'ada huruf' => ['0812-abc-345', null],
    'kosong' => ['', null],
]);

it('instansi kosong menjadi null, teks panjang dipotong 300, spasi di tepi dipangkas', function () {
    [$pesanan, $baris] = fmsPbDibayar();

    foreach (['', '   '] as $kosong) {
        $p = fmsPbUbahPesanan($pesanan, ['instansi' => $kosong]);
        expect(fmsPbBangun($p, $baris)->data()['registration']['participant']['institution'])->toBeNull();
    }

    $p = fmsPbUbahPesanan($pesanan, ['instansi' => null]);
    expect(fmsPbBangun($p, $baris)->data()['registration']['participant']['institution'])->toBeNull();

    $p = fmsPbUbahPesanan($pesanan, ['instansi' => '  '.str_repeat('Instansi ', 60)]);
    expect(mb_strlen(fmsPbBangun($p, $baris)->data()['registration']['participant']['institution']))->toBeLessThanOrEqual(300);
});

it('judul program dilipat satu baris; program yang di-soft-delete tetap terbaca (withTrashed)', function () {
    [$pesanan, $baris] = fmsPbDibayar('FULL', ['id_program' => F::program(1500000, 500000, "Pelatihan  A/B \n Dasar – Lanjut")->id]);

    expect(fmsPbBangun($pesanan, $baris)->data()['registration']['program']['title'])->toBe('Pelatihan A/B Dasar – Lanjut');

    $pesanan->program()->first()->delete();
    $segar = PesanProgram::query()->findOrFail($pesanan->id);

    expect(fmsPbBangun($segar, $baris)->data()['registration']['program']['title'])->toBe('Pelatihan A/B Dasar – Lanjut');
});

it('program tanpa judul menjadi NEEDS_ADMIN DATA_TIDAK_LENGKAP', function () {
    [$pesanan, $baris] = fmsPbDibayar();
    DB::table('programs')->where('id', $pesanan->id_program)->update(['title' => '   ']);

    $hasil = fmsPbBangun(PesanProgram::query()->findOrFail($pesanan->id), $baris);

    expect($hasil->siapKirim())->toBeFalse()->and($hasil->alasan)->toBe(FmsPayloadHasil::DATA_TIDAK_LENGKAP);
});

it('angka tagihan yang tidak sah (total 0, diskon negatif) menjadi NEEDS_ADMIN HARGA_TIDAK_VALID', function (array $kolom) {
    [$pesanan, $baris] = fmsPbDibayar();
    $pesanan = fmsPbUbahPesanan($pesanan, $kolom);

    $hasil = fmsPbBangun($pesanan, $baris);

    expect($hasil->siapKirim())->toBeFalse()->and($hasil->alasan)->toBe(FmsPayloadHasil::HARGA_TIDAK_VALID);
})->with([
    'total tagihan 0' => [['total_tagihan' => 0]],
    'diskon negatif' => [['discount_amount' => -1000]],
]);

it('baris yang bukan DP/penuh Midtrans menjadi NEEDS_ADMIN JENIS_TIDAK_DIDUKUNG', function () {
    [$pesanan, $baris] = fmsPbDibayar('DP');

    $manual = F::layanan()->catat(PesanProgram::query()->findOrFail($pesanan->id), F::data(['jenis' => 'pelunasan', 'nominal' => 1000000]), F::admin());

    $hasil = fmsPbBangun(PesanProgram::query()->findOrFail($pesanan->id), $manual);

    expect($hasil->siapKirim())->toBeFalse()->and($hasil->alasan)->toBe(FmsPayloadHasil::JENIS_TIDAK_DIDUKUNG);
});

it('id pesanan atau id transaksi Midtrans yang tidak memenuhi aturan FMS menjadi NEEDS_ADMIN ID_TIDAK_VALID', function () {
    [$pesanan, $baris] = fmsPbDibayar();

    $uuidRusak = fmsPbUbahPesanan($pesanan, ['uuid' => 'bukan-uuid']);
    expect(fmsPbBangun($uuidRusak, $baris)->alasan)->toBe(FmsPayloadHasil::ID_TIDAK_VALID);

    foreach (['ORDER 123', 'order/123', str_repeat('a', 120)] as $orderId) {
        DB::table('pembayaran_pesanan')->where('id', $baris->id)->update(['midtrans_order_id' => $orderId]);
        $hasil = fmsPbBangun(PesanProgram::query()->findOrFail($pesanan->id), $baris->fresh());

        expect($hasil->siapKirim())->toBeFalse()->and($hasil->alasan)->toBe(FmsPayloadHasil::ID_TIDAK_VALID);
    }
});

it('id dan status transaksi dibaca dari buku; baris lama memakai objek transaksi; tanpa keduanya = NEEDS_ADMIN', function () {
    [$pesanan, $baris] = fmsPbDibayar();
    $idBuku = $baris->midtrans_transaction_id;

    expect(fmsPbBangun($pesanan, $baris)->data()['payment']['midtrans']['transactionId'])->toBe($idBuku);

    // Baris lama (sebelum kolom ada): kosongkan kolomnya.
    DB::table('pembayaran_pesanan')->where('id', $baris->id)->update(['midtrans_transaction_id' => null, 'midtrans_transaction_status' => null]);
    $lama = $baris->fresh();

    $tanpaSumber = fmsPbBangun($pesanan, $lama);
    expect($tanpaSumber->siapKirim())->toBeFalse()
        ->and($tanpaSumber->alasan)->toBe(FmsPayloadHasil::DATA_TIDAK_LENGKAP)
        ->and($tanpaSumber->json)->toBeNull();

    // Kontrak v1.2 (#113) dan K6 Opsi 2: capture hanya dilaporkan bila fraud_status = accept; tidak diketahui, challenge, atau deny = NEEDS_ADMIN (lihat FmsFraudStatusTest).
    $denganObjek = fmsPbBangun($pesanan, $lama, (object) ['transaction_id' => 'trx-susulan-123', 'transaction_status' => 'capture', 'fraud_status' => 'accept'])->data();
    expect($denganObjek['payment']['midtrans']['transactionId'])->toBe('trx-susulan-123')
        ->and($denganObjek['payment']['midtrans']['transactionStatus'])->toBe('capture')
        ->and($denganObjek['payment']['midtrans']['fraudStatus'])->toBe('accept');
});

it('transactionStatus: capture dari buku, settlement bawaan, tebakan kartu kredit = capture, nilai asing diabaikan', function () {
    [$pesanan, $baris] = fmsPbDibayar('FULL', [], ['payment_type' => 'credit_card', 'transaction_status' => 'capture']);
    // Kontrak v1.2: fraud_status tidak disimpan di buku, jadi capture selalu dibangun bersama objek transaksi yang membawanya.
    $objekKartu = FmsFixtures::transaksi($pesanan, ['payment_type' => 'credit_card', 'transaction_status' => 'capture']);
    expect($baris->midtrans_transaction_status)->toBe('capture')
        ->and(fmsPbBangun($pesanan, $baris, $objekKartu)->data()['payment']['midtrans']['transactionStatus'])->toBe('capture');

    // Baris lama kartu kredit tanpa status tersimpan: tebakan capture.
    DB::table('pembayaran_pesanan')->where('id', $baris->id)->update(['midtrans_transaction_status' => null]);
    expect(fmsPbBangun($pesanan, $baris->fresh(), $objekKartu)->data()['payment']['midtrans']['transactionStatus'])->toBe('capture');

    // Status asing dari Midtrans (mis. pending) tidak pernah dikirim; jatuh ke tebakan menurut metode.
    [$pesanan, $baris] = fmsPbDibayar('FULL', [], ['transaction_status' => 'pending']);
    expect($baris->midtrans_transaction_status)->toBe('pending')
        ->and(fmsPbBangun($pesanan, $baris)->data()['payment']['midtrans']['transactionStatus'])->toBe('settlement');
});

it('JSON beku stabil: bangun dua kali menghasilkan byte dan sha256 yang sama, karakter Unicode dan garis miring tidak di-escape', function () {
    [$pesanan, $baris] = fmsPbDibayar('FULL', ['id_program' => F::program(1500000, 500000, 'Pelatihan A/B Dasar – Lanjut')->id, 'nama' => 'Siti Núñez']);

    $a = fmsPbBangun($pesanan, $baris);
    $b = fmsPbBangun(PesanProgram::query()->findOrFail($pesanan->id), $baris->fresh());

    expect($a->json)->toBe($b->json)
        ->and($a->sha256())->toBe($b->sha256())
        ->and($a->sha256())->toBe(hash('sha256', $a->json))
        ->and($a->json)->toContain('"name":"Siti Núñez"')->toContain('A/B Dasar – Lanjut')
        ->and($a->json)->not->toContain('\u00')->not->toContain('\/')
        ->and(json_decode($a->json, true, 512, JSON_THROW_ON_ERROR))->toBe($a->data());
});

it('membaca relasi tanpa lazy loading walau pesanan dimuat tanpa relasi', function () {
    [$pesanan, $baris] = fmsPbDibayar();

    expect($pesanan->relationLoaded('program'))->toBeFalse()
        ->and(fn () => fmsPbBangun($pesanan, $baris))->not->toThrow(Throwable::class)
        ->and($pesanan->relationLoaded('program'))->toBeTrue()
        ->and($pesanan->relationLoaded('schedule'))->toBeTrue()
        ->and($pesanan->relationLoaded('promoCode'))->toBeTrue();
});

it('builder tidak menulis apa pun ke database', function () {
    [$pesanan, $baris] = fmsPbDibayar();
    $sebelum = [DB::table('pesan_programs')->get()->toArray(), DB::table('pembayaran_pesanan')->get()->toArray()];

    DB::enableQueryLog();
    fmsPbBangun($pesanan, $baris);
    $tulis = collect(DB::getQueryLog())->filter(fn (array $q) => preg_match('/^\s*(insert|update|delete)/i', $q['query']) === 1);

    expect($tulis)->toHaveCount(0)
        ->and([DB::table('pesan_programs')->get()->toArray(), DB::table('pembayaran_pesanan')->get()->toArray()])->toEqual($sebelum);
});

it('referral tidak pernah dikirim sebagai kode promo (hanya promo yang memotong harga)', function () {
    [$pesanan, $baris] = fmsPbDibayar();

    expect(fmsPbBangun($pesanan, $baris)->data()['registration']['pricing']['promoCode'])->toBeNull();
});
