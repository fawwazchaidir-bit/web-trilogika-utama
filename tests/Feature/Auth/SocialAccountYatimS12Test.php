<?php

use App\Models\SocialAccount;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Spatie\Permission\Models\Role;

/**
 * S12: akun Google tidak bisa login lagi setelah akunnya pernah dihapus. social_accounts.user_id semula
 * tanpa FK, jadi menghapus user meninggalkan baris yatim dan provider_id-nya terkunci. Perbaikan:
 * findOrCreateUser membersihkan baris yatim, dan FK user_id -> users.id ON DELETE CASCADE.
 *
 * Baris yatim di tes dibuat dengan menonaktifkan PRAGMA foreign_keys sesaat (meniru data produksi
 * lama yang dibuat sebelum FK ada). DB SQLite in-memory dibangun ulang per tes tanpa transaksi
 * pembungkus, jadi PRAGMA ini boleh diubah dan tidak bocor ke tes lain.
 */
beforeEach(function () {
    foreach (['admin', 'super-admin', 'guest', 'alumni'] as $nama) {
        Role::findOrCreate($nama);
    }
    config([
        'services.google.client_id' => 'cid',
        'services.google.client_secret' => 'secret',
        'services.google.redirect' => 'http://localhost/auth/google/callback',
    ]);
});

function s12BuatYatim(string $providerId, int $userId = 424242): void
{
    expect(DB::transactionLevel())->toBe(0);

    DB::statement('PRAGMA foreign_keys = OFF');
    DB::table('social_accounts')->insert([
        'user_id' => $userId, 'provider_id' => $providerId, 'provider_name' => 'google',
        'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::statement('PRAGMA foreign_keys = ON');
}

function s12Google(string $email, string $id): void
{
    $user = (new SocialiteUser)->map(['id' => $id, 'name' => 'Pengguna Google', 'email' => $email]);
    $user->user = ['email' => $email, 'verified_email' => true];

    $driver = Mockery::mock();
    $driver->shouldReceive('user')->once()->andReturn($user);
    Socialite::shouldReceive('driver')->with('google')->once()->andReturn($driver);
}

test('S12: baris social_accounts yatim dihapus lalu login Google membuat akun baru yang tertaut', function () {
    s12BuatYatim('g-yatim');
    expect(SocialAccount::where('provider_id', 'g-yatim')->first()->user)->toBeNull();

    s12Google('kembali@example.test', 'g-yatim');

    $this->get('/auth/google/callback')->assertRedirect(route('dashboard'));

    $baru = User::where('email', 'kembali@example.test')->firstOrFail();
    $this->assertAuthenticatedAs($baru);
    expect($baru->hasRole('guest'))->toBeTrue()
        ->and(SocialAccount::where('provider_id', 'g-yatim')->count())->toBe(1)
        ->and(SocialAccount::where('provider_id', 'g-yatim')->first()->user_id)->toBe($baru->id)
        ->and(SocialAccount::where('user_id', 424242)->exists())->toBeFalse();
});

test('S12: akun yang sudah daftar ulang dengan email sama bisa login Google walau ada baris yatim lama', function () {
    s12BuatYatim('g-yatim');
    $ulang = User::factory()->unverified()->create(['email' => 'daftar-ulang@example.test']);
    $ulang->assignRole('guest');

    s12Google('daftar-ulang@example.test', 'g-yatim');

    $this->get('/auth/google/callback')->assertRedirect(route('dashboard'));

    $this->assertAuthenticatedAs($ulang);
    expect(User::count())->toBe(1)
        ->and(SocialAccount::count())->toBe(1)
        ->and(SocialAccount::first()->user_id)->toBe($ulang->id);
});

test('S12: baris yatim tetap dibersihkan walau login Google ditolak (email tidak terverifikasi), tanpa error', function () {
    s12BuatYatim('g-yatim');

    $user = (new SocialiteUser)->map(['id' => 'g-yatim', 'name' => 'X', 'email' => 'x@example.test']);
    $user->user = ['email' => 'x@example.test', 'verified_email' => false];
    $driver = Mockery::mock();
    $driver->shouldReceive('user')->once()->andReturn($user);
    Socialite::shouldReceive('driver')->with('google')->once()->andReturn($driver);

    $this->get('/auth/google/callback')->assertRedirect(route('login'))->assertSessionHas('error');

    $this->assertGuest();
    expect(SocialAccount::count())->toBe(0)->and(User::count())->toBe(0);
});

test('S12: akun yang masih ada tetap dipakai: login ulang tidak menghapus baris social_accounts-nya', function () {
    $user = User::factory()->create(['email' => 'ada@example.test']);
    $user->assignRole('guest');
    $user->socialAccounts()->create(['provider_id' => 'g-ada', 'provider_name' => 'google']);

    s12Google('ada@example.test', 'g-ada');

    $this->get('/auth/google/callback')->assertRedirect(route('dashboard'));

    $this->assertAuthenticatedAs($user);
    expect(SocialAccount::count())->toBe(1)->and(User::count())->toBe(1);
});

test('S12: menghapus user ikut menghapus baris social_accounts miliknya (FK cascade)', function () {
    $user = User::factory()->create();
    $user->socialAccounts()->create(['provider_id' => 'g-cascade', 'provider_name' => 'google']);
    $lain = User::factory()->create();
    $lain->socialAccounts()->create(['provider_id' => 'g-lain', 'provider_name' => 'google']);

    $user->delete();

    expect(SocialAccount::where('provider_id', 'g-cascade')->exists())->toBeFalse()
        ->and(SocialAccount::where('provider_id', 'g-lain')->exists())->toBeTrue();
});

test('S12: social_accounts.user_id punya FK ke users ON DELETE CASCADE dan ditegakkan database', function () {
    $fk = collect(DB::select('PRAGMA foreign_key_list(social_accounts)'))->firstWhere('from', 'user_id');

    expect($fk)->not->toBeNull()
        ->and($fk->table)->toBe('users')
        ->and(strtoupper($fk->on_delete))->toBe('CASCADE');

    expect(fn () => DB::table('social_accounts')->insert([
        'user_id' => 999999, 'provider_id' => 'g-tanpa-user', 'provider_name' => 'google',
    ]))->toThrow(Illuminate\Database\QueryException::class);
});
