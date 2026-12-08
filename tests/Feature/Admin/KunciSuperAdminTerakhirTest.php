<?php

use App\Http\Controllers\UserController;
use App\Models\User;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Query\Grammars\MySqlGrammar;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;

/**
 * Pengaman "super-admin aktif terakhir" di dalam transaksi UserController (hapus, suspend, ubah role).
 *
 * UserPolicy menolak lebih dulu (403), jadi penjaga di dalam transaksi hanya tercapai saat dua permintaan serentak
 * sama-sama lolos Gate. Tes di sini melewati Gate lewat Gate::before supaya jalur penolakan 422 itu bisa diuji.
 * Balapan sungguhan tidak bisa diuji di SQLite (satu koneksi, tanpa kunci baris): pembuktiannya ada di MariaDB,
 * lihat butir "Pengaman super-admin aktif terakhir tahan balapan" di B.3 docs/CHECKLIST-DEPLOY-ADMIN-LOG-RESET-PASSWORD.md.
 */
beforeEach(function () {
    foreach (['super-admin', 'admin', 'alumni', 'guest'] as $role) {
        Role::findOrCreate($role);
    }
});

function ksaUser(string $role, string $name): User
{
    $user = User::factory()->create(['name' => $name]);
    $user->assignRole($role);

    return $user;
}

/** Lewati UserPolicy (yang menolak 403 lebih dulu) supaya penjaga di dalam transaksi yang teruji. */
function ksaLewatiPolicy(): void
{
    Gate::before(fn ($user, $ability) => in_array($ability, ['delete', 'suspend', 'changeRole'], true) ? true : null);
}

function ksaRequest(string $method, User $aktor, array $data = []): Request
{
    $request = Request::create('/admin/user', $method, $data);
    $request->headers->set('Accept', 'application/json');
    $request->setUserResolver(fn () => $aktor);

    return $request;
}

/** Satu-satunya super-admin aktif, ditemani satu super-admin ter-suspend (tidak boleh ikut dihitung). */
function ksaSuperTerakhir(): User
{
    $terakhir = ksaUser('super-admin', 'Super Terakhir');
    $cadangan = ksaUser('super-admin', 'Super Cadangan');
    $cadangan->forceFill(['suspended_at' => now()])->save();
    Activity::query()->delete();

    return $terakhir;
}

// ---- jalur penolakan 422 di dalam transaksi ---------------------------------------------------------------

test('hapus super-admin aktif terakhir (JSON): 422 dari penjaga di dalam transaksi, akun utuh, tanpa user_dihapus', function () {
    $terakhir = ksaSuperTerakhir();
    $aktor = ksaUser('admin', 'Aktor Admin');
    ksaLewatiPolicy();

    $this->actingAs($aktor)->deleteJson(route('admin.user.destroy', $terakhir))
        ->assertStatus(422)
        ->assertExactJson(['message' => 'Super-admin aktif terakhir tidak bisa dihapus.']);

    $this->assertModelExists($terakhir);
    expect($terakhir->fresh()->hasRole('super-admin'))->toBeTrue()
        ->and(Activity::where('event', 'user_dihapus')->exists())->toBeFalse();
});

test('hapus super-admin aktif terakhir (web): kembali dengan flash error, akun utuh, tanpa user_dihapus', function () {
    $terakhir = ksaSuperTerakhir();
    $aktor = ksaUser('admin', 'Aktor Admin');
    ksaLewatiPolicy();

    $this->actingAs($aktor)->from('/admin/user')->delete(route('admin.user.destroy', $terakhir))
        ->assertRedirect('/admin/user')
        ->assertSessionHas('error', 'Super-admin aktif terakhir tidak bisa dihapus.')
        ->assertSessionMissing('success');

    $this->assertModelExists($terakhir);
    expect(Activity::where('event', 'user_dihapus')->exists())->toBeFalse();
});

test('suspend super-admin aktif terakhir: 422 dari penjaga di dalam transaksi, tidak ter-suspend, tanpa log', function () {
    $terakhir = ksaSuperTerakhir();
    ksaLewatiPolicy();

    // Aktor = korban (satu-satunya super-admin aktif): satu-satunya cara route khusus super-admin ini lolos ke penjaga.
    $this->actingAs($terakhir)->postJson(route('admin.user.suspend', $terakhir))
        ->assertStatus(422)
        ->assertJson(['success' => false, 'message' => 'Super-admin aktif terakhir tidak bisa di-suspend.']);

    expect($terakhir->fresh()->isSuspended())->toBeFalse()
        ->and(Activity::where('event', 'akun_disuspend')->exists())->toBeFalse();
});

test('ubah role super-admin aktif terakhir: 422 dari penjaga di dalam transaksi, role tetap, tanpa log', function () {
    $terakhir = ksaSuperTerakhir();
    $aktor = ksaUser('admin', 'Aktor Admin');
    $this->actingAs($aktor);
    ksaLewatiPolicy();

    // Dipanggil langsung: route-nya khusus super-admin, dan aktor super-admin aktif berarti korban bukan yang terakhir.
    $respons = app(UserController::class)->updateRole(ksaRequest('PATCH', $aktor, ['role' => 'admin']), $terakhir->id);

    expect($respons->getStatusCode())->toBe(422)
        ->and($respons->getData(true))->toBe([
            'error' => 'Super-admin aktif terakhir tidak bisa diturunkan rolenya.',
            'message' => 'Super-admin aktif terakhir tidak bisa diturunkan rolenya.',
        ])
        ->and($terakhir->fresh()->hasRole('super-admin'))->toBeTrue()
        ->and(Activity::where('event', 'role_diubah')->exists())->toBeFalse();
});

test('dengan dua super-admin aktif, penjaga tidak menolak: hapus, suspend, dan ubah role tetap jalan', function () {
    $aktor = ksaUser('super-admin', 'Aktor Super');
    $a = ksaUser('super-admin', 'Korban A');
    $b = ksaUser('super-admin', 'Korban B');
    $c = ksaUser('super-admin', 'Korban C');

    $this->actingAs($aktor)->deleteJson(route('admin.user.destroy', $a))->assertOk();
    $this->actingAs($aktor)->postJson(route('admin.user.suspend', $b))->assertOk();
    $this->actingAs($aktor)->patchJson(route('admin.user.update-role', $c->id), ['role' => 'admin'])->assertOk();

    $this->assertModelMissing($a);
    expect($b->fresh()->isSuspended())->toBeTrue()
        ->and($c->fresh()->hasRole('admin'))->toBeTrue()
        ->and(User::activeSuperAdminCount())->toBe(1);
});

// ---- target hilang di tengah jalan (dua DELETE serentak ke akun yang sama) --------------------------------

test('hapus akun yang sudah dihapus permintaan lain saat transaksi mulai: 404 ramah, bukan 200 ganda atau 500', function () {
    $aktor = ksaUser('super-admin', 'Aktor Super');
    $korban = ksaUser('admin', 'Korban Dobel');
    // Instance yang sudah dimuat route binding sebelum permintaan lain menghapusnya.
    $basi = User::find($korban->id);
    $korban->delete();
    Activity::query()->delete();
    $this->actingAs($aktor);
    ksaLewatiPolicy();

    $respons = app(UserController::class)->destroy(ksaRequest('DELETE', $aktor), $basi);

    expect($respons->getStatusCode())->toBe(404)
        ->and($respons->getData(true))->toBe(['message' => 'Akun ini sudah tidak ada (mungkin baru saja dihapus). Muat ulang daftar user.'])
        ->and(Activity::where('event', 'user_dihapus')->exists())->toBeFalse();
});

// ---- kunci: locking read tanpa snapshot sebelumnya --------------------------------------------------------

test('kueri kunci super-admin: satu SELECT tanpa subquery, FOR UPDATE di MySQL/MariaDB', function () {
    // SQLite membuang FOR UPDATE, jadi bentuk SQL MySQL-nya diperiksa lewat grammar MySQL. Subquery (exists/whereHas,
    // yang dipakai scope role()) membaca tabelnya dengan SELECT biasa dan membentuk snapshot REPEATABLE READ sebelum
    // kunci sempat menunggu: setelah menunggu, pembacaan lanjutan melihat data basi.
    $sql = strtolower((new MySqlGrammar)->compileSelect(User::kuerySuperAdminAktifTerkunci()));

    expect($sql)->toEndWith('for update')
        ->and(substr_count($sql, 'select'))->toBe(1)
        ->and($sql)->toContain('`model_has_roles`')->toContain('`roles`')->toContain('suspended_at');
});

test('kueri kunci super-admin hanya mengembalikan super-admin yang aktif', function () {
    $aktif = ksaUser('super-admin', 'Aktif');
    $suspend = ksaUser('super-admin', 'Suspend');
    $suspend->forceFill(['suspended_at' => now()])->save();
    $biasa = ksaUser('admin', 'Admin Biasa');
    ksaUser('alumni', 'Alumni');
    // Role super-admin milik model LAIN yang kebetulan berid sama dengan user biasa tidak boleh ikut terhitung.
    DB::table('model_has_roles')->insert([
        'role_id' => Role::findByName('super-admin')->id, 'model_type' => 'App\\Models\\BukanUser', 'model_id' => $biasa->id,
    ]);

    expect(User::kunciSuperAdminAktif())->toBe([$aktif->id]);

    $kedua = ksaUser('super-admin', 'Kedua');
    expect(User::kunciSuperAdminAktif())->toBe([$aktif->id, $kedua->id]);
});

test('pernyataan pertama dalam transaksi pengaman adalah locking read tunggal (hapus, suspend, ubah role)', function () {
    $aktor = ksaUser('super-admin', 'Aktor Super');
    ksaUser('super-admin', 'Super Lain');
    $bersih = ksaUser('admin', 'Calon Hapus');
    $calonSuspend = ksaUser('super-admin', 'Calon Suspend');
    $calonTurun = ksaUser('super-admin', 'Calon Turun');

    // Satu "keranjang" per transaksi yang dibuka: pernyataan apa saja yang jalan setelah BEGIN, berurutan.
    $keranjang = [];
    Event::listen(TransactionBeginning::class, function () use (&$keranjang) {
        $keranjang[] = [];
    });
    DB::listen(function ($query) use (&$keranjang) {
        if ($keranjang !== []) {
            $keranjang[array_key_last($keranjang)][] = $query->sql;
        }
    });

    $aksi = [
        'hapus' => fn () => $this->actingAs($aktor)->deleteJson(route('admin.user.destroy', $bersih))->assertOk(),
        'suspend' => fn () => $this->actingAs($aktor)->postJson(route('admin.user.suspend', $calonSuspend))->assertOk(),
        'ubah role' => fn () => $this->actingAs($aktor)->patchJson(route('admin.user.update-role', $calonTurun->id), ['role' => 'admin'])->assertOk(),
    ];

    foreach ($aksi as $nama => $jalankan) {
        $keranjang = [];
        $jalankan();

        // Transaksi pengaman = keranjang yang pernyataan pertamanya menyentuh model_has_roles; kalau tidak ada,
        // SELECT biasa (mis. scope role() yang mencari tabel roles dulu) berjalan lebih awal dan snapshot terbentuk.
        $pertama = collect($keranjang)->map(fn ($sqls) => $sqls[0] ?? '')->first(fn ($sql) => str_contains($sql, 'model_has_roles'));
        expect($pertama)->not->toBeNull("aksi {$nama}: tidak ada transaksi yang diawali kueri kunci super-admin")
            ->and(substr_count(strtolower($pertama), 'select'))->toBe(1, "aksi {$nama}: kueri kunci memakai subquery");
    }
});
