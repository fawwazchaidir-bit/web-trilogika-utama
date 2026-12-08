<?php

use App\Models\User;
use App\Support\AdminInvitations;
use Illuminate\Support\Facades\Password;
use Spatie\Permission\Models\Role;

/**
 * Pesan penolakan password umum (aturan NotLeakedPassword) harus sampai ke mata pengguna di SETIAP form yang
 * menyimpan password pilihan sendiri, berbahasa Indonesia, dan menjelaskan ALASAN penolakan plus apa yang bisa
 * dilakukan. Tanpa penjelasan, pengguna yang password-nya "Trilogika2026" ditolak tanpa tahu mengapa, lalu mencoba
 * "Trilogika2027" dan seterusnya.
 *
 * Yang diuji adalah HTML yang benar-benar dilihat pengguna (setelah redirect), bukan hanya error bag di sesi:
 * view yang lupa memanggil komponen galat password akan lolos dari tes sesi tetapi tampil bisu di peramban.
 */
beforeEach(function () {
    foreach (['super-admin', 'admin', 'alumni', 'guest'] as $role) {
        Role::findOrCreate($role);
    }
});

dataset('form password', [
    'daftar akun' => ['daftar'],
    'reset lewat link lupa password' => ['reset-link'],
    'aktivasi lewat link undangan admin' => ['undangan'],
    'ganti password di halaman profil' => ['profil'],
    'ganti password alumni' => ['alumni'],
]);

dataset('password umum', [
    'urutan angka' => ['password123'],
    'nama brand + tahun' => ['Trilogika2026'],
    'baris papan ketik' => ['Qwerty12345'],
]);

/** Kirim form di $form dengan password umum, ikuti redirect, kembalikan HTML halaman yang dilihat pengguna. */
function puHalamanSetelahKirim(Tests\TestCase $uji, string $form, string $password): string
{
    $data = ['password' => $password, 'password_confirmation' => $password];

    $akun = fn (string $role, bool $sudahAktif = true) => tap(
        User::factory()->create(['password_set_at' => $sudahAktif ? now() : null]),
        fn (User $u) => $u->assignRole($role),
    );

    switch ($form) {
        case 'daftar':
            $respons = $uji->followingRedirects()->from('/register')
                ->post('/register', $data + ['name' => 'Pendaftar Baru', 'email' => 'pendaftar-umum@example.test']);
            break;

        case 'reset-link':
            $user = $akun('alumni');
            $token = Password::broker()->createToken($user);
            $respons = $uji->followingRedirects()
                ->from(route('password.reset', ['token' => $token, 'email' => $user->email]))
                ->post('/reset-password', $data + ['token' => $token, 'email' => $user->email]);
            break;

        case 'undangan':
            $user = $akun('admin', sudahAktif: false);
            $token = Password::broker(AdminInvitations::BROKER)->createToken($user);
            $respons = $uji->followingRedirects()
                ->from(route('password.reset', ['token' => $token, 'email' => $user->email, 'invite' => 1]))
                ->post('/reset-password', $data + ['token' => $token, 'email' => $user->email, 'invite' => 1]);
            break;

        case 'profil':
            $respons = $uji->actingAs($akun('alumni'))->followingRedirects()->from('/profile')
                ->put('/password', $data + ['current_password' => 'password']);
            break;

        case 'alumni':
            $respons = $uji->actingAs($akun('alumni'))->followingRedirects()->from(route('alumni.settings'))
                ->put(route('alumni.update-password'), $data + ['current_password' => 'password']);
            break;

        default:
            throw new InvalidArgumentException("Form tidak dikenal: {$form}");
    }

    return $respons->assertOk()->getContent();
}

test('pesan password umum menjelaskan alasannya dan memberi arahan, dalam bahasa Indonesia', function () {
    $pesan = __('validation.password.leaked');

    expect($pesan)->not->toBe('validation.password.leaked')
        // alasan: password-nya yang bermasalah (umum, mudah ditebak), bukan sekadar "tidak valid"
        ->toContain('terlalu umum')
        ->toContain('mudah ditebak')
        // arahan: apa yang harus dilakukan pengguna selanjutnya
        ->toContain('Pilih')
        // bukan teks bahasa Inggris bawaan paket
        ->not->toContain('The password')
        ->not->toContain('too common');
});

test('halaman form menampilkan pesan password umum lengkap dengan alasannya', function (string $form, string $password) {
    $html = puHalamanSetelahKirim($this, $form, $password);

    expect($html)->toContain(e(__('validation.password.leaked')))
        ->and($html)->toContain('mudah ditebak')
        ->and($html)->not->toContain('validation.password.leaked')
        ->and($html)->not->toContain('The password');
})->with('form password')->with('password umum');

test('password yang kuat tidak memicu pesan password umum di form mana pun', function (string $form) {
    $html = puHalamanSetelahKirim($this, $form, 'Hujan-Turun-Sore-9');

    expect($html)->not->toContain('terlalu umum');
})->with('form password');
