<?php

use App\Actions\Alumni\PromoteToAlumni;
use App\Models\PesanProgram;
use App\Models\Program;
use App\Models\User;
use App\Providers\RouteServiceProvider;
use Spatie\Permission\Models\Role;

/**
 * R6: admin yang juga punya role alumni (mis. pernah uji pesan dengan email sendiri)
 * selalu mendarat di /alumni setelah login. Admin harus dicek lebih dulu, dan
 * promosi alumni tidak boleh menempelkan role alumni ke akun admin.
 */
beforeEach(function () {
    foreach (['super-admin', 'admin', 'guest', 'alumni'] as $nama) {
        Role::findOrCreate($nama);
    }
});

function akunR6DenganRole(array $roles): User
{
    $user = User::factory()->create();
    $user->assignRole($roles);

    return $user;
}

test('R6: admin yang juga alumni login ke dashboard, bukan /alumni', function () {
    $user = akunR6DenganRole(['admin', 'alumni']);

    $this->post('/login', ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect(RouteServiceProvider::HOME);

    $this->assertAuthenticatedAs($user);
});

test('R6: super-admin yang juga alumni login ke dashboard, bukan /alumni', function () {
    $user = akunR6DenganRole(['super-admin', 'alumni']);

    $this->post('/login', ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect(RouteServiceProvider::HOME);
});

test('R6: alumni biasa tetap login ke /alumni', function () {
    $user = akunR6DenganRole(['alumni']);

    $this->post('/login', ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect('/alumni');
});

test('R6: admin tanpa role alumni tetap login ke dashboard', function () {
    $user = akunR6DenganRole(['admin']);

    $this->post('/login', ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect(RouteServiceProvider::HOME);
});

test('R6: tujuan awal (intended) admin tetap dihormati', function () {
    $user = akunR6DenganRole(['admin', 'alumni']);

    $this->withSession(['url.intended' => url('/admin/user')])
        ->post('/login', ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect(url('/admin/user'));
});

test('R6: PromoteToAlumni tidak menambah role alumni ke admin atau super-admin', function (string $role) {
    $admin = akunR6DenganRole([$role]);

    // Kontrak PR-C: [akun, bool "akun baru dibuat"]. Akun admin sudah ada, jadi bukan akun baru (tidak ada undangan).
    [$hasil, $akunBaru] = app(PromoteToAlumni::class)->forEmail('Nama Apa Saja', $admin->email);

    expect($hasil->is($admin))->toBeTrue()
        ->and($akunBaru)->toBeFalse()
        ->and($admin->fresh()->hasRole('alumni'))->toBeFalse()
        ->and($admin->fresh()->hasRole($role))->toBeTrue();

    app(PromoteToAlumni::class)->ensureRole($admin->fresh());
    expect($admin->fresh()->hasRole('alumni'))->toBeFalse();
})->with(['admin', 'super-admin']);

test('R6: PromoteToAlumni tetap menjadikan guest dan akun baru sebagai alumni', function () {
    $guest = akunR6DenganRole(['guest']);

    [, $guestBaru] = app(PromoteToAlumni::class)->forEmail($guest->name, $guest->email);
    expect($guest->fresh()->hasRole('alumni'))->toBeTrue()
        ->and($guestBaru)->toBeFalse();

    // Akun baru tetap menjadi alumni, tetapi password acaknya TIDAK dikembalikan ke pemanggil (dulu: string 8
    // karakter yang ditampilkan ke admin). Yang dikembalikan hanya penanda "akun baru" agar pemanggil mengundangnya.
    [$baru, $akunBaru] = app(PromoteToAlumni::class)->forEmail('Alumni Baru', 'baru@example.test');
    expect($baru->hasRole('alumni'))->toBeTrue()
        ->and($akunBaru)->toBeTrue()
        ->and($baru->fresh()->password)->not->toBeEmpty();
});

test('R6: tombol promosi alumni untuk pesanan dengan email admin tidak menjadikan admin alumni', function () {
    $admin = akunR6DenganRole(['super-admin']);
    $program = Program::create(['title' => 'Program Uji', 'harga' => 1000000, 'content' => 'x', 'status' => 'active']);
    $pesanan = PesanProgram::unguarded(fn () => PesanProgram::create([
        'id_program' => $program->id,
        'nama' => 'Admin Uji', 'email' => $admin->email, 'no_hp' => '081234567890',
        'tempat_lahir' => 'Bandung', 'tgl_lahir' => '1995-03-04', 'jenis_kelamin' => 'Perempuan',
        'alamat_ktp' => 'Jl. KTP 1', 'alamat_domisili' => 'Jl. Domisili 2', 'pendidikan' => 'S1',
        'nama_sekolah' => 'Univ Uji',
    ]));
    $pesanan->forceFill(['status' => 'paid_full', 'harga' => 1000000])->save();

    $this->actingAs($admin)
        ->postJson(route('admin.pesan-program.promote-to-alumni', $pesanan->id))
        ->assertOk()
        ->assertJson(['success' => true]);

    expect($admin->fresh()->hasRole('alumni'))->toBeFalse();
});
