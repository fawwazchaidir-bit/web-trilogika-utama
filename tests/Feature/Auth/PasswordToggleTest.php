<?php

use App\Models\User;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\File;
use Spatie\Permission\Models\Role;

/**
 * Semua isian password punya tombol tampilkan/sembunyikan lewat satu komponen (<x-password-input>).
 */
function jumlahInputPassword(string $html): int
{
    return preg_match_all('/<input\b[^>]*\btype="password"/i', $html);
}

function jumlahTombolToggle(string $html): int
{
    return preg_match_all('/<button\b[^>]*\bdata-password-toggle\b/i', $html);
}

function halamanDenganToggle($test, string $html, int $diharapkan): void
{
    expect(jumlahInputPassword($html))->toBe($diharapkan)
        ->and(jumlahTombolToggle($html))->toBe($diharapkan)
        // Skrip dimuat sekali per halaman, bukan sekali per field
        ->and(substr_count($html, 'window.__passwordToggleReady = true'))->toBe(1);
}

test('tidak ada input password mentah di view atau JS mana pun selain komponen', function () {
    $direktori = [resource_path('views'), resource_path('js')];

    $pelanggar = collect($direktori)
        ->filter(fn ($d) => is_dir($d))
        ->flatMap(fn ($d) => File::allFiles($d))
        ->filter(fn ($f) => preg_match('/\.(php|js|vue|jsx|ts)$/', $f->getFilename()))
        ->reject(fn ($f) => str_ends_with(str_replace('\\', '/', $f->getPathname()), 'components/password-input.blade.php'))
        // type="password", type='password', type=password, :type="'password'", .type = 'password', input: 'password'
        ->filter(fn ($f) => preg_match('/(?:\btype\s*[=:]\s*|\.attr\(\s*[\'"]type[\'"]\s*,\s*|setAttribute\(\s*[\'"]type[\'"]\s*,\s*|\binput\s*:\s*)[\'"]?\s*[\'"]?password\b/i', File::get($f->getPathname())))
        ->map(fn ($f) => str_replace('\\', '/', str_replace(base_path().DIRECTORY_SEPARATOR, '', $f->getPathname())))
        ->values()->all();

    expect($pelanggar)->toBe([], 'Pakai <x-password-input>, bukan <input type="password"> mentah.');
});

test('halaman login punya tombol tampilkan password', function () {
    $html = $this->get('/login')->assertOk()->getContent();

    halamanDenganToggle($this, $html, 1);
    expect($html)->toContain('aria-label="Tampilkan password"')->toContain('aria-pressed="false"');
});

test('halaman daftar dan reset password punya tombol di kedua field', function () {
    halamanDenganToggle($this, $this->get('/register')->assertOk()->getContent(), 2);
    halamanDenganToggle($this, $this->get('/reset-password/abc?email=a@example.test')->assertOk()->getContent(), 2);
});

test('halaman konfirmasi password punya tombol', function () {
    $user = User::factory()->create();

    halamanDenganToggle($this, $this->actingAs($user)->get('/confirm-password')->assertOk()->getContent(), 1);
});

test('halaman profil: ganti password (3 field) dan hapus akun (1 field) punya tombol', function () {
    $user = User::factory()->create();

    $html = $this->actingAs($user)->get('/profile')->assertOk()->getContent();
    halamanDenganToggle($this, $html, 4);

    // id input password harus unik: aria-controls dan <label for> hanya boleh menunjuk satu elemen
    preg_match_all('/<input\b[^>]*\btype="password"[^>]*>/i', $html, $input);
    $ids = collect($input[0])->map(fn ($tag) => preg_match('/\bid="([^"]+)"/', $tag, $m) ? $m[1] : null)->all();
    expect($ids)->each->not->toBeNull()
        ->and(array_unique($ids))->toHaveCount(count($ids));
});

test('halaman setelan alumni (Bootstrap) punya tombol di tiga field dan pesan galat tetap tampil', function () {
    Role::findOrCreate('alumni');
    $alumni = User::factory()->create();
    $alumni->assignRole('alumni');

    $html = $this->actingAs($alumni)->get(route('alumni.settings'))->assertOk()->getContent();
    halamanDenganToggle($this, $html, 3);
    expect($html)->toContain('form-control');

    // Galat validasi: kelas is-invalid dan umpan balik tampil (d-block, karena input kini di dalam pembungkus)
    $res = $this->actingAs($alumni)->from(route('alumni.settings'))->put(route('alumni.update-password'), [
        'current_password' => 'salah', 'password' => 'Sandi-Baru-2026', 'password_confirmation' => 'Sandi-Baru-2026',
    ]);
    $res->assertRedirect(route('alumni.settings'));
    $html = $this->actingAs($alumni)->withSession(['errors' => session('errors')])->get(route('alumni.settings'))->getContent();
    expect($html)->toContain('invalid-feedback d-block')
        ->and($html)->toMatch('/<input type="password"[^>]*class="[^"]*form-control[^"]*is-invalid/');
});

test('nilai password tidak pernah dirender ke HTML, walau pemanggil mengirim value', function () {
    $html = Blade::render('<x-password-input id="p" name="p" value="Bocor123" />');

    expect($html)->not->toContain('Bocor123')->not->toContain('value=');
});

test('komponen: id diteruskan ke aria-controls, kelas digabung, wrapper-class ke pembungkus, jenis tak bisa diganti', function () {
    $html = Blade::render('<x-password-input id="pw" name="pw" class="block w-full" wrapper-class="mt-1 w-3/4" autocomplete="new-password" required type="text" />');

    expect($html)->toContain('aria-controls="pw"')
        ->and($html)->toContain('<div data-password-field data-variant="tailwind" class="mt-1 w-3/4"')
        ->and($html)->toMatch('/<input type="password"[^>]*id="pw"/')
        ->and($html)->toMatch('/<input[^>]*class="[^"]*block w-full[^"]*"/')
        ->and($html)->toContain('autocomplete="new-password"')
        ->and($html)->not->toContain('type="text"')
        ->and($html)->toContain('rounded-md')
        // tombol diposisikan terhadap pembungkus; input harus selebar pembungkus agar sejajar
        ->and($html)->toMatch('/<input[^>]*class="block w-full /')
        // label tombol tetap (status lewat aria-pressed), ikon 'coret' tersembunyi lewat style (bukan properti .hidden)
        ->and($html)->not->toContain('data-label-')
        ->and($html)->toMatch('/data-icon="hide" style="display:none"/');

    // id dengan karakter khusus: aria-controls harus sama persis dengan id (tidak ter-escape dua kali)
    $khusus = Blade::render('<x-password-input :id="$p" name="x" />', ['p' => 'a&b']);
    expect($khusus)->toContain('id="a&amp;b"')->toContain('aria-controls="a&amp;b"')->not->toContain('&amp;amp;');

    $bs = Blade::render('<x-password-input variant="bootstrap" id="b" name="b" class="is-invalid" />');
    expect($bs)->toMatch('/class="form-control is-invalid"/')->not->toContain('rounded-md')->toContain('background-image:none');
});

test('skrip membalikkan password ke tersembunyi saat submit dan saat pulih dari bfcache', function () {
    $html = $this->get('/login')->getContent();

    expect($html)->toContain("document.addEventListener('submit', sembunyikanSemua, true)")
        ->and($html)->toContain("window.addEventListener('pageshow'")
        ->and($html)->toContain('::-ms-reveal')
        // <svg> tidak punya properti .hidden: ikon harus diganti lewat style.display
        ->and($html)->toContain('style.display')
        ->and($html)->not->toMatch('/\.hidden\s*=/');
});
