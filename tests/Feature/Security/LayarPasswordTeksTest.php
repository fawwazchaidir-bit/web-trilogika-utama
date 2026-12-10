<?php

use App\Models\PesanProgram;
use App\Models\Program;
use App\Models\ReferralCode;
use App\Models\User;
use App\Notifications\AdminInvitation;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;

/**
 * Tidak ada layar admin yang menampilkan password dalam bentuk teks.
 *
 * Dua jenis tes:
 *  - penjaga arsitektur: memindai SEMUA view dan controller, supaya layar password-teks baru tidak bisa
 *    masuk diam-diam di masa depan;
 *  - perilaku: promosi alumni, kode referral, dan respons LMS tidak membuat/menampilkan password.
 *
 * Tidak ada password yang boleh tampil di layar mana pun. LMS tidak lagi mengirim password ke website: peserta baru
 * menerima email "Atur password" langsung dari LMS, dan bila LMS lama masih mengirim `credentials`, isinya dibuang
 * di LmsService sebelum sempat sampai ke sesi, log, atau halaman.
 */
beforeEach(function () {
    foreach (['super-admin', 'admin', 'alumni', 'guest'] as $role) {
        Role::findOrCreate($role);
    }

    $this->admin = User::factory()->create(['password_set_at' => now()]);
    $this->admin->assignRole('super-admin');

    Activity::query()->delete();
});

/** Semua berkas .blade.php di resources/views beserta isinya, kunci = path relatif. */
function semuaView(): array
{
    $hasil = [];
    foreach (File::allFiles(resource_path('views')) as $berkas) {
        if (str_ends_with($berkas->getFilename(), '.blade.php')) {
            $relatif = str_replace('\\', '/', substr($berkas->getPathname(), strlen(resource_path('views')) + 1));
            $hasil[$relatif] = File::get($berkas->getPathname());
        }
    }

    return $hasil;
}

/**
 * Pola satu tag HTML/Blade-component yang tahan tanda ">" di dalam nilai atribut ber-kutip
 * (mis. :class="$errors->has('x') ? 'a' : 'b'"). [^>] saja akan terpotong di "->".
 */
const POLA_TAG_ATRIBUT = '(?:"[^"]*"|\'[^\']*\'|[^>"\'])*';

/** Ada kunci yang namanya memuat "pass" (tanpa membedakan huruf) di kedalaman mana pun? */
function adaKunciPassword(mixed $data): bool
{
    if (! is_array($data)) {
        return false;
    }

    foreach ($data as $kunci => $nilai) {
        // password_set_at = penanda WAKTU aktivasi akun (tampil sebagai badge "Belum aktivasi"), bukan password
        if (is_string($kunci) && $kunci !== 'password_set_at' && stripos($kunci, 'pass') !== false) {
            return true;
        }
        if (adaKunciPassword($nilai)) {
            return true;
        }
    }

    return false;
}

function pesananUntukAlumni(array $override = []): PesanProgram
{
    $program = Program::first() ?? Program::create(['title' => 'Program Uji', 'harga' => 1000000, 'content' => 'x', 'status' => 'active']);

    $order = PesanProgram::unguarded(fn () => PesanProgram::create(array_merge([
        'id_program' => $program->id,
        'nama' => 'Dewi Lestari', 'email' => 'dewi@example.com', 'no_hp' => '081234567890',
        'tempat_lahir' => 'Bandung', 'tgl_lahir' => '1995-03-04', 'jenis_kelamin' => 'Perempuan',
        'alamat_ktp' => 'Jl. KTP 1', 'alamat_domisili' => 'Jl. Domisili 2', 'pendidikan' => 'S1',
        'nama_sekolah' => 'Univ Uji',
    ], $override)));
    $order->forceFill(['status' => 'paid_full', 'harga' => 1000000])->save();

    return $order;
}

/** Semua baris log aktivitas sebagai satu string, untuk memastikan tidak ada rahasia di dalamnya. */
function isiLogAktivitas(): string
{
    return DB::table('activity_log')->get()->map(fn ($r) => json_encode($r))->implode("\n");
}

/** Tangkap semua pesan log aplikasi selama $uji berjalan, sebagai satu string. */
function tangkapLogAplikasi(Closure $uji): string
{
    $dicatat = [];
    Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$dicatat) {
        $dicatat[] = $e->message.' '.json_encode($e->context);
    });

    $uji();

    return implode("\n", $dicatat);
}

// ---- penjaga arsitektur -----------------------------------------------------------------------------------------

test('tidak ada input teks (atau tanpa type) yang id, name, atau class-nya menyebut password', function () {
    $pelanggar = [];

    foreach (semuaView() as $path => $isi) {
        // <input ...> biasa dan komponen <x-text-input ...> (tipe bawaannya teks)
        preg_match_all('/<(?:input|x-text-input)\b'.POLA_TAG_ATRIBUT.'>/is', $isi, $tag);

        foreach ($tag[0] as $t) {
            $tipe = preg_match('/\btype\s*=\s*["\']?\s*([a-z-]+)/i', $t, $m) ? strtolower($m[1]) : '';
            if (! in_array($tipe, ['', 'text'], true)) {
                continue;
            }

            if (preg_match('/\b(?:id|name|class)\s*=\s*["\'][^"\']*pass[^"\']*["\']/i', $t)) {
                $pelanggar[] = $path.' => '.trim(preg_replace('/\s+/', ' ', $t));
            }
        }
    }

    expect($pelanggar)->toBe([], 'Password tidak boleh tampil di input teks. Pakai <x-password-input> (tersamar).');
});

test('tidak ada teks "Password:" diikuti ekspresi, dan tidak ada view yang mencetak nilai password', function () {
    $pelanggar = [];

    foreach (semuaView() as $path => $isi) {
        // "Password: {{ ... }}", "Password : {!! ... !!}", "Pass: <?php echo ..."
        if (preg_match('/pass(?:word|wd)?\s*:\s*(?:\{\{|\{!!|<\?php|@php)/i', $isi, $m)) {
            $pelanggar[] = $path.' => teks polos: '.$m[0];
        }

        // {{ $password }}, {{ $x->password }}, {{ session('credentials')['password'] }}
        if (preg_match('/\{(?:\{|!!)[^}]*(?:\[[\'"]password[\'"]\]|->password\b|\$password\b)[^}]*(?:\}\}|!!\})/i', $isi, $m)) {
            $pelanggar[] = $path.' => mencetak password: '.$m[0];
        }
    }

    expect($pelanggar)->toBe([]);
});

test('nilai rahasia (secret) tidak dipakai di view mana pun: tidak ada layar yang memuat password', function () {
    // Dulu halaman enrollment di-whitelist untuk isian TERSAMAR kredensial LMS. Sejak LMS tidak lagi mengirim password,
    // tidak ada view yang boleh memberi <x-password-input> nilai :secret.
    $pelanggar = [];

    foreach (semuaView() as $path => $isi) {
        if ($path === 'components/password-input.blade.php') {
            continue;
        }

        if (preg_match('/<x-password-input\b'.POLA_TAG_ATRIBUT.'[\s:]secret\s*=/is', $isi)) {
            $pelanggar[] = $path;
        }
    }

    expect($pelanggar)->toBe([]);
});

test('tidak ada controller yang membalas JSON berisi kunci password atau menempel "Password: $x" ke pesan', function () {
    $pelanggar = [];

    foreach (File::allFiles(app_path()) as $berkas) {
        if (! str_ends_with($berkas->getFilename(), '.php')) {
            continue;
        }
        $isi = File::get($berkas->getPathname());
        $path = str_replace('\\', '/', substr($berkas->getPathname(), strlen(app_path()) + 1));

        // response()->json([... 'password' => ...]) sampai titik koma pertama
        if (preg_match_all('/response\(\)->json\(([^;]*);/s', $isi, $blok)) {
            foreach ($blok[1] as $isiJson) {
                if (preg_match('/[\'"]pass(?:word)?[\'"]\s*=>/i', $isiJson)) {
                    $pelanggar[] = $path.' => JSON memuat kunci password';
                }
            }
        }

        // "... Password: {$password}" atau 'Password: '.$password pada pesan flash/respons
        if (preg_match('/pass(?:word)?\s*:\s*(?:\{\$|[\'"]\s*\.\s*\$)/i', $isi, $m)) {
            $pelanggar[] = $path.' => pesan menempelkan password: '.$m[0];
        }
    }

    // Perintah artisan yang SENGAJA mencetak password baru sekali ke konsol operator (bukan layar admin web)
    $pelanggar = array_values(array_filter($pelanggar, fn ($p) => ! str_starts_with($p, 'Console/')));

    expect($pelanggar)->toBe([]);
});

test('komponen password-input: nilai password tidak pernah dirender ke HTML, apa pun atribut yang dikirim', function () {
    // Tidak ada prop untuk menampilkan nilai: value dan secret (bekas prop kredensial LMS) dibuang, tidak jatuh ke atribut.
    $html = Blade::render('<x-password-input variant="bootstrap" id="cred" value="Bocor-1" :secret="$s" autocomplete="off" />', ['s' => 'Rahasia-Lms-1']);

    expect($html)->toMatch('/<input type="password"[^>]*id="cred"/')
        ->and($html)->toContain('data-password-toggle')
        ->and($html)->not->toContain('Bocor-1')
        ->and($html)->not->toContain('Rahasia-Lms-1')
        ->and($html)->not->toContain('value=')
        ->and($html)->not->toContain('secret=')
        ->and($html)->not->toMatch('/<input[^>]*\breadonly\b/')
        ->and($html)->not->toContain('type="text"');

    // Tanpa atribut itu pun tidak ada atribut value sama sekali (perilaku lama tetap)
    expect(Blade::render('<x-password-input id="p" name="p" value="Bocor" />'))->not->toContain('value=');
});

/**
 * Pola yang menangkap pemakaian sesi/flash berkunci "credentials" (bekas kunci flash kredensial LMS): session('credentials'),
 * session(['credentials' => ...]), session()->get|flash|put|has|pull('credentials'), Session::flash('credentials', ...),
 * ->with('credentials', ...) dan ->with(['credentials' => ...]). Tidak menyentuh $event->credentials milik Laravel.
 */
const POLA_SESI_KREDENSIAL = '/(?:\bsession\s*\(|\bSession::\w+\s*\(|\bsession\s*\(\s*\)\s*->\s*\w+\s*\(|->\s*(?:with|flash)\s*\()\s*\[?\s*[\'"]credentials[\'"]/i';

test('pola penjaga sesi credentials menangkap bentuk berbahaya dan tidak menangkap pemakaian sah', function (string $cuplikan, bool $cocok) {
    expect(preg_match(POLA_SESI_KREDENSIAL, $cuplikan))->toBe($cocok ? 1 : 0);
})->with([
    'view: data_get(session) di <code>' => ["<code>{{ data_get(session('credentials'), 'password') }}</code>", true],
    'view: value input password' => ['<input type="password" value="{{ data_get(session(\'credentials\'),\'password\') }}">', true],
    'view: @if session ber-kutip ganda' => ['@if (session("credentials"))', true],
    'view: indeks langsung' => ["{{ session('credentials')['password'] }}", true],
    'controller: ->with' => ["return back()->with('credentials', \$kredensial);", true],
    'controller: ->with larik' => ["return back()->with(['credentials' => \$kredensial]);", true],
    'controller: flash lewat helper' => ["session()->flash('credentials', \$kredensial);", true],
    'controller: put lewat request' => ["\$request->session()->put('credentials', \$x);", true],
    'controller: session larik' => ["session(['credentials' => \$x]);", true],
    'controller: fasad Session' => ['Session::flash("credentials", $x);', true],
    'event Laravel $event->credentials' => ["'email' => \$event->credentials['email'] ?? ''", false],
    'komentar biasa' => ["Attempt to authenticate the request's credentials.", false],
    'kunci sesi lain' => ["session('success')", false],
    'with kunci lain' => ["back()->with('success', 'ok')", false],
]);

test('tidak ada view, kode app, atau route yang membaca atau mem-flash kunci sesi "credentials" (layar password LMS tidak bisa masuk lewat sesi)', function () {
    $pelanggar = [];

    foreach (semuaView() as $path => $isi) {
        if (preg_match(POLA_SESI_KREDENSIAL, $isi, $m)) {
            $pelanggar[] = 'views/'.$path.' => '.$m[0];
        }
    }

    foreach ([app_path(), base_path('routes')] as $akar) {
        foreach (File::allFiles($akar) as $berkas) {
            if (! str_ends_with($berkas->getFilename(), '.php')) {
                continue;
            }

            if (preg_match(POLA_SESI_KREDENSIAL, File::get($berkas->getPathname()), $m)) {
                $pelanggar[] = str_replace('\\', '/', substr($berkas->getPathname(), strlen(base_path()) + 1)).' => '.$m[0];
            }
        }
    }

    expect($pelanggar)->toBe([], 'Kredensial LMS tidak lagi dibaca website; jangan menaruh/membaca kunci sesi "credentials".');
});

// ---- promosi pendaftar menjadi alumni ---------------------------------------------------------------------------

test('promoteToAlumni akun baru: tanpa kunci password, email undangan terkirim, password acak tidak dikenal siapa pun', function () {
    Notification::fake();
    $order = pesananUntukAlumni();

    $res = $this->actingAs($this->admin)->postJson(route('admin.pesan-program.promote-to-alumni', $order->id))->assertOk();

    expect($res->json('success'))->toBeTrue()
        ->and($res->json('email'))->toBe('dewi@example.com')
        ->and($res->json('akun_baru'))->toBeTrue()
        ->and($res->json('undangan_terkirim'))->toBeTrue()
        ->and($res->json('link_undangan'))->toBeNull()
        ->and(adaKunciPassword($res->json()))->toBeFalse('Respons tidak boleh memuat kunci password');

    $user = User::where('email', 'dewi@example.com')->firstOrFail();
    expect($user->hasRole('alumni'))->toBeTrue()
        ->and($user->password_set_at)->toBeNull()
        ->and($user->email_verified_at)->not->toBeNull()
        // Password acak tersimpan sebagai hash (bukan teks) dan tidak bisa ditebak dari data pendaftar
        ->and(Hash::isHashed($user->password))->toBeTrue()
        ->and(Hash::check('dewi@example.com', $user->password))->toBeFalse()
        ->and(Hash::check('Dewi Lestari', $user->password))->toBeFalse();

    Notification::assertSentTo($user, AdminInvitation::class, function (AdminInvitation $n) {
        // Link berisi token, bukan password; berlaku 24 jam
        return str_contains($n->url, '/reset-password/') && str_contains($n->url, 'invite=1') && $n->expireMinutes === 1440;
    });

    // Tercatat di log aktivitas tanpa password/URL/token
    expect(Activity::where('event', 'user_dibuat')->where('subject_id', $user->id)->exists())->toBeTrue()
        ->and(Activity::where('event', 'undangan_dikirim')->where('subject_id', $user->id)->exists())->toBeTrue();
    $log = isiLogAktivitas();
    expect($log)->not->toContain('reset-password')->not->toContain('"password"');
});

test('promoteToAlumni: email undangan gagal -> link atur password tampil sekali, berlaku 24 jam, tercatat tanpa token', function () {
    Event::listen(NotificationSending::class, fn () => throw new RuntimeException('smtp mati'));
    $order = pesananUntukAlumni();

    $res = $this->actingAs($this->admin)->postJson(route('admin.pesan-program.promote-to-alumni', $order->id))->assertOk();

    expect($res->json('success'))->toBeTrue()
        ->and($res->json('undangan_terkirim'))->toBeFalse()
        ->and($res->json('link_undangan'))->toBeString()->toContain('/reset-password/')->toContain('invite=1')
        ->and($res->json('link_berlaku_menit'))->toBe(1440)
        ->and(adaKunciPassword($res->json()))->toBeFalse();

    $user = User::where('email', 'dewi@example.com')->firstOrFail();
    expect(Activity::where('event', 'undangan_gagal_dikirim')->where('subject_id', $user->id)->exists())->toBeTrue()
        ->and(Activity::where('event', 'undangan_link_disalin')->where('subject_id', $user->id)->exists())->toBeTrue();

    $token = basename(parse_url($res->json('link_undangan'), PHP_URL_PATH));
    expect(isiLogAktivitas())->not->toContain($token);

    // Link-nya sungguhan bisa dipakai pemilik akun untuk mengatur password sendiri, lalu login.
    // Pemilik akun membukanya di peramban lain, bukan di sesi admin.
    Auth::forgetGuards();
    $this->flushSession();
    $this->post('/reset-password', [
        'token' => $token, 'email' => 'dewi@example.com', 'invite' => 1,
        'password' => 'Sandi-Alumni-2026x', 'password_confirmation' => 'Sandi-Alumni-2026x',
    ])->assertRedirect(route('login'));

    expect(Auth::validate(['email' => 'dewi@example.com', 'password' => 'Sandi-Alumni-2026x']))->toBeTrue()
        ->and($user->fresh()->password_set_at)->not->toBeNull();
});

test('promoteToAlumni akun yang sudah ada: tanpa undangan, tanpa link, tanpa kunci password', function () {
    Notification::fake();
    $user = User::factory()->create(['name' => 'Nama Lama', 'email' => 'dewi@example.com']);
    $order = pesananUntukAlumni();

    $res = $this->actingAs($this->admin)->postJson(route('admin.pesan-program.promote-to-alumni', $order->id))->assertOk();

    expect($res->json('success'))->toBeTrue()
        ->and($res->json('akun_baru'))->toBeFalse()
        ->and($res->json('link_undangan'))->toBeNull()
        ->and(adaKunciPassword($res->json()))->toBeFalse();
    Notification::assertNothingSent();
    expect($user->fresh()->hasRole('alumni'))->toBeTrue();
});

test('modal alumni di kedua halaman pendaftar tidak punya isian password, hanya email dan link atur password', function () {
    foreach (['admin.pesan-program.index', 'admin.pesan-webinar.index'] as $rute) {
        $html = $this->actingAs($this->admin)->get(route($rute))->assertOk()->getContent();

        expect($html)->not->toContain('alumni-cred-password')
            ->and($html)->not->toContain('response.password')
            ->and($html)->toContain('alumni-cred-link')
            ->and($html)->toContain('Link atur password');
    }
});

test('email undangan alumni: tombol atur password, tanpa password, dan petunjuk kedaluwarsa yang bisa dijalankan alumni', function () {
    $alumni = User::factory()->make(['name' => 'Dewi']);
    $url = 'https://contoh.test/reset-password/TOKEN?invite=1';

    $mailAlumni = (new AdminInvitation($url, 'Alumni', 1440, 'Super Uji'))->toMail($alumni);
    $htmlAlumni = (string) $mailAlumni->render();
    $htmlAdmin = (string) (new AdminInvitation($url, 'Admin', 1440, 'Super Uji'))->toMail($alumni)->render();

    expect($mailAlumni->subject)->toBe('Undangan Akun Trilogika Edutama')
        ->and($htmlAlumni)->toContain('Atur Password')->toContain('invite=1')->toContain('24 jam')
        // Alumni tidak punya super-admin untuk dimintai: diarahkan ke "Lupa password"
        ->and($htmlAlumni)->toContain('Lupa password')->not->toContain('minta super-admin')
        ->and(strtolower($htmlAlumni))->not->toContain('password:')
        // Staf tetap minta kirim ulang ke super-admin
        ->and($htmlAdmin)->toContain('minta super-admin mengirim ulang undangan')->not->toContain('Lupa password');
});

// ---- kode referral dengan akun alumni baru ---------------------------------------------------------------------------

test('kode referral + akun alumni baru: pesan sukses tanpa password, undangan terkirim ke email alumni', function () {
    Notification::fake();

    $this->actingAs($this->admin)->post(route('admin.referral-code.store'), [
        'selection_type' => 'new', 'new_name' => 'Citra Kirana', 'new_email' => 'citra@example.com',
        'type' => 'cashback', 'value' => 10, 'is_percentage' => 1, 'is_active' => 1,
    ])->assertRedirect(route('admin.referral-code.index'));

    $pesan = session('success');
    expect($pesan)->toBeString()->toContain('Citra Kirana')
        ->and(strtolower($pesan))->not->toContain('password:')
        ->and($pesan)->toContain('citra@example.com');

    $user = User::where('email', 'citra@example.com')->firstOrFail();
    Notification::assertSentTo($user, AdminInvitation::class);
    expect($user->password_set_at)->toBeNull();
});

test('kode referral + akun baru: email gagal -> pesan jelas menunjuk tombol salin link, tanpa password', function () {
    Event::listen(NotificationSending::class, fn () => throw new RuntimeException('smtp mati'));

    $this->actingAs($this->admin)->post(route('admin.referral-code.store'), [
        'selection_type' => 'new', 'new_name' => 'Citra Kirana', 'new_email' => 'citra@example.com',
        'type' => 'cashback', 'value' => 10, 'is_percentage' => 1, 'is_active' => 1,
    ])->assertRedirect(route('admin.referral-code.index'));

    expect(session('success'))->toContain('GAGAL')->toContain('Salin Link')
        ->and(strtolower((string) session('success')))->not->toContain('password:');
    expect(User::where('email', 'citra@example.com')->exists())->toBeTrue();
});

// ---- respons LMS: kredensial dari LMS tidak pernah tampil, tersimpan, atau tercatat -----------------------------------------

function pembayaranLms(): PesanProgram
{
    $program = Program::create(['title' => 'Kelas LMS', 'harga' => 1000000, 'content' => 'x', 'status' => 'active', 'lms_course_id' => 77]);

    return pesananUntukAlumni(['id_program' => $program->id, 'email' => 'peserta@example.test', 'nama' => 'Peserta Lms']);
}

/** LMS lama yang masih mengirim password awal dalam teks polos (top-level dan di dalam data). */
function fakeLmsDenganKredensial(): void
{
    config(['services.lms.url' => 'https://lms.example.test/api', 'services.lms.api_key' => 'kunci-uji']);
    Http::fake([
        'lms.example.test/*' => Http::response([
            'success' => true,
            'credentials' => ['email' => 'peserta@example.test', 'password' => 'RahasiaLms-7788'],
            'data' => ['is_new_user' => true, 'credentials' => ['email' => 'peserta@example.test', 'password' => 'RahasiaLms-7788']],
        ]),
    ]);
}

test('kredensial dari LMS tidak pernah tampil: tidak di halaman, sesi, log aplikasi, maupun log aktivitas', function () {
    fakeLmsDenganKredensial();
    $pembayaran = pembayaranLms();

    $log = tangkapLogAplikasi(function () use ($pembayaran, &$html) {
        $html = $this->actingAs($this->admin)->from(route('admin.enrollment.index'))->followingRedirects()
            ->post(route('admin.enrollment.store'), ['payment_id' => $pembayaran->id])
            ->assertOk()->getContent();
    });

    // Enroll tetap berhasil dan pesannya memberi tahu admin bahwa LMS yang mengirim tautan atur password ...
    expect($html)->toContain('Akun LMS baru dibuat untuk Peserta Lms')->toContain('Tautan atur password dikirim ke email peserta');

    // ... tetapi password dari LMS tidak ada di mana pun: bukan teks, bukan nilai input tersamar, bukan blok kredensial.
    expect($html)->not->toContain('RahasiaLms-7788')
        ->not->toContain('Kredensial User Baru')
        ->not->toContain('cred-password')
        ->not->toContain('copyToClipboard')
        ->not->toContain('Copy Semua')
        ->not->toMatch('/<input[^>]*type="password"/i')
        ->not->toContain('data-password-toggle');

    // Tidak masuk sesi, log aplikasi, maupun log aktivitas
    expect(session()->has('credentials'))->toBeFalse()
        ->and(json_encode(session()->all()))->not->toContain('RahasiaLms-7788')
        ->and($log)->not->toContain('RahasiaLms-7788')
        ->and(isiLogAktivitas())->not->toContain('RahasiaLms-7788');

    // Muat ulang halaman: tetap tidak ada
    $lagi = $this->actingAs($this->admin)->get(route('admin.enrollment.index'))->assertOk()->getContent();
    expect($lagi)->not->toContain('RahasiaLms-7788')->not->toContain('Kredensial User Baru');
});

test('reset password LMS: kredensial dari LMS tidak pernah tampil dan pesannya bukan "berhasil direset"', function () {
    fakeLmsDenganKredensial();

    $log = tangkapLogAplikasi(function () {
        $this->actingAs($this->admin)->post(route('admin.enrollment.reset-password'), ['email' => 'peserta@example.test'])
            ->assertRedirect()
            ->assertSessionMissing('credentials');
    });

    $res = $this->actingAs($this->admin)->get(route('admin.enrollment.index'))->assertOk();
    $html = $res->getContent();

    expect($html)->not->toContain('RahasiaLms-7788')
        ->not->toMatch('/<input[^>]*type="password"/i')
        ->not->toMatch('/Password\s*:\s*RahasiaLms/i')
        ->and(strtolower($html))->not->toContain('berhasil direset')
        ->and($log)->not->toContain('RahasiaLms-7788')
        ->and(isiLogAktivitas())->not->toContain('RahasiaLms-7788');
});

test('halaman enrollment tidak lagi membawa header no-store karena tidak pernah memuat rahasia', function () {
    $tanpa = $this->actingAs($this->admin)->get(route('admin.enrollment.index'))->assertOk();
    expect((string) $tanpa->headers->get('Cache-Control'))->not->toContain('no-store');

    // Juga tepat setelah enroll dengan respons LMS yang masih berisi kredensial
    fakeLmsDenganKredensial();
    $this->actingAs($this->admin)->post(route('admin.enrollment.store'), ['payment_id' => pembayaranLms()->id]);

    $setelah = $this->actingAs($this->admin)->get(route('admin.enrollment.index'))->assertOk();
    expect((string) $setelah->headers->get('Cache-Control'))->not->toContain('no-store');
});

test('reset password alumni lewat endpoint admin tidak mengembalikan kunci password', function () {
    Notification::fake();
    $alumni = User::factory()->create(['password_set_at' => now()]);
    $alumni->assignRole('alumni');

    $res = $this->actingAs($this->admin)->postJson(route('admin.alumni.reset-password', $alumni->id))->assertOk();

    expect(adaKunciPassword($res->json()))->toBeFalse();
});

test('tabel admin (daftar user, daftar kode referral) tidak membawa kolom password atau hash-nya ke browser', function () {
    $alumni = User::factory()->create(['name' => 'Citra Alumni', 'password_set_at' => now()]);
    $alumni->assignRole('alumni');
    ReferralCode::unguarded(fn () => ReferralCode::create([
        'code' => 'CITRA', 'name' => 'Referral Citra', 'type' => 'cashback', 'value' => 10, 'is_percentage' => true,
        'is_active' => true, 'created_by' => $this->admin->id, 'user_id' => $alumni->id, 'is_admin_created' => true,
    ]));

    foreach (['admin.user.index', 'admin.referral-code.index'] as $rute) {
        $res = $this->actingAs($this->admin)
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'])
            ->get(route($rute).'?draw=1&start=0&length=25')->assertOk();

        $isi = $res->getContent();
        expect($isi)->toContain('Citra')
            // hash bcrypt tidak boleh ikut, dan tidak boleh ada kunci password/remember_token di JSON
            ->and($isi)->not->toContain('$2y$')
            ->and(adaKunciPassword($res->json()))->toBeFalse($rute.' memuat kunci password')
            ->and($isi)->not->toContain('remember_token');
    }
});
