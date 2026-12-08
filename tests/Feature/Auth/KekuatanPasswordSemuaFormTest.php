<?php

use App\Models\User;
use App\Support\AdminInvitations;
use App\Support\LeakedDefaultPasswords;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Spatie\Permission\Models\Role;

/**
 * Aturan kekuatan password harus SAMA di setiap form yang menyimpan password pilihan pengguna.
 *
 * Latar belakang: aturan pusat ada di Password::defaults() (AppServiceProvider), tetapi form ganti password alumni
 * dulu memakai 'min:8' sendiri sehingga "password123" lolos di sana. Tes ini memukul SEMUA titik masuk dengan
 * dataset yang sama, jadi form baru yang lupa memakai aturan pusat langsung ketahuan.
 *
 * Tidak termasuk: password acak buatan sistem (undangan admin, promosi alumni, rotasi audit) karena bukan pilihan pengguna.
 */
beforeEach(function () {
    foreach (['super-admin', 'admin', 'alumni', 'guest'] as $role) {
        Role::findOrCreate($role);
    }
});

const KP_PASSWORD_LAMA = 'password';

dataset('titik masuk password', [
    'daftar akun' => ['daftar'],
    'reset lewat link lupa password' => ['reset-link'],
    'aktivasi lewat link undangan admin' => ['undangan'],
    'ganti password di halaman profil' => ['profil'],
    'ganti password alumni' => ['alumni'],
]);

dataset('password lemah', [
    'password123' => ['password123'],
    'Password123 (beda kapital)' => ['Password123'],
    'PASSWORD123 (huruf besar semua)' => ['PASSWORD123'],
    '12345678' => ['12345678'],
    'qwerty123' => ['qwerty123'],
    'trilogika123' => ['trilogika123'],
    'nama brand + tahun' => ['Trilogika2026'],
    'nama brand lengkap + tahun' => ['TrilogikaEdutama2026'],
    'nama brand + simbol + angka' => ['Trilogika@123'],
    'kata umum + angka berurutan' => ['Qwerty12345'],
    'admin + tahun' => ['Admin2026'],
    'password + angka lebih panjang' => ['Password1234'],
    'leetspeak + tahun' => ['P@ssw0rd2026'],
    'leetspeak angka 4 (P4ssword)' => ['P4ssword'],
    'leetspeak angka 5 + angka berurutan' => ['Pa55word123'],
    'nama peran + angka berurutan' => ['Alumni123'],
    'nama peran + tahun' => ['Alumni2026'],
    'pola papan ketik selang-seling' => ['1q2w3e4r'],
    'dua huruf + angka berurutan' => ['Aa123456'],
    'angka berurutan + satu huruf' => ['12345678a'],
    'password bawaan lama' => ['Superpasswd3logi'],
    'bawaan lama lain' => ['passwd3logi'],
    'kurang dari 8 karakter' => ['Ab1cd'],
    'tanpa angka' => ['sandiaman'],
    'tanpa huruf' => ['2026202620'],
    // Celah putaran review: potongan baris papan ketik, kata umum yang belum terdaftar, dan kata umum yang disambung.
    'potongan baris papan ketik (qwertyui)' => ['Qwertyui1'],
    'kata umum hello + angka berurutan' => ['Hello1234'],
    'kata umum testing + angka berurutan' => ['Testing123'],
    'kata umum sunshine + angka berurutan' => ['Sunshine123'],
    'dua kata umum disambung @' => ['Admin@Trilogika1'],
    'kalimat pendek dari kata umum' => ['Welcome-to-Trilogika-1'],
    'kata umum disambung tanpa pemisah (superpassword)' => ['Superpassword1'],
    'ilove + nama peran' => ['Ilovealumni1'],
    'dua kata dasar disambung (passwordalumni)' => ['Passwordalumni1'],
]);

dataset('password kuat', [
    'kombinasi acak' => ['Sandi-Aman-2026x'],
    'frasa sandi' => ['Hujan-Turun-Sore-9'],
    'mengandung kata umum tetapi bukan pola umum' => ['Password-Kuat-Sekali-2026'],
    'kata umum baru di tengah frasa' => ['Sunshine-Hujan-Sore-9'],
    'dua kata umum diselingi kata bebas' => ['Welcome-Kopi-Susu-12'],
]);

/** Siapkan akun + kirim form pada titik masuk $titik. Mengembalikan respons, email akun, dan error bag form itu. */
function kpKirim(Tests\TestCase $uji, string $titik, string $passwordBaru): array
{
    $data = ['password' => $passwordBaru, 'password_confirmation' => $passwordBaru];

    switch ($titik) {
        case 'daftar':
            $email = 'pendaftar-baru@example.test';
            $respons = $uji->post('/register', $data + ['name' => 'Pendaftar Baru', 'email' => $email]);

            return ['respons' => $respons, 'email' => $email, 'bag' => 'default'];

        case 'reset-link':
            $user = User::factory()->create(['password_set_at' => now()]);
            $user->assignRole('alumni');
            $token = Password::broker()->createToken($user);
            $respons = $uji->post('/reset-password', $data + ['token' => $token, 'email' => $user->email]);

            return ['respons' => $respons, 'email' => $user->email, 'bag' => 'default'];

        case 'undangan':
            $user = User::factory()->create(['password_set_at' => null]);
            $user->assignRole('admin');
            $token = Password::broker(AdminInvitations::BROKER)->createToken($user);
            $respons = $uji->post('/reset-password', $data + ['token' => $token, 'email' => $user->email, 'invite' => 1]);

            return ['respons' => $respons, 'email' => $user->email, 'bag' => 'default'];

        case 'profil':
            $user = User::factory()->create(['password_set_at' => now()]);
            $user->assignRole('alumni');
            $respons = $uji->actingAs($user)->from('/profile')->put('/password', $data + ['current_password' => KP_PASSWORD_LAMA]);

            return ['respons' => $respons, 'email' => $user->email, 'bag' => 'updatePassword'];

        case 'alumni':
            $user = User::factory()->create(['password_set_at' => now()]);
            $user->assignRole('alumni');
            $respons = $uji->actingAs($user)->from(route('alumni.settings'))
                ->put(route('alumni.update-password'), $data + ['current_password' => KP_PASSWORD_LAMA]);

            return ['respons' => $respons, 'email' => $user->email, 'bag' => 'default'];
    }

    throw new InvalidArgumentException("Titik masuk tidak dikenal: {$titik}");
}

function kpPesanPassword(string $bag): ?string
{
    return session('errors')?->getBag($bag)->first('password');
}

function kpTersimpan(string $email, string $password): bool
{
    $user = User::where('email', $email)->first();

    return $user !== null && Hash::check($password, (string) $user->password);
}

// ---- semua titik masuk, dataset yang sama ----------------------------------------------------------------------

test('password lemah ditolak di setiap form yang menyimpan password pengguna', function (string $titik, string $lemah) {
    $hasil = kpKirim($this, $titik, $lemah);

    expect(kpPesanPassword($hasil['bag']))->not->toBeNull()
        ->and(kpTersimpan($hasil['email'], $lemah))->toBeFalse();
})->with('titik masuk password')->with('password lemah');

test('password kuat diterima di setiap form yang menyimpan password pengguna', function (string $titik, string $kuat) {
    $hasil = kpKirim($this, $titik, $kuat);

    expect(kpPesanPassword($hasil['bag']))->toBeNull()
        ->and(kpTersimpan($hasil['email'], $kuat))->toBeTrue();
})->with('titik masuk password')->with('password kuat');

// ---- form alumni: current_password, pesan Indonesia di view ----------------------------------------------------

function kpAlumni(?string $password = KP_PASSWORD_LAMA): User
{
    $user = User::factory()->create(['password_set_at' => now()]);
    $user->forceFill(['password' => $password === null ? null : Hash::make($password)])->save();
    $user->assignRole('alumni');

    return $user;
}

/** Kirim form alumni lalu ikuti redirect-nya, persis yang dilihat alumni di peramban. */
function kpHalamanSetelahKirim(Tests\TestCase $uji, User $alumni, array $data): string
{
    return $uji->actingAs($alumni)->followingRedirects()->from(route('alumni.settings'))
        ->put(route('alumni.update-password'), $data)
        ->assertOk()
        ->getContent();
}

test('halaman alumni menampilkan pesan Indonesia untuk password terlalu umum', function () {
    $html = kpHalamanSetelahKirim($this, kpAlumni(), [
        'current_password' => KP_PASSWORD_LAMA, 'password' => 'password123', 'password_confirmation' => 'password123',
    ]);

    expect($html)->toContain('Password ini terlalu umum atau sudah pernah bocor. Pilih password lain.')
        ->and($html)->toMatch('/<input type="password"[^>]*id="password"[^>]*class="[^"]*is-invalid|<input type="password"[^>]*class="[^"]*is-invalid[^"]*"[^>]*id="password"/')
        ->and($html)->not->toContain('The password');
});

test('halaman alumni menampilkan pesan Indonesia untuk password tanpa angka dan terlalu pendek', function () {
    $alumni = kpAlumni();

    $html = kpHalamanSetelahKirim($this, $alumni, [
        'current_password' => KP_PASSWORD_LAMA, 'password' => 'sandiaman', 'password_confirmation' => 'sandiaman',
    ]);
    expect($html)->toContain('harus mengandung setidaknya satu angka')->and($html)->not->toContain('must contain');

    $html = kpHalamanSetelahKirim($this, $alumni, [
        'current_password' => KP_PASSWORD_LAMA, 'password' => 'Ab1', 'password_confirmation' => 'Ab1',
    ]);
    expect($html)->toContain('minimal 8 karakter')->and($html)->not->toContain('at least 8');
});

test('konfirmasi password yang tidak cocok ditolak dan tidak mengubah password', function () {
    $alumni = kpAlumni();

    $html = kpHalamanSetelahKirim($this, $alumni, [
        'current_password' => KP_PASSWORD_LAMA, 'password' => 'Sandi-Aman-2026x', 'password_confirmation' => 'Sandi-Lain-2026y',
    ]);

    expect($html)->toContain('Konfirmasi password tidak cocok')
        ->and(Hash::check(KP_PASSWORD_LAMA, $alumni->fresh()->password))->toBeTrue();
});

test('password saat ini yang salah ditolak walau password baru kuat, dan password tidak berubah', function () {
    $alumni = kpAlumni();

    $html = kpHalamanSetelahKirim($this, $alumni, [
        'current_password' => 'bukan-password-saya', 'password' => 'Sandi-Aman-2026x', 'password_confirmation' => 'Sandi-Aman-2026x',
    ]);

    expect($html)->toContain('Password saat ini salah')
        ->and($html)->toMatch('/<input type="password"[^>]*id="current_password"[^>]*is-invalid|<input type="password"[^>]*is-invalid[^>]*id="current_password"/')
        ->and(Hash::check(KP_PASSWORD_LAMA, $alumni->fresh()->password))->toBeTrue()
        ->and(Hash::check('Sandi-Aman-2026x', $alumni->fresh()->password))->toBeFalse();
});

test('password saat ini kosong ditolak', function () {
    $alumni = kpAlumni();

    $this->actingAs($alumni)->from(route('alumni.settings'))->put(route('alumni.update-password'), [
        'password' => 'Sandi-Aman-2026x', 'password_confirmation' => 'Sandi-Aman-2026x',
    ])->assertSessionHasErrors('current_password');

    expect(Hash::check(KP_PASSWORD_LAMA, $alumni->fresh()->password))->toBeTrue();
});

test('password saat ini salah dan password baru lemah dilaporkan sekaligus dalam satu kali kirim', function () {
    $alumni = kpAlumni();

    $this->actingAs($alumni)->from(route('alumni.settings'))->put(route('alumni.update-password'), [
        'current_password' => 'bukan-password-saya', 'password' => 'password123', 'password_confirmation' => 'password123',
    ])->assertSessionHasErrors(['current_password', 'password']);
});

test('alumni akun Google tanpa password tidak bisa mengganti lewat form ini dan tidak error server', function () {
    $alumni = kpAlumni(null);
    expect($alumni->password)->toBeNull();

    $this->actingAs($alumni)->from(route('alumni.settings'))->put(route('alumni.update-password'), [
        'current_password' => 'apa-saja', 'password' => 'Sandi-Aman-2026x', 'password_confirmation' => 'Sandi-Aman-2026x',
    ])->assertRedirect(route('alumni.settings'))->assertSessionHasErrors('current_password');

    // Tetap tanpa password: jalur yang benar untuk mereka adalah "Lupa Password" (lihat LoginRequest).
    expect($alumni->fresh()->password)->toBeNull();
});

test('alumni yang mengisi benar tetap berhasil dan sesinya tetap hidup', function () {
    $alumni = kpAlumni();

    $this->actingAs($alumni)->from(route('alumni.settings'))->put(route('alumni.update-password'), [
        'current_password' => KP_PASSWORD_LAMA, 'password' => 'Sandi-Aman-2026x', 'password_confirmation' => 'Sandi-Aman-2026x',
    ])->assertSessionHasNoErrors()->assertSessionHas('success', 'Password berhasil diubah!');

    expect(Hash::check('Sandi-Aman-2026x', $alumni->fresh()->password))->toBeTrue()
        ->and($alumni->fresh()->password_set_at)->not->toBeNull();
});

// ---- daftar password umum: pola, bukan hanya string persis -----------------------------------------------------

test('daftar password umum menolak pola kata umum + angka/simbol di belakang, apa pun kapitalnya', function (string $lemah) {
    expect(LeakedDefaultPasswords::isLeaked($lemah))->toBeTrue();
})->with([
    'brand + tahun' => ['Trilogika2026'],
    'brand kapital semua + tahun' => ['TRILOGIKA2026'],
    'brand lengkap + angka' => ['TrilogikaEdutama99'],
    'brand + simbol + angka' => ['Trilogika@123'],
    'brand + angka + simbol' => ['trilogika2026!'],
    'qwerty + angka' => ['Qwerty12345'],
    'password + angka' => ['Password2026'],
    'password + angka + tanda seru' => ['Password1!'],
    'admin + angka' => ['Admin2026'],
    'leetspeak password + angka' => ['P@ssw0rd2026'],
    'leetspeak dengan $' => ['Pa$$word123'],
    'brand dengan pemisah + tahun' => ['Trilogika-Edutama-2026'],
    'password dengan titik + angka' => ['Pass.word.123'],
    'superadmin + angka' => ['SuperAdmin2026'],
    'iloveyou + angka' => ['iloveyou2026'],
    'bawaan lama persis' => ['Superpasswd3logi'],
    // Varian yang dulu lolos: leetspeak angka (4 5 1 ! 7), nama peran, pola papan ketik, deretan angka.
    'leetspeak 4 tanpa ekor' => ['P4ssword'],
    'leetspeak 5 + angka berurutan' => ['Pa55word123'],
    'leetspeak 4 dan $ dan 0' => ['P4$$w0rd'],
    'leetspeak admin dengan 1' => ['Adm1n2026'],
    'leetspeak admin dengan !' => ['Adm!n2026'],
    'leetspeak brand + tahun' => ['Tr1l0g1k42026'],
    'leetspeak welcome dengan 0 dan 3 di ujung' => ['Welc0m3'],
    'leetspeak letmein dengan 3 dan 1' => ['L3tm31n!'],
    'leetspeak angka 1 sebagai l' => ['We1come2026'],
    'leetspeak angka 1 sebagai l di awal' => ['1etmein99'],
    'nama peran + angka berurutan' => ['Alumni123'],
    'nama peran + tahun' => ['Alumni2026'],
    'nama peran kapital semua + tahun' => ['ALUMNI2026'],
    'nama peran + brand + tahun' => ['Alumni-Trilogika-2026'],
    'brand + nama peran' => ['TrilogikaAlumni1'],
    'peserta + tahun' => ['Peserta2026'],
    'mahasiswa + angka' => ['Mahasiswa123'],
    'qwer + angka' => ['Qwer1234'],
    'asdf + angka' => ['Asdf1234'],
    'pola papan ketik selang-seling' => ['1q2w3e4r'],
    'pola papan ketik selang-seling panjang' => ['1q2w3e4r5t'],
    'pola papan ketik 1qaz2wsx' => ['1qaz2wsx'],
    'dua huruf + angka berurutan' => ['Aa123456'],
    'satu huruf + angka berurutan' => ['a1234567'],
    'angka berurutan + satu huruf' => ['12345678a'],
    'dua huruf + angka menurun' => ['Zz98765432'],
    'dua huruf + angka sama berulang' => ['Aa11111111'],
]);

test('daftar password umum menolak celah putaran review: potongan baris papan ketik, kata umum baru, dan kata umum yang disambung', function (string $lemah) {
    expect(LeakedDefaultPasswords::isLeaked($lemah))->toBeTrue();
})->with([
    // Tepat sembilan contoh dari review
    'qwertyui' => ['Qwertyui1'],
    'hello' => ['Hello1234'],
    'testing' => ['Testing123'],
    'sunshine' => ['Sunshine123'],
    'admin@trilogika' => ['Admin@Trilogika1'],
    'welcome-to-trilogika' => ['Welcome-to-Trilogika-1'],
    'superpassword' => ['Superpassword1'],
    'ilovealumni' => ['Ilovealumni1'],
    'passwordalumni' => ['Passwordalumni1'],
    // Varian di luar contoh review: celahnya harus tertutup sebagai pola, bukan sebagai sembilan string itu saja
    'potongan baris tengah papan ketik' => ['Asdfghj12'],
    'potongan baris bawah papan ketik' => ['Zxcvbn2026'],
    'potongan baris atas dari tengah' => ['Wertyuio99'],
    'potongan baris papan ketik dibaca terbalik' => ['Poiuytre12'],
    'potongan baris dengan leetspeak' => ['Qw3rtyui9'],
    'hello + brand' => ['Hello-Trilogika-2026'],
    'welcome + admin' => ['Welcome-Admin-2026'],
    'my + password' => ['Mypassword123'],
    'ilove + brand' => ['Ilovetrilogika2026'],
    'super + admin dengan leetspeak' => ['Sup3rAdm1n99'],
    'tiga kata dasar disambung' => ['Admin-Alumni-Test-9'],
    'hello + world' => ['Hello_World_Admin1'],
    'empat kata umum disambung (batas atas rangkaian)' => ['Admin-Alumni-Test-Login-9'],
    'potongan baris papan ketik 5 huruf (batas bawah)' => ['Sdfgh2026'],
    'simbol # sebagai pemisah' => ['Admin#Trilogika1'],
    'simbol ! sebagai pemisah' => ['Welcome!To!Trilogika9'],
    'kata umum lain + tahun' => ['Football2026'],
    'kata umum lain + angka berurutan' => ['Superman123'],
    'kata umum Indonesia + tahun' => ['Selamatdatang2026'],
]);

test('daftar password umum tidak menolak password yang hanya kebetulan memuat kata umum', function (string $aman) {
    expect(LeakedDefaultPasswords::isLeaked($aman))->toBeFalse();
})->with([
    'frasa panjang' => ['Password-Kuat-Sekali-2026'],
    'kata umum di tengah' => ['Kopi-Admin-Susu-77x'],
    'brand di tengah' => ['Belajar-Trilogika-Seru-9'],
    'acak' => ['Sandi-Aman-2026x'],
    'kata umum + huruf di belakang' => ['Passwordx2026'],
    'angka di tengah kata umum' => ['Pass2026word'],
    'nama peran di tengah frasa' => ['Alumni-Kopi-Susu-77x'],
    'nama peran + huruf di belakang' => ['Alumnix2026'],
    'leetspeak di tengah frasa' => ['Tr4nsportasi-Umum-81'],
    'frasa dengan angka berurutan tetapi banyak huruf' => ['Kopi-Susu-1234-Enak'],
    'acak dengan sedikit huruf tanpa deretan angka' => ['Zq83729164'],
    'brand di tengah dengan leetspeak' => ['Bel4jar-Tr1logika-Seru-9'],
    // Pasangan kata umum + kata bebas, dan potongan baris papan ketik yang ditambah huruf lain, tetap diterima
    'kata umum baru di tengah frasa' => ['Sunshine-Hujan-Sore-9'],
    'hello di tengah frasa' => ['Hello-Dunia-Kita-2026'],
    'dua kata umum diselingi kata bebas' => ['Welcome-Kopi-Susu-12'],
    'testing + kata bebas' => ['Testing-Kopi-Susu-77x'],
    'kata umum disambung kata bebas' => ['Superkopi-Admin-Pagi-3'],
    'potongan baris papan ketik + huruf lain' => ['Qwertyuix2026'],
    'potongan baris papan ketik di tengah frasa' => ['Qwerty-Kopi-Pagi-5'],
    'potongan baris pendek (di bawah 5 huruf) + kata bebas' => ['Asdf-Kopi-Susu-5x'],
    'ilove + kata bebas' => ['Ilovekopi-Susu-2026'],
    // Batas aturan: rangkaian yang hanya berisi kata penyambung, lebih dari empat kata, atau potongan baris < 5 huruf
    'hanya kata penyambung, tanpa satu pun kata dasar' => ['My-New-Love-2026'],
    'lima kata umum disambung (lewat batas rangkaian)' => ['Admin-Alumni-Test-Login-Root-9'],
    'potongan baris papan ketik 4 huruf (di bawah batas)' => ['Sdfg2026'],
]);

// ---- penjaga: form baru tidak boleh punya aturan kekuatan sendiri -----------------------------------------------

test('setiap aturan validasi password baru (confirmed) di app/Http memakai Password::defaults()', function () {
    $pelanggar = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path('Http'))) as $berkas) {
        if (! $berkas->isFile() || $berkas->getExtension() !== 'php') {
            continue;
        }

        foreach (file($berkas->getPathname()) as $nomor => $baris) {
            // Baris aturan validasi untuk field "password" yang meminta konfirmasi = form pemilihan password baru.
            if (preg_match('/[\'"]password[\'"]\s*=>/', $baris) && str_contains($baris, 'confirmed') && ! str_contains($baris, 'Password::defaults()')) {
                $pelanggar[] = str_replace(base_path().'/', '', $berkas->getPathname()).':'.($nomor + 1);
            }
        }
    }

    expect($pelanggar)->toBe([]);
});
