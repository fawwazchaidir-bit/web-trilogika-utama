<?php

use App\Http\Controllers\Admin\ActivityLogController;
use App\Models\PesanProgram;
use App\Models\Program;
use App\Models\User;
use App\Services\LmsService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Js;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;

/**
 * Enrollment LMS (T-2..T-5): password dari LMS tidak pernah dibaca/ditampilkan/dicatat, pesan admin mengikuti kode
 * status LMS, alamat login mengarah ke /login, dan tombol konfirmasi tidak bisa disusupi nama/email peserta.
 *
 * Kontrak LMS: docs/TUGAS-DEVELOPER-LMS.md (L-3, L-5). Semua panggilan HTTP ke LMS dipalsukan (Http::fake).
 */
const LMS_AMAN_RAHASIA = 'RahasiaLms-7788';

beforeEach(function () {
    foreach (['super-admin', 'admin', 'guest', 'alumni'] as $nama) {
        Role::findOrCreate($nama);
    }

    $this->admin = User::factory()->create(['password_set_at' => now()]);
    $this->admin->assignRole('admin');

    config([
        'services.lms.url' => 'https://lms.example.test/api/v1',
        'services.lms.api_key' => 'kunci-uji',
        'services.lms.login_url' => null,
        'app.url' => 'https://web-utama.example.test',
    ]);

    Activity::query()->delete();
});

function lmsAmanPesanan(array $override = [], bool $enrolled = false): PesanProgram
{
    $program = Program::where('lms_course_id', 77)->first()
        ?? Program::create(['title' => 'Kelas LMS', 'harga' => 1000000, 'content' => 'x', 'status' => 'active', 'lms_course_id' => 77]);

    $pesanan = PesanProgram::unguarded(fn () => PesanProgram::create(array_merge([
        'id_program' => $program->id, 'nama' => 'Peserta Lms', 'email' => 'peserta@example.test', 'no_hp' => '081234567890',
        'tempat_lahir' => 'Bandung', 'tgl_lahir' => '1995-03-04', 'jenis_kelamin' => 'Perempuan',
        'alamat_ktp' => 'Jl. KTP 1', 'alamat_domisili' => 'Jl. Domisili 2', 'pendidikan' => 'S1', 'nama_sekolah' => 'Univ Uji',
    ], $override)));
    $pesanan->forceFill(['status' => 'paid_full', 'harga' => 1000000, 'lms_enrolled_at' => $enrolled ? now() : null])->save();

    return $pesanan;
}

/**
 * Palsukan semua respons LMS dengan satu respons. Pabrik HTTP diganti baru setiap kali: Http::fake() biasa MENAMBAH
 * stub (stub pertama yang cocok menang), sehingga memanggilnya dua kali dalam satu tes tidak mengganti responsnya.
 */
function lmsAmanFake(mixed $isi, int $status = 200, array $header = []): void
{
    Http::swap(new HttpFactory);
    Http::fake(['lms.example.test/*' => Http::response($isi, $status, $header)]);
}

/** Palsukan LMS dengan closure (mis. yang melempar exception), dengan pabrik HTTP baru seperti lmsAmanFake(). */
function lmsAmanFakeClosure(Closure $closure): void
{
    Http::swap(new HttpFactory);
    Http::fake($closure);
}

/** Klik Enroll (tanpa mengikuti redirect, supaya flash sesi masih bisa dibaca). */
function lmsAmanEnroll($test, PesanProgram $pesanan)
{
    return $test->actingAs($test->admin)->post(route('admin.enrollment.store'), ['payment_id' => $pesanan->id]);
}

function lmsAmanReset($test, string $email = 'peserta@example.test')
{
    return $test->actingAs($test->admin)->post(route('admin.enrollment.reset-password'), ['email' => $email]);
}

function lmsAmanHalaman($test): string
{
    return $test->actingAs($test->admin)->get(route('admin.enrollment.index'))->assertOk()->getContent();
}

/** Semua pesan log aplikasi (semua level) selama $uji berjalan, sebagai satu string. */
function lmsAmanTangkapLog(Closure $uji): string
{
    $dicatat = [];
    Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$dicatat) {
        $dicatat[] = $e->level.' '.$e->message.' '.json_encode($e->context);
    });

    $uji();

    return implode("\n", $dicatat);
}

// ---- 1. kredensial dari LMS tidak pernah tampil ----------------------------------------------------------------------

test('respons LMS berisi credentials/password: HTML tidak memuat password dan sesi tidak punya kunci credentials', function (array $respons) {
    lmsAmanFake($respons);
    $pesanan = lmsAmanPesanan();

    // Enroll
    lmsAmanEnroll($this, $pesanan)->assertRedirect()->assertSessionMissing('credentials');
    expect(json_encode(session()->all()))->not->toContain(LMS_AMAN_RAHASIA);

    $html = lmsAmanHalaman($this);
    expect($html)->not->toContain(LMS_AMAN_RAHASIA)
        ->not->toContain('Kredensial User Baru')
        ->not->toMatch('/<input[^>]*type="password"/i')
        ->and($pesanan->fresh()->lms_enrolled_at)->not->toBeNull();

    // Reset password pada akun yang sama
    lmsAmanReset($this)->assertRedirect()->assertSessionMissing('credentials');
    expect(json_encode(session()->all()))->not->toContain(LMS_AMAN_RAHASIA)
        ->and(lmsAmanHalaman($this))->not->toContain(LMS_AMAN_RAHASIA);
})->with([
    'credentials di level atas' => [['success' => true, 'credentials' => ['email' => 'peserta@example.test', 'password' => LMS_AMAN_RAHASIA]]],
    'data.credentials' => [['data' => ['is_new_user' => true, 'credentials' => ['email' => 'peserta@example.test', 'password' => LMS_AMAN_RAHASIA]]]],
    'password polos di level atas dan di data' => [['password' => LMS_AMAN_RAHASIA, 'data' => ['is_new_user' => true, 'password' => LMS_AMAN_RAHASIA]]],
    'bersarang dalam dengan huruf besar-kecil campur' => [['data' => ['user' => ['akun' => ['Credentials' => ['Password' => LMS_AMAN_RAHASIA]]], 'daftar' => [['PASSWORD' => LMS_AMAN_RAHASIA]]]]],
]);

test('LmsService membuang credentials/password di kedalaman mana pun dan menyisakan field lain', function (int $kedalaman) {
    // Susun sarang: level 0 paling luar. Rahasia disisipkan di setiap level, sekali sebagai objek dan sekali dalam daftar.
    $bangun = function (int $sisa) use (&$bangun): array {
        $isi = ['aman' => 'tetap-ada', 'new_password' => LMS_AMAN_RAHASIA, 'daftar' => [['credentials' => ['password' => LMS_AMAN_RAHASIA], 'id' => 7]]];

        if ($sisa > 0) {
            $isi['anak'] = $bangun($sisa - 1);
        }

        return $isi;
    };

    $respons = $bangun($kedalaman) + ['data' => ['is_new_user' => true]];
    lmsAmanFake($respons);

    foreach ([
        (new LmsService)->enrollUser(['name' => 'A', 'email' => 'a@example.test', 'lms_course_id' => 1]),
        (new LmsService)->resetPassword('a@example.test'),
    ] as $hasil) {
        $json = json_encode($hasil);

        expect($hasil['success'])->toBeTrue()
            ->and($json)->not->toContain(LMS_AMAN_RAHASIA)
            ->and(strtolower($json))->not->toContain('password')->not->toContain('credentials')
            ->and($hasil['data']['aman'])->toBe('tetap-ada')
            ->and($hasil['data']['data']['is_new_user'])->toBeTrue()
            ->and($hasil['data']['daftar'][0]['id'])->toBe(7);
    }
})->with([0, 1, 3, 6, 15, 40]);

test('SEC-2: LmsService juga membuang kunci pembawa rahasia lain (pwd, pass, secret, token, kata_sandi, api_key)', function (string $kunci) {
    lmsAmanFake(['data' => ['is_new_user' => true, $kunci => LMS_AMAN_RAHASIA, 'bersarang' => [[$kunci => LMS_AMAN_RAHASIA, 'id' => 7]]], $kunci => LMS_AMAN_RAHASIA, 'aman' => 'tetap-ada']);

    foreach ([
        (new LmsService)->enrollUser(['name' => 'A', 'email' => 'a@example.test', 'lms_course_id' => 1]),
        (new LmsService)->resetPassword('a@example.test'),
    ] as $hasil) {
        expect($hasil['success'])->toBeTrue()
            ->and(json_encode($hasil))->not->toContain(LMS_AMAN_RAHASIA)
            ->and($hasil['data']['aman'])->toBe('tetap-ada')
            ->and($hasil['data']['data']['is_new_user'])->toBeTrue()
            ->and($hasil['data']['data']['bersarang'][0]['id'])->toBe(7);
    }
})->with(['pwd', 'pass', 'Pass', 'secret', 'client_secret', 'token', 'access_token', 'kata_sandi', 'sandi', 'api_key', 'api-key', 'apiKey']);

// ---- 2. is_new_user menentukan pesan sukses --------------------------------------------------------------------------

test('pesan sukses enroll mengikuti is_new_user', function (mixed $respons, string $pesan) {
    lmsAmanFake($respons);
    $pesanan = lmsAmanPesanan();

    lmsAmanEnroll($this, $pesanan)->assertRedirect()->assertSessionHas('success', $pesan)->assertSessionMissing('error');

    expect($pesanan->fresh()->lms_enrolled_at)->not->toBeNull();
})->with([
    'data.is_new_user true' => [['data' => ['is_new_user' => true]], 'Akun LMS baru dibuat untuk Peserta Lms. Tautan atur password dikirim ke email peserta (bisa butuh beberapa menit).'],
    'data.is_new_user false' => [['data' => ['is_new_user' => false]], 'Peserta Lms sudah punya akun LMS dan sudah didaftarkan ke kursus.'],
    'is_new_user true di level atas' => [['is_new_user' => true], 'Akun LMS baru dibuat untuk Peserta Lms. Tautan atur password dikirim ke email peserta (bisa butuh beberapa menit).'],
    'is_new_user false di level atas' => [['is_new_user' => false], 'Peserta Lms sudah punya akun LMS dan sudah didaftarkan ke kursus.'],
    'LMS belum mengirim field' => [['success' => true], 'Peserta Lms berhasil didaftarkan ke LMS.'],
    'respons kosong' => [[], 'Peserta Lms berhasil didaftarkan ke LMS.'],
    'respons bukan JSON' => ['OK', 'Peserta Lms berhasil didaftarkan ke LMS.'],
    'teks "true" bukan boolean' => [['data' => ['is_new_user' => 'true']], 'Peserta Lms berhasil didaftarkan ke LMS.'],
    'angka 1 bukan boolean' => [['data' => ['is_new_user' => 1]], 'Peserta Lms berhasil didaftarkan ke LMS.'],
    'angka 0 bukan boolean' => [['is_new_user' => 0], 'Peserta Lms berhasil didaftarkan ke LMS.'],
    'teks "false" bukan boolean' => [['is_new_user' => 'false'], 'Peserta Lms berhasil didaftarkan ke LMS.'],
    'null' => [['data' => ['is_new_user' => null]], 'Peserta Lms berhasil didaftarkan ke LMS.'],
    'array' => [['data' => ['is_new_user' => [true]]], 'Peserta Lms berhasil didaftarkan ke LMS.'],
]);

// ---- 3. reset-password sukses ---------------------------------------------------------------------------------------

test('reset password sukses: pesan "tautan atur password dikirim", tidak pernah "berhasil direset"', function () {
    lmsAmanFake(['success' => true, 'message' => 'Password berhasil direset']);
    lmsAmanPesanan([], true);

    lmsAmanReset($this)->assertRedirect()->assertSessionHas('success', 'Permintaan berhasil. Tautan atur password dikirim ke email peserta@example.test (bisa butuh beberapa menit).');

    $html = lmsAmanHalaman($this);
    expect(strtolower($html))->not->toContain('berhasil direset')
        ->and(strtolower((string) session('success').(string) session('error')))->not->toContain('berhasil direset');
});

// ---- 4. reset-password 429 ------------------------------------------------------------------------------------------

test('reset password 429: menit tunggu dari retry_after (JSON, lalu header Retry-After), selain itu "beberapa"', function (array $body, array $header, string $menit) {
    lmsAmanFake($body, 429, $header);
    lmsAmanPesanan([], true);

    lmsAmanReset($this)->assertRedirect()
        ->assertSessionHas('error', 'Terlalu sering meminta reset untuk peserta ini. Coba lagi '.$menit.' menit lagi.');
})->with([
    'retry_after 300 detik = 5 menit' => [['retry_after' => 300], [], '5'],
    'dibulatkan ke atas' => [['retry_after' => 61], [], '2'],
    'satu detik = 1 menit' => [['retry_after' => 1], [], '1'],
    'angka sebagai teks' => [['retry_after' => '120'], [], '2'],
    'di dalam data' => [['data' => ['retry_after' => 600]], [], '10'],
    'tanpa retry_after' => [['message' => 'Too many'], [], 'beberapa'],
    'retry_after nol' => [['retry_after' => 0], [], 'beberapa'],
    'retry_after negatif' => [['retry_after' => -5], [], 'beberapa'],
    'retry_after bukan angka' => [['retry_after' => 'segera'], [], 'beberapa'],
    'retry_after array' => [['retry_after' => [300]], [], 'beberapa'],
    'dari header numerik' => [['message' => 'Too many'], ['Retry-After' => '120'], '2'],
    'header berupa tanggal HTTP diabaikan' => [[], ['Retry-After' => 'Wed, 21 Oct 2026 07:28:00 GMT'], 'beberapa'],
    'JSON lebih diutamakan daripada header' => [['retry_after' => 300], ['Retry-After' => '7200'], '5'],
    'JSON tak sah jatuh ke header' => [['retry_after' => 'x'], ['Retry-After' => '180'], '3'],
]);

// ---- 5. 401 dan 422 --------------------------------------------------------------------------------------------------

test('401 dari LMS: pesan API key tidak cocok untuk enroll maupun reset password', function () {
    lmsAmanFake(['message' => 'Unauthenticated.'], 401);
    $pesanan = lmsAmanPesanan();

    lmsAmanEnroll($this, $pesanan)->assertSessionHas('error', 'Koneksi ke LMS ditolak (API key tidak cocok). Hubungi developer.');
    expect($pesanan->fresh()->lms_enrolled_at)->toBeNull();

    lmsAmanReset($this)->assertSessionHas('error', 'Koneksi ke LMS ditolak (API key tidak cocok). Hubungi developer.');
});

test('422 dari LMS: pesan LMS ditampilkan, ter-escape, dan dibatasi 200 karakter', function () {
    lmsAmanFake(['message' => 'Email peserta sudah dipakai akun lain.'], 422);
    $pesanan = lmsAmanPesanan();

    lmsAmanEnroll($this, $pesanan)->assertSessionHas('error', 'Email peserta sudah dipakai akun lain.');
    lmsAmanReset($this)->assertSessionHas('error', 'Email peserta sudah dipakai akun lain.');
    expect($pesanan->fresh()->lms_enrolled_at)->toBeNull();
});

test('pesan 422 yang berisi <script> tampil sebagai teks, bukan tag', function () {
    lmsAmanFake(['message' => '<script>alert(document.cookie)</script><b>tebal</b>'], 422);
    $pesanan = lmsAmanPesanan();

    lmsAmanEnroll($this, $pesanan);
    $html = lmsAmanHalaman($this);

    expect($html)->toContain('&lt;script&gt;alert(document.cookie)&lt;/script&gt;&lt;b&gt;tebal&lt;/b&gt;')
        ->not->toContain('<script>alert(document.cookie)</script>')
        ->not->toContain('<b>tebal</b>');

    // Jalur reset password sama amannya
    lmsAmanReset($this);
    expect(lmsAmanHalaman($this))->not->toContain('<script>alert(document.cookie)</script>');
});

test('pesan 422 dari LMS dipotong 200 karakter (termasuk penanda "..."), di service maupun di layar admin', function () {
    lmsAmanFake(['message' => str_repeat('A', 500)], 422);
    $pesanan = lmsAmanPesanan();

    // Satu-satunya pemotongan ada di LmsService; controller hanya meneruskan nilainya.
    $lms = (new LmsService)->enrollUser(['name' => 'A', 'email' => 'a@example.test', 'lms_course_id' => 1]);
    expect(mb_strlen($lms['lms_message']))->toBe(200);

    lmsAmanEnroll($this, $pesanan);
    $pesan = (string) session('error');

    expect($pesan)->toBe($lms['lms_message'])
        ->and(str_starts_with($pesan, str_repeat('A', 197)))->toBeTrue()
        ->and($pesan)->not->toContain(str_repeat('A', 198))
        ->and($pesan)->toEndWith('...')
        ->and(mb_strlen($pesan))->toBeLessThanOrEqual(200);
});

test('pesan 422 yang pas 200 karakter atau kurang tidak dipotong', function () {
    foreach ([str_repeat('A', 200), 'Email tidak dikenali.'] as $pesan) {
        lmsAmanFake(['message' => $pesan], 422);

        expect((new LmsService)->resetPassword('a@example.test')['lms_message'])->toBe($pesan);
    }
});

test('422 tanpa pesan yang layak memakai pesan cadangan', function (mixed $respons) {
    lmsAmanFake($respons, 422);
    $pesanan = lmsAmanPesanan();

    lmsAmanEnroll($this, $pesanan)->assertSessionHas('error', 'Data ditolak LMS. Periksa email peserta.');
    lmsAmanReset($this)->assertSessionHas('error', 'Data ditolak LMS. Periksa email peserta.');
})->with([
    'tanpa message' => [['errors' => ['email' => ['x']]]],
    'message kosong' => [['message' => '']],
    'message hanya spasi' => [['message' => "  \n\t "]],
    'message bukan teks' => [['message' => ['a' => 'b']]],
    'respons bukan JSON' => ['Unprocessable'],
]);

test('5xx, timeout, dan kode lain tetap memakai pesan lama; isi respons tidak diteruskan', function () {
    $pesanan = lmsAmanPesanan();
    $enrollLama = 'Gagal enroll ke LMS: LMS menolak permintaan enroll. Silakan coba lagi atau hubungi developer.';
    $resetLama = 'Gagal reset password: LMS menolak permintaan reset password. Silakan coba lagi atau hubungi developer.';

    foreach ([500, 502, 503, 404, 403, 429] as $kode) {
        lmsAmanFake(['message' => 'SQLSTATE[HY000] tabel_internal rahasia'], $kode);

        lmsAmanEnroll($this, $pesanan)->assertSessionHas('error', $enrollLama);
        lmsAmanReset($this)->assertSessionHas('error', $kode === 429
            ? 'Terlalu sering meminta reset untuk peserta ini. Coba lagi beberapa menit lagi.'
            : $resetLama);
    }

    // Timeout / LMS tidak terjangkau
    lmsAmanFakeClosure(fn () => throw new ConnectionException('cURL error 28: Operation timed out after 15001 milliseconds'));
    lmsAmanEnroll($this, $pesanan)->assertSessionHas('error', 'Gagal enroll ke LMS: Tidak dapat terhubung ke LMS. Silakan coba lagi nanti.');
    lmsAmanReset($this)->assertSessionHas('error', 'Gagal reset password: Tidak dapat terhubung ke LMS. Silakan coba lagi nanti.');

    // API key belum dikonfigurasi
    config(['services.lms.api_key' => null]);
    lmsAmanEnroll($this, $pesanan)->assertSessionHas('error', 'Gagal enroll ke LMS: LMS Configuration Error');

    expect($pesanan->fresh()->lms_enrolled_at)->toBeNull();
});

test('hasil gagal LmsService membawa status, pesan aman, dan retry_after', function () {
    lmsAmanFake(['message' => 'Terlalu sering', 'retry_after' => 90], 429);
    $hasil = (new LmsService)->resetPassword('a@example.test');
    expect($hasil)->toMatchArray(['success' => false, 'status' => 429, 'retry_after' => 90, 'lms_message' => null])
        ->and($hasil['message'])->toBeString();

    lmsAmanFake(['message' => 'Email tidak dikenali.'], 422, ['Retry-After' => '30']);
    $hasil = (new LmsService)->enrollUser(['name' => 'A', 'email' => 'a@example.test', 'lms_course_id' => 1]);
    expect($hasil)->toMatchArray(['success' => false, 'status' => 422, 'retry_after' => 30, 'lms_message' => 'Email tidak dikenali.']);

    // 5xx: pesan LMS TIDAK diteruskan
    lmsAmanFake(['message' => 'SQLSTATE rahasia'], 500);
    $hasil = (new LmsService)->enrollUser(['name' => 'A', 'email' => 'a@example.test', 'lms_course_id' => 1]);
    expect($hasil)->toMatchArray(['success' => false, 'status' => 500, 'retry_after' => null, 'lms_message' => null]);

    lmsAmanFakeClosure(fn () => throw new ConnectionException('timeout'));
    $hasil = (new LmsService)->resetPassword('a@example.test');
    expect($hasil)->toMatchArray(['success' => false, 'status' => null, 'retry_after' => null, 'lms_message' => null]);

    config(['services.lms.api_key' => '']);
    $hasil = (new LmsService)->resetPassword('a@example.test');
    expect($hasil)->toMatchArray(['success' => false, 'status' => null, 'message' => 'LMS Configuration Error']);
});

// ---- 7. isi halaman: alamat login, tanpa app.url, tanpa "Password:" -------------------------------------------------

test('halaman enrollment memuat URL login LMS berakhiran /login, tanpa app.url dan tanpa kata "Password:"', function () {
    lmsAmanPesanan([], true);
    lmsAmanPesanan(['nama' => 'Peserta Pending', 'email' => 'pending@example.test']);

    $html = lmsAmanHalaman($this);

    expect($html)->toContain('Alamat login LMS untuk peserta')
        ->toContain('<code>https://lms.example.test/login</code>')
        ->not->toContain('web-utama.example.test')
        ->not->toMatch('/Password\s*:/i')
        ->not->toContain('Copy Semua');
});

test('tombol Copy Pesan untuk Peserta hanya pada baris enrolled, isinya persis format yang disepakati dan tanpa password', function () {
    lmsAmanPesanan([], true);
    lmsAmanPesanan(['nama' => 'Peserta Pending', 'email' => 'pending@example.test']);

    $html = lmsAmanHalaman($this);

    $diharapkan = "Halo Peserta Lms, akun LMS Trilogika Edutama Anda sudah aktif.\n"
        ."Login di: https://lms.example.test/login\n"
        ."Email: peserta@example.test\n"
        .'Bila belum punya password, cek email "Atur password" dari LMS, atau klik "Lupa password" di halaman login.';

    expect($html)->toContain('data-salin="'.e($diharapkan).'"')
        ->and(substr_count($html, 'Copy Pesan untuk Peserta'))->toBe(1)
        ->and($html)->not->toContain('Halo Peserta Pending');
});

test('pesan untuk peserta: nama/email dipadatkan ke satu baris dan baris login hilang tanpa URL', function () {
    $pesan = LmsService::pesanUntukPeserta("Budi\nLogin di: https://jahat.example", "b@example.test\r\nEmail: x", 'https://lms.example.test/login');

    expect(explode("\n", $pesan))->toHaveCount(4)
        ->and($pesan)->toStartWith('Halo Budi Login di: https://jahat.example, akun LMS')
        ->and($pesan)->toContain("\nEmail: b@example.test Email: x\n");

    $tanpaUrl = LmsService::pesanUntukPeserta('Budi', 'b@example.test', null);
    expect($tanpaUrl)->not->toContain('Login di:')->toContain('Email: b@example.test');
});

// ---- 8. XSS pada tombol konfirmasi dan atribut data ------------------------------------------------------------------

test('XSS: nama berisi kutip dan kode JS tidak keluar dari literal confirm tombol Enroll', function () {
    $nama = "x');alert(1);//";
    lmsAmanPesanan(['nama' => $nama, 'email' => 'xss@example.test']);

    $html = lmsAmanHalaman($this);

    $literal = Js::from('Enroll '.$nama.' ke LMS?')->toHtml();

    expect($html)->toContain('onclick="return confirm('.$literal.')"')
        ->not->toContain("confirm('Enroll x');alert(1)")
        ->not->toContain("x');alert(1);//");
});

test('XSS: email berisi kutip dan kode JS tidak keluar dari literal confirm tombol Reset Password', function () {
    $email = "o');alert(2);//@example.test";
    lmsAmanPesanan(['nama' => 'Peserta Lms', 'email' => $email], true);

    $html = lmsAmanHalaman($this);

    $literal = Js::from('Reset password untuk '.$email.'?')->toHtml();

    expect($html)->toContain('onclick="return confirm('.$literal.')"')
        ->not->toContain("confirm('Reset password untuk o');alert(2)")
        ->not->toContain("o');alert(2);//");
});

test('XSS: nama berisi tanda kutip ganda dan tag HTML tidak membuka atribut baru pada tombol', function () {
    $nama = 'x" onfocus="alert(3)" autofocus="<img src=x onerror=alert(4)>';
    lmsAmanPesanan(['nama' => $nama, 'email' => 'xss2@example.test']);
    lmsAmanPesanan(['nama' => $nama, 'email' => 'xss3@example.test'], true);

    $html = lmsAmanHalaman($this);

    expect($html)->not->toContain('onfocus="alert(3)"')
        ->not->toContain('<img src=x onerror=alert(4)>')
        ->toContain('data-salin="Halo x&quot; onfocus=&quot;alert(3)&quot; autofocus=&quot;&lt;img src=x onerror=alert(4)&gt;, akun LMS');
});

const POLA_CONFIRM_BLADE_MENTAH = '/confirm\(\s*(?:\'[^\']*|"[^"]*)\{(?:\{|!!)/';

test('pola penjaga confirm menangkap {{ }} di dalam string JS dan tidak menangkap @js', function (string $cuplikan, bool $cocok) {
    expect(preg_match(POLA_CONFIRM_BLADE_MENTAH, $cuplikan))->toBe($cocok ? 1 : 0);
})->with([
    'kutip tunggal' => ["onclick=\"return confirm('Enroll {{ \$payment->nama }} ke LMS?')\"", true],
    'kutip tunggal, ekspresi di tengah kalimat panjang' => ["onsubmit=\"return confirm('Tandai batal (lebih dari {{ \$jamAktif }} jam)?');\"", true],
    'kutip ganda' => ['onclick=\'return confirm("Hapus {{ $x }}?")\'', true],
    'tanpa escape {!! !!}' => ["onclick=\"return confirm('Hapus {!! \$x !!}?')\"", true],
    'literal @js' => ["onclick=\"return confirm(@js('Enroll '.\$payment->nama.' ke LMS?'))\"", false],
    'teks tetap' => ["onclick=\"return confirm('Hapus data ini?')\"", false],
]);

test('tidak ada view mana pun yang menyisipkan {{ }} ke string JS confirm(...) (pola XSS T-5, repo-wide)', function () {
    $pelanggar = [];

    foreach (File::allFiles(resource_path('views')) as $berkas) {
        if (! str_ends_with($berkas->getFilename(), '.blade.php')) {
            continue;
        }

        if (preg_match(POLA_CONFIRM_BLADE_MENTAH, File::get($berkas->getPathname()), $m)) {
            $pelanggar[] = str_replace('\\', '/', substr($berkas->getPathname(), strlen(resource_path('views')) + 1)).' => '.substr($m[0], 0, 80);
        }
    }

    expect($pelanggar)->toBe([], 'Pakai confirm(@js(...)) atau data-confirm="{{ }}", jangan {{ }} di dalam string JS: entity di atribut didekode peramban sebelum JS jalan.');
});

test('tidak ada tombol confirm yang menyisipkan nilai Blade ke dalam string JS tanpa @js', function () {
    $sumber = file_get_contents(resource_path('views/enrollment/index.blade.php'));

    expect($sumber)->not->toMatch("/confirm\\('[^']*\\{\\{/")
        ->and(substr_count($sumber, 'confirm(@js('))->toBe(2);
});

// ---- 9. audit enroll_lms ---------------------------------------------------------------------------------------------

test('enroll_lms tercatat di log aktivitas untuk enroll berhasil dan gagal, tanpa password maupun isi respons', function () {
    expect(ActivityLogController::EVENTS)->toContain('enroll_lms');

    // Berhasil
    lmsAmanFake(['data' => ['is_new_user' => true, 'credentials' => ['password' => LMS_AMAN_RAHASIA]], 'catatan' => 'ISI-RESPONS-RAHASIA']);
    $berhasil = lmsAmanPesanan();
    lmsAmanEnroll($this, $berhasil);

    // Gagal
    lmsAmanFake(['message' => 'ISI-RESPONS-RAHASIA', 'password' => LMS_AMAN_RAHASIA], 500);
    $gagal = lmsAmanPesanan(['nama' => 'Peserta Gagal', 'email' => 'gagal@example.test']);
    lmsAmanEnroll($this, $gagal);

    $log = Activity::where('event', 'enroll_lms')->orderBy('id')->get();
    expect($log)->toHaveCount(2);

    expect($log[0]->properties->toArray())->toMatchArray(['email' => 'peserta@example.test', 'lms_course_id' => 77, 'berhasil' => true, 'akun_baru' => true])
        ->and($log[0]->subject_id)->toBe($berhasil->id)
        ->and($log[0]->causer_id)->toBe($this->admin->id);

    expect($log[1]->properties->toArray())->toMatchArray(['email' => 'gagal@example.test', 'lms_course_id' => 77, 'berhasil' => false, 'akun_baru' => null, 'status_lms' => 500])
        ->and($log[1]->subject_id)->toBe($gagal->id);

    $semua = DB::table('activity_log')->get()->map(fn ($r) => json_encode($r))->implode("\n");
    expect($semua)->not->toContain(LMS_AMAN_RAHASIA)->not->toContain('ISI-RESPONS-RAHASIA')->not->toContain('credentials');
});

test('reset_password_lms mencatat status LMS saat gagal, tanpa isi respons', function () {
    lmsAmanFake(['message' => 'ISI-RESPONS-RAHASIA', 'retry_after' => 60], 429);
    lmsAmanReset($this);

    $log = Activity::where('event', 'reset_password_lms')->firstOrFail();

    expect($log->properties->toArray())->toMatchArray(['email' => 'peserta@example.test', 'berhasil' => false, 'status_lms' => 429])
        ->and(json_encode($log->properties))->not->toContain('ISI-RESPONS-RAHASIA');
});

// ---- 10. log aplikasi tidak memuat password --------------------------------------------------------------------------

test('log gagal tidak memuat password: Log::spy hanya menerima status (dan pesan LMS hanya untuk 422)', function (int $kode, array $konteks) {
    Log::spy();
    lmsAmanFake('{"message":"Gagal diproses","password":"Rahasia-123"}', $kode);
    lmsAmanPesanan([], true);

    lmsAmanEnroll($this, lmsAmanPesanan(['nama' => 'Peserta Dua', 'email' => 'dua@example.test']));
    lmsAmanReset($this);

    Log::shouldHaveReceived('error')->with('LMS Enrollment Failed', $konteks)->once();
    Log::shouldHaveReceived('error')->with('LMS Reset Password Failed', $konteks)->once();
})->with([
    '500: hanya status' => [500, ['status' => 500]],
    '422: status dan pesan LMS (pesan ini memang dilihat admin)' => [422, ['status' => 422, 'message' => 'Gagal diproses']],
]);

test('SEC-1: pesan LMS non-422 tidak masuk log, karena bisa menyisipkan data akun (password awal) atau galat SQL', function (int $kode) {
    $pesan = 'Akun dibuat untuk a@example.test dengan password awal '.LMS_AMAN_RAHASIA.', email gagal terkirim';

    $log = lmsAmanTangkapLog(function () use ($pesan, $kode) {
        lmsAmanFake(['message' => $pesan], $kode);
        (new LmsService)->enrollUser(['name' => 'A', 'email' => 'a@example.test', 'lms_course_id' => 1]);
        (new LmsService)->resetPassword('a@example.test');
    });

    expect($log)->toContain('LMS Enrollment Failed')
        ->toContain('LMS Reset Password Failed')
        ->toContain('"status":'.$kode)
        ->not->toContain(LMS_AMAN_RAHASIA)
        ->not->toContain('"message"');
})->with([401, 403, 404, 429, 500, 502, 503]);

test('SEC-1: pesan 422 tetap dicatat di log (admin memang melihatnya), dipadatkan dan dibatasi panjangnya', function () {
    $log = lmsAmanTangkapLog(function () {
        lmsAmanFake(['message' => "Email peserta\n sudah dipakai akun lain."], 422);
        (new LmsService)->enrollUser(['name' => 'A', 'email' => 'a@example.test', 'lms_course_id' => 1]);
    });

    expect($log)->toContain('"status":422')->toContain('"message":"Email peserta sudah dipakai akun lain."');
});

test('tidak ada log (semua level, semua jalur) yang memuat password dari respons gagal, respons sukses, atau exception', function () {
    $pesanan = lmsAmanPesanan();

    $log = lmsAmanTangkapLog(function () use ($pesanan) {
        // Respons gagal dengan body teks dan JSON
        foreach (['{"password":"Rahasia-123"}', 'plain Rahasia-123', ['credentials' => ['password' => 'Rahasia-123']]] as $body) {
            foreach ([500, 422, 429, 401] as $kode) {
                lmsAmanFake($body, $kode);
                lmsAmanEnroll($this, $pesanan);
                lmsAmanReset($this);
            }
        }

        // Respons sukses yang masih mengirim kredensial
        lmsAmanFake(['data' => ['is_new_user' => true], 'credentials' => ['password' => 'Rahasia-123']]);
        lmsAmanEnroll($this, $pesanan);
        lmsAmanReset($this);

        // Exception yang pesannya memuat password (mis. dari lapisan HTTP)
        lmsAmanFakeClosure(fn () => throw new RuntimeException('gagal untuk Rahasia-123'));
        lmsAmanEnroll($this, $pesanan);
        lmsAmanReset($this);
        (new LmsService)->getCourses();
    });

    expect($log)->not->toContain('Rahasia-123')
        ->and($log)->toContain('LMS Enrollment Failed')
        ->and($log)->toContain('LMS Reset Password Failed');
});

test('pesan LMS di log dipadatkan dan dibatasi panjangnya', function () {
    $log = lmsAmanTangkapLog(function () {
        lmsAmanFake(['message' => str_repeat('B', 5000)."\n\nbaris baru"], 422);
        (new LmsService)->enrollUser(['name' => 'A', 'email' => 'a@example.test', 'lms_course_id' => 1]);
    });

    expect(strlen($log))->toBeLessThan(400)->and($log)->not->toContain(str_repeat('B', 201));
});

// ---- 11. aksesibilitas tombol salin -----------------------------------------------------------------------------------

/** XPath atas HTML halaman, untuk memeriksa atribut tanpa bergantung pada urutan atribut. */
function lmsAmanXpath(string $html): DOMXPath
{
    $dom = new DOMDocument;
    libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="utf-8"?>'.$html);
    libxml_clear_errors();

    return new DOMXPath($dom);
}

test('UI-1: tombol Copy kartu bernama jelas, ikon tombol salin disembunyikan dari pembaca layar, hasil salin diumumkan lewat live region', function () {
    lmsAmanPesanan([], true);
    $html = lmsAmanHalaman($this);
    $xpath = lmsAmanXpath($html);

    // Tombol kartu: nama aksesibel memuat teks yang tampak ("Copy", WCAG label-in-name) dan menyebut apa yang disalin
    $kartu = $xpath->query('//button[@data-salin="https://lms.example.test/login"]');
    expect($kartu)->toHaveCount(1)
        ->and($kartu->item(0)->getAttribute('type'))->toBe('button')
        ->and($kartu->item(0)->getAttribute('aria-label'))->toBe('Copy alamat login LMS');

    // Ikon hiasan (kartu dan tombol per baris) tidak dibaca pembaca layar
    $ikon = $xpath->query('//button[@data-salin]//i[contains(@class, "bi-clipboard")]');
    expect($ikon)->toHaveCount(2);
    foreach ($ikon as $i) {
        expect($i->getAttribute('aria-hidden'))->toBe('true');
    }
    expect($xpath->query('//div[@role="note"]//i[contains(@class, "bi-box-arrow-in-right")]')->item(0)->getAttribute('aria-hidden'))->toBe('true');

    // Satu live region sopan untuk semua tombol salin; kosong sampai ada hasil salin
    $status = $xpath->query('//*[@id="salin-status"]');
    expect($status)->toHaveCount(1)
        ->and($status->item(0)->getAttribute('role'))->toBe('status')
        ->and($status->item(0)->getAttribute('aria-live'))->toBe('polite')
        ->and($status->item(0)->getAttribute('class'))->toContain('visually-hidden')
        ->and(trim($status->item(0)->textContent))->toBe('')
        ->and($html)->toContain("getElementById('salin-status')");
});

// ---- 12. jaring pengaman statis untuk skrip salin (tes Playwright dilewati di CI) -------------------------------------

test('TES-1: skrip salin memuat penjaga API clipboard, cadangan execCommand, dan kotak salin manual', function () {
    lmsAmanPesanan([], true);
    $html = lmsAmanHalaman($this);

    expect($html)
        // API clipboard hanya dipakai bila ada dan konteksnya aman (HTTPS); selain itu jalur cadangan
        ->toMatch('/navigator\.clipboard\s*&&\s*navigator\.clipboard\.writeText\s*&&\s*window\.isSecureContext/')
        // Penolakan promise API clipboard pun jatuh ke cadangan
        ->toMatch('/navigator\.clipboard\.writeText\(teks\)\.then\(.*?salinLewatTextarea\(teks\)/s')
        ->toContain("document.execCommand('copy')")
        // Teks dibaca dari atribut data yang sudah di-escape Blade, tidak pernah lewat innerHTML
        ->toContain("tombol.getAttribute('data-salin')")
        ->not->toContain('innerHTML')
        // Kotak salin manual untuk peramban yang menolak semuanya
        ->toContain('id="salin-manual"')
        ->toContain('id="salin-manual-teks"');
});
