<?php

use App\Models\PesanProgram;
use App\Models\Program;
use App\Models\ProgramSchedule;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Validator as BaseValidator;
use Midtrans\Config as MidtransConfig;
use Midtrans\MT_Tests;

require_once __DIR__.'/../../Support/MT_Tests.php';

/**
 * PR-5, temuan S8 dan S9:
 *  - S8: isian terlalu panjang atau tanggal lahir tak masuk akal ditolak dengan pesan validasi
 *    (bukan error 500 / "Data too long" yang menghilangkan pendaftaran).
 *  - S9: parameter Snap memuat expiry yang sama dengan masa reservasi kuota promo/referral.
 */
beforeEach(function () {
    config(['tracking.meta_pixel.enabled' => false]);
    config(['midtrans.server_key' => 'SB-Mid-server-TEST']);
    MidtransConfig::$serverKey = 'SB-Mid-server-TEST';

    // Rule email:rfc,dns butuh jaringan; di test cukup cek format RFC.
    Validator::resolver(fn ($translator, $data, $rules, $messages, $attributes) => new class($translator, $data, $rules, $messages, $attributes) extends BaseValidator
    {
        public function validateEmail($attribute, $value, $parameters)
        {
            return parent::validateEmail($attribute, $value, ['rfc']);
        }
    });

    MT_Tests::reset();
    MT_Tests::$stubHttp = true;
    MT_Tests::$stubHttpStatus = 201;
    MT_Tests::$stubHttpResponse = json_encode(['token' => 'snap-token-uji', 'redirect_url' => 'https://example.test/pay']);
});

afterEach(function () {
    MT_Tests::reset();
});

/** @return array{0: Program, 1: ProgramSchedule} */
function pr5ProgramDaftar(): array
{
    $program = Program::create([
        'title' => 'Program Uji', 'slug' => 'program-uji', 'link' => 'program-uji',
        'harga' => 1000000, 'harga_dp' => 300000, 'content' => 'c',
        'image' => 'i.jpg', 'rundown' => 'r.jpg', 'status' => 'active',
    ]);
    $schedule = ProgramSchedule::create([
        'program_id' => $program->id,
        'start_time' => now()->addDays(10)->format('Y-m-d H:i:s'),
        'end_time' => now()->addDays(11)->format('Y-m-d H:i:s'),
        'quota' => 10, 'status' => 'open',
    ]);

    return [$program, $schedule];
}

function pr5PayloadDaftar(Program $program, ProgramSchedule $schedule, array $extra = []): array
{
    return array_merge([
        'nama' => 'Peserta Uji', 'email' => 'peserta@gmail.com', 'no_hp' => '081234567890',
        'tempat_lahir' => 'Yogyakarta', 'tgl_lahir' => '1995-01-01', 'jenis_kelamin' => 'L',
        'profesi' => 'Guru', 'instansi' => 'SMA 1', 'alamat_ktp' => 'Jl. Uji KTP', 'alamat_domisili' => 'Jl. Uji',
        'pendidikan' => 'S1', 'nama_sekolah' => 'UGM',
        'id_program' => $program->id, 'program_schedule_id' => $schedule->id,
        'harga' => 'FULL', 'payment_method' => 'bank_transfer',
    ], $extra);
}

// ---------------------------------------------------------------------------
// S8
// ---------------------------------------------------------------------------

test('S8: alamat 300 karakter ditolak dengan error validasi (302), pesanan tidak tersimpan dan Snap tidak dipanggil', function () {
    [$program, $schedule] = pr5ProgramDaftar();

    $this->post(route('pesan.program.store'), pr5PayloadDaftar($program, $schedule, [
        'alamat_ktp' => str_repeat('a', 300),
        'alamat_domisili' => str_repeat('b', 300),
    ]))
        ->assertStatus(302)
        ->assertSessionHasErrors(['alamat_ktp', 'alamat_domisili']);

    expect(PesanProgram::count())->toBe(0)
        ->and(MT_Tests::$lastHttpRequest)->toBeNull();
});

test('S8: permintaan AJAX dengan alamat panjang dijawab 422 dengan daftar error, bukan 500', function () {
    [$program, $schedule] = pr5ProgramDaftar();

    $this->postJson(route('pesan.program.store'), pr5PayloadDaftar($program, $schedule, ['alamat_ktp' => str_repeat('a', 300)]))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['alamat_ktp']);

    expect(PesanProgram::count())->toBe(0);
});

test('S8: tahun lahir salah ketik (20255) ditolak dengan error validasi (302)', function () {
    [$program, $schedule] = pr5ProgramDaftar();

    $this->post(route('pesan.program.store'), pr5PayloadDaftar($program, $schedule, ['tgl_lahir' => '20255-01-01']))
        ->assertStatus(302)
        ->assertSessionHasErrors('tgl_lahir');

    expect(PesanProgram::count())->toBe(0)
        ->and(MT_Tests::$lastHttpRequest)->toBeNull();
});

test('S8: tanggal lahir di luar batas masuk akal ditolak', function (string $tanggal) {
    [$program, $schedule] = pr5ProgramDaftar();

    $this->post(route('pesan.program.store'), pr5PayloadDaftar($program, $schedule, ['tgl_lahir' => $tanggal]))
        ->assertSessionHasErrors('tgl_lahir');

    expect(PesanProgram::count())->toBe(0);
})->with([
    'sebelum 1940' => '1939-12-31',
    'tepat 1940-01-01 (batas bawah eksklusif)' => '1940-01-01',
    'hari ini' => fn () => now()->toDateString(),
    'masa depan' => fn () => now()->addYear()->toDateString(),
    'bukan tanggal' => 'bukan-tanggal',
]);

test('S8: setiap isian teks lebih dari 255 karakter ditolak', function (string $kolom) {
    [$program, $schedule] = pr5ProgramDaftar();

    $this->post(route('pesan.program.store'), pr5PayloadDaftar($program, $schedule, [$kolom => str_repeat('x', 256)]))
        ->assertSessionHasErrors($kolom);

    expect(PesanProgram::count())->toBe(0);
})->with(['nama', 'no_hp', 'tempat_lahir', 'jenis_kelamin', 'profesi', 'instansi', 'alamat_ktp', 'alamat_domisili', 'pendidikan', 'nama_sekolah']);

test('S8: email lebih dari 255 karakter ditolak', function () {
    [$program, $schedule] = pr5ProgramDaftar();

    $this->post(route('pesan.program.store'), pr5PayloadDaftar($program, $schedule, ['email' => str_repeat('a', 250).'@gmail.com']))
        ->assertSessionHasErrors('email');

    expect(PesanProgram::count())->toBe(0);
});

test('S8: isian bukan teks (array) ditolak, bukan error 500', function () {
    [$program, $schedule] = pr5ProgramDaftar();

    $this->post(route('pesan.program.store'), pr5PayloadDaftar($program, $schedule, ['nama' => ['a', 'b']]))
        ->assertSessionHasErrors('nama');

    expect(PesanProgram::count())->toBe(0);
});

test('S8: data valid, termasuk alamat tepat 255 karakter dan lahir 1940-01-02, tersimpan', function () {
    [$program, $schedule] = pr5ProgramDaftar();
    $alamat = str_repeat('j', 255);

    $this->post(route('pesan.program.store'), pr5PayloadDaftar($program, $schedule, [
        'alamat_ktp' => $alamat, 'alamat_domisili' => $alamat, 'tgl_lahir' => '1940-01-02',
    ]))
        ->assertStatus(302)
        ->assertSessionHasNoErrors();

    $order = PesanProgram::firstOrFail();
    expect($order->alamat_ktp)->toBe($alamat)
        ->and((string) $order->tgl_lahir)->toStartWith('1940-01-02')
        ->and($order->snap_token)->toBe('snap-token-uji');
});

test('S8: formulir pendaftaran membatasi panjang isian di browser (maxlength 255)', function () {
    pr5ProgramDaftar();

    $html = $this->get(route('mendaftar.program', 'program-uji'))->assertOk()->getContent();

    foreach (['nama' => 'input', 'tempat_lahir' => 'input', 'email' => 'input', 'alamat_ktp' => 'textarea', 'alamat_domisili' => 'textarea', 'nama_sekolah' => 'input', 'profesi' => 'input', 'instansi' => 'input'] as $nama => $tag) {
        expect($html)->toMatch('/<'.$tag.'[^>]*name="'.$nama.'"[^>]*maxlength="255"/s', "Field {$nama} harus punya maxlength=255");
    }
    expect($html)->toMatch('/<input[^>]*name="tgl_lahir"[^>]*min="1940-01-02"[^>]*max="'.now()->subDay()->toDateString().'"/s');
});

test('S8: pesan error isian terlalu panjang berbahasa Indonesia dengan nama label formulir (JSON 422)', function () {
    [$program, $schedule] = pr5ProgramDaftar();

    $respons = $this->postJson(route('pesan.program.store'), pr5PayloadDaftar($program, $schedule, [
        'alamat_ktp' => str_repeat('a', 256),
        'nama' => str_repeat('n', 256),
        'nama_sekolah' => str_repeat('s', 256),
    ]))->assertStatus(422);

    $respons->assertJsonPath('errors.alamat_ktp.0', 'Alamat KTP maksimal 255 karakter.')
        ->assertJsonPath('errors.nama.0', 'Nama Lengkap maksimal 255 karakter.')
        ->assertJsonPath('errors.nama_sekolah.0', 'Sekolah / Universitas maksimal 255 karakter.');

    // Tidak ada nama kolom mentah atau kalimat Inggris bawaan di pesan yang ditambahkan S8.
    expect(implode(' ', Arr::flatten($respons->json('errors'))))->not->toContain('alamat_ktp')->not->toContain('may not be greater');
});

test('S8: pesan error email terlalu panjang berbahasa Indonesia', function () {
    [$program, $schedule] = pr5ProgramDaftar();

    $respons = $this->postJson(route('pesan.program.store'), pr5PayloadDaftar($program, $schedule, [
        'email' => str_repeat('a', 250).'@gmail.com',
    ]))->assertStatus(422);

    expect($respons->json('errors.email'))->toContain('Email maksimal 255 karakter.');
});

test('S8: pesan error tanggal lahir berbahasa Indonesia, bukan "The tgl lahir field must match the format"', function (string $tanggal, string $pesan) {
    [$program, $schedule] = pr5ProgramDaftar();

    $respons = $this->postJson(route('pesan.program.store'), pr5PayloadDaftar($program, $schedule, ['tgl_lahir' => $tanggal]))
        ->assertStatus(422);

    $respons->assertJsonPath('errors.tgl_lahir.0', $pesan);
    expect(implode(' ', Arr::flatten($respons->json('errors'))))->not->toContain('tgl')->not->toContain('The ');
})->with([
    'tahun salah ketik (20255)' => ['20255-01-01', 'Tanggal Lahir tidak valid. Pilih tanggal dari kalender atau tulis dengan format tahun-bulan-tanggal (contoh: 1995-01-31).'],
    'bukan tanggal' => ['bukan-tanggal', 'Tanggal Lahir tidak valid. Pilih tanggal dari kalender atau tulis dengan format tahun-bulan-tanggal (contoh: 1995-01-31).'],
    'sebelum 1940' => ['1939-12-31', 'Tanggal Lahir harus setelah 1 Januari 1940.'],
    'tepat 1940-01-01' => ['1940-01-01', 'Tanggal Lahir harus setelah 1 Januari 1940.'],
    'masa depan' => [fn () => now()->addYear()->toDateString(), 'Tanggal Lahir harus sebelum hari ini.'],
]);

test('S8: pesan error isian bukan teks berbahasa Indonesia', function () {
    [$program, $schedule] = pr5ProgramDaftar();

    $this->postJson(route('pesan.program.store'), pr5PayloadDaftar($program, $schedule, ['nama' => ['a', 'b']]))
        ->assertStatus(422)
        ->assertJsonPath('errors.nama.0', 'Nama Lengkap harus berupa teks.');
});

test('S8: pesan error tampil di halaman formulir (alur tanpa JavaScript) dalam Bahasa Indonesia', function () {
    [$program, $schedule] = pr5ProgramDaftar();

    $this->from(route('mendaftar.program', 'program-uji'))
        ->post(route('pesan.program.store'), pr5PayloadDaftar($program, $schedule, ['alamat_ktp' => str_repeat('a', 300), 'tgl_lahir' => '20255-01-01']))
        ->assertRedirect(route('mendaftar.program', 'program-uji'));

    $this->followingRedirects()
        ->from(route('mendaftar.program', 'program-uji'))
        ->post(route('pesan.program.store'), pr5PayloadDaftar($program, $schedule, ['alamat_ktp' => str_repeat('a', 300), 'tgl_lahir' => '20255-01-01']))
        ->assertOk()
        ->assertSee('Alamat KTP maksimal 255 karakter.')
        ->assertSee('Tanggal Lahir tidak valid.', false);
});

test('S8: JavaScript formulir menampilkan pesan error dari server (data.errors) lewat SweetAlert', function () {
    pr5ProgramDaftar();

    $html = $this->get(route('mendaftar.program', 'program-uji'))->assertOk()->getContent();

    expect($html)->toContain('Object.values(data.errors).flat().join(')
        ->and($html)->toContain("title: 'Gagal'");
});

test('S8: alamat KTP lebih dari 200 karakter dikirim ke Midtrans dipotong 200 karakter, alamat di database tetap utuh', function () {
    [$program, $schedule] = pr5ProgramDaftar();
    $alamat = substr(str_repeat('Jl. Kenanga Indah No. 7 RT 02 RW 05 Kel. Sukamaju Kec. Cilodong, ', 5), 0, 255);
    expect(strlen($alamat))->toBe(255);

    $this->postJson(route('pesan.program.store'), pr5PayloadDaftar($program, $schedule, ['alamat_ktp' => $alamat, 'alamat_domisili' => $alamat]))->assertOk();

    $terkirim = MT_Tests::$lastHttpRequest['data_hash']['customer_details']['billing_address']['address'];
    expect(strlen($terkirim))->toBeLessThanOrEqual(200)
        ->and($terkirim)->toBe(rtrim(substr($alamat, 0, 200)))
        ->and($terkirim)->not->toEndWith('...');

    $order = PesanProgram::firstOrFail();
    expect($order->alamat_ktp)->toBe($alamat)
        ->and($order->alamat_domisili)->toBe($alamat);
});

test('S8: alamat 255 karakter tanpa spasi dipotong tepat 200 karakter untuk Midtrans', function () {
    [$program, $schedule] = pr5ProgramDaftar();

    $this->postJson(route('pesan.program.store'), pr5PayloadDaftar($program, $schedule, ['alamat_ktp' => str_repeat('k', 255)]))->assertOk();

    expect(MT_Tests::$lastHttpRequest['data_hash']['customer_details']['billing_address']['address'])->toBe(str_repeat('k', 200))
        ->and(PesanProgram::firstOrFail()->alamat_ktp)->toBe(str_repeat('k', 255));
});

test('S8: alamat sampai 200 karakter dikirim ke Midtrans apa adanya', function (int $panjang) {
    [$program, $schedule] = pr5ProgramDaftar();
    $alamat = str_repeat('a', $panjang);

    $this->postJson(route('pesan.program.store'), pr5PayloadDaftar($program, $schedule, ['alamat_ktp' => $alamat]))->assertOk();

    expect(MT_Tests::$lastHttpRequest['data_hash']['customer_details']['billing_address']['address'])->toBe($alamat);
})->with([10, 199, 200]);

test('S8: tidak ada alamat di parameter Snap yang melebihi 200 karakter (billing maupun shipping)', function () {
    [$program, $schedule] = pr5ProgramDaftar();

    $this->postJson(route('pesan.program.store'), pr5PayloadDaftar($program, $schedule, [
        'alamat_ktp' => str_repeat('k', 255), 'alamat_domisili' => str_repeat('d', 255),
    ]))->assertOk();

    $semuaAlamat = [];
    array_walk_recursive(MT_Tests::$lastHttpRequest['data_hash']['customer_details'], function ($nilai, $kunci) use (&$semuaAlamat) {
        if ($kunci === 'address') {
            $semuaAlamat[] = $nilai;
        }
    });

    expect($semuaAlamat)->not->toBeEmpty();
    foreach ($semuaAlamat as $alamat) {
        expect(strlen($alamat))->toBeLessThanOrEqual(200);
    }
});

// ---------------------------------------------------------------------------
// S9
// ---------------------------------------------------------------------------

test('S9: parameter Snap memuat expiry 24 jam secara bawaan', function () {
    [$program, $schedule] = pr5ProgramDaftar();

    $this->postJson(route('pesan.program.store'), pr5PayloadDaftar($program, $schedule))->assertOk();

    expect(MT_Tests::$lastHttpRequest['data_hash']['expiry'])->toBe(['unit' => 'hour', 'duration' => 24]);
});

test('S9: expiry Snap mengikuti config payment.promo_reservation_hours', function () {
    config(['payment.promo_reservation_hours' => 12]);
    [$program, $schedule] = pr5ProgramDaftar();

    $this->postJson(route('pesan.program.store'), pr5PayloadDaftar($program, $schedule))->assertOk();

    expect(MT_Tests::$lastHttpRequest['data_hash']['expiry'])->toBe(['unit' => 'hour', 'duration' => 12]);
});

test('S9: reservasi dimatikan (jam 0) tetap mengirim expiry yang valid (24 jam)', function () {
    config(['payment.promo_reservation_hours' => 0]);
    [$program, $schedule] = pr5ProgramDaftar();

    $this->postJson(route('pesan.program.store'), pr5PayloadDaftar($program, $schedule))->assertOk();

    expect(MT_Tests::$lastHttpRequest['data_hash']['expiry'])->toBe(['unit' => 'hour', 'duration' => 24]);
});
