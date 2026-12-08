<?php

use App\Models\ESertif;
use App\Models\PesanProgram;
use App\Models\Peserta;
use App\Models\Program;
use App\Models\PromoCode;
use App\Models\ReferralCode;
use App\Models\Schema as SchemaModel;
use App\Models\SertifikatKompetensi;
use App\Models\Surat;
use App\Models\User;
use App\Support\DataTerkaitAkun;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

/**
 * T1: menghapus akun admin tidak boleh ikut menghapus surat, kode promo, dan kode referral buatannya
 * (FK created_by menjadi nullable + ON DELETE SET NULL); UserController::destroy menolak akun yang
 * masih punya data terkait; ProfileController::destroy menolak admin/super-admin.
 */
beforeEach(function () {
    foreach (['super-admin', 'admin', 'alumni', 'guest'] as $nama) {
        Role::findOrCreate($nama);
    }
});

function t1User(string $role, array $atribut = []): User
{
    $user = User::factory()->create($atribut);
    $user->assignRole($role);

    return $user;
}

function t1Surat(?User $pembuat, array $lain = []): Surat
{
    return Surat::create(array_merge([
        'tipe' => 'external', 'perihal' => 'Penawaran Kerja Sama', 'tanggal_surat' => '2026-12-01',
        'tujuan_nama' => 'Bapak Uji', 'tujuan_perusahaan' => 'PT Uji', 'isi_surat' => '<p>Isi</p>',
        'penandatangan_nama' => 'Direktur', 'penandatangan_jabatan' => 'Direktur', 'status' => 'published',
        'uuid' => (string) Illuminate\Support\Str::uuid(), 'created_by' => $pembuat?->id,
    ], $lain));
}

function t1Promo(?User $pembuat, string $kode = 'PROMO1'): PromoCode
{
    return PromoCode::create([
        'code' => $kode, 'name' => 'Promo '.$kode, 'value' => 50000, 'is_percentage' => false,
        'is_active' => true, 'used_count' => 0, 'created_by' => $pembuat?->id,
    ]);
}

function t1Referral(?User $pembuat, array $lain = []): ReferralCode
{
    return ReferralCode::create(array_merge([
        'code' => 'REF1', 'type' => 'cashback', 'name' => 'Ref 1', 'value' => 10, 'is_percentage' => true,
        'is_active' => true, 'used_count' => 0, 'created_by' => $pembuat?->id,
    ], $lain));
}

function t1Pesanan(array $atribut = []): PesanProgram
{
    return PesanProgram::unguarded(fn () => PesanProgram::create(array_merge([
        'id_program' => 1, 'nama' => 'Peserta Uji', 'email' => 'peserta-lain@example.com', 'no_hp' => '081234567890',
        'tempat_lahir' => 'Yogyakarta', 'tgl_lahir' => '1995-01-01', 'jenis_kelamin' => 'L',
        'alamat_ktp' => 'Jl. Uji', 'alamat_domisili' => 'Jl. Uji', 'pendidikan' => 'S1', 'harga' => 1000000,
    ], $atribut)));
}

/** Sertifikat (e-sertifikat atau kompetensi) milik peserta ber-email tertentu. */
function t1Sertifikat(string $kelas, string $email): Model
{
    $program = Program::unguarded(fn () => Program::create(['title' => 'Program T1', 'link' => 'program-t1-'.uniqid(), 'harga' => 1000, 'content' => 'isi', 'status' => 'active']));
    $schema = SchemaModel::unguarded(fn () => SchemaModel::create(['nomor' => 'SKM-T1-'.uniqid(), 'jenis' => 'KKNI', 'judul' => 'Skema T1']));
    $peserta = Peserta::unguarded(fn () => Peserta::create(['nama' => 'Peserta T1', 'email' => $email, 'alamat' => 'Jl. T1']));

    return $kelas::unguarded(fn () => $kelas::create([
        'peserta_id' => $peserta->id, 'program_id' => $program->id, 'schema_id' => $schema->id, 'status' => 'draft',
    ]));
}

// ----------------------------------------------------------------------
// Skema: hapus admin tidak lagi menghapus data buatannya
// ----------------------------------------------------------------------

test('T1: hapus admin pembuat kode tidak menghapus kode dan surat, created_by menjadi null', function () {
    $admin = t1User('admin');
    $surat = t1Surat($admin);
    $promo = t1Promo($admin);
    $referral = t1Referral($admin);
    // Order yang memakai kedua kode tidak boleh kehilangan kaitannya.
    $order = t1Pesanan();
    $order->forceFill(['promo_code_id' => $promo->id, 'referral_code_id' => $referral->id, 'cashback_amount' => 50000])->save();

    $admin->delete();

    expect(User::find($admin->id))->toBeNull();
    expect(Surat::find($surat->id))->not->toBeNull()->and(Surat::find($surat->id)->created_by)->toBeNull();
    expect(PromoCode::find($promo->id))->not->toBeNull()->and(PromoCode::find($promo->id)->created_by)->toBeNull();
    expect(ReferralCode::find($referral->id))->not->toBeNull()->and(ReferralCode::find($referral->id)->created_by)->toBeNull();

    $order->refresh();
    expect($order->promo_code_id)->toBe($promo->id)
        ->and($order->referral_code_id)->toBe($referral->id);
});

test('T1: kolom created_by pada surats, promo_codes, referral_codes nullable dan FK-nya ON DELETE SET NULL', function (string $tabel) {
    // Tanpa PRAGMA foreign_keys = ON, FK tidak ditegakkan dan tes hapus di atas tidak bermakna.
    expect((int) DB::selectOne('PRAGMA foreign_keys')->foreign_keys)->toBe(1);

    $kolom = collect(DB::select("PRAGMA table_info({$tabel})"))->firstWhere('name', 'created_by');
    expect((int) $kolom->notnull)->toBe(0);

    $fk = collect(DB::select("PRAGMA foreign_key_list({$tabel})"))->firstWhere('from', 'created_by');
    expect($fk->table)->toBe('users')
        ->and(strtoupper($fk->on_delete))->toBe('SET NULL');
})->with(['surats', 'promo_codes', 'referral_codes']);

test('T1: surat, kode promo, dan kode referral dengan created_by null tetap tampil (relasi creator aman)', function () {
    $super = t1User('super-admin');
    $surat = t1Surat(null);
    t1Promo(null);
    t1Referral(null);

    $this->actingAs($super)->get(route('admin.surat.show', $surat))
        ->assertOk()
        ->assertSee('Dibuat oleh');

    foreach (['admin.promo-code.index' => 'PROMO1', 'admin.referral-code.index' => 'REF1'] as $rute => $kode) {
        $res = $this->actingAs($super)
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'])
            ->get(route($rute));
        $res->assertOk();
        $baris = collect($res->json('data'))->firstWhere('code', $kode);
        expect($baris)->not->toBeNull()
            ->and($baris['creator_name'])->toBe('-');
    }
});

// ----------------------------------------------------------------------
// UserController::destroy
// ----------------------------------------------------------------------

dataset('data terkait akun', [
    'order sebagai alumni (alumni_user_id)' => 'order_alumni',
    'order dengan email yang sama' => 'order_email',
    'e-sertifikat milik peserta ber-email sama' => 'esertif',
    'sertifikat kompetensi milik peserta ber-email sama' => 'kompetensi',
    'surat buatannya' => 'surat',
    'kode promo buatannya' => 'promo',
    'kode referral buatannya' => 'referral_dibuat',
    'kode referral miliknya (alumni)' => 'referral_milik',
]);

function t1BuatDataTerkait(string $jenis, User $target): void
{
    match ($jenis) {
        'order_alumni' => t1Pesanan(['email' => 'lain@example.com'])->forceFill(['is_alumni' => true, 'alumni_user_id' => $target->id])->save(),
        'order_email' => t1Pesanan(['email' => $target->email]),
        'esertif' => t1Sertifikat(ESertif::class, $target->email),
        'kompetensi' => t1Sertifikat(SertifikatKompetensi::class, $target->email),
        'surat' => t1Surat($target),
        'promo' => t1Promo($target),
        'referral_dibuat' => t1Referral($target),
        'referral_milik' => t1Referral(null, ['user_id' => $target->id]),
    };
}

test('T1: hapus akun yang punya data terkait ditolak dengan pesan Suspend dan akun tetap ada', function (string $jenis) {
    $super = t1User('super-admin');
    $target = t1User('admin');
    t1BuatDataTerkait($jenis, $target);

    $this->actingAs($super)->from(route('admin.user.index'))
        ->delete(route('admin.user.destroy', $target))
        ->assertRedirect(route('admin.user.index'))
        ->assertSessionHas('error', 'Akun ini punya data terkait. Gunakan fitur Suspend.')
        ->assertSessionMissing('success');

    expect(User::find($target->id))->not->toBeNull();
    expect(DataTerkaitAkun::ada($target))->toBeTrue();
})->with('data terkait akun');

test('T1: hapus akun yang hanya terkait ke pesanan yang di-soft-delete tetap ditolak dan kaitan pesanan tidak putus', function (string $jenis) {
    $super = t1User('super-admin');
    $target = t1User('alumni');
    $pesanan = $jenis === 'alumni_user_id'
        ? t1Pesanan(['email' => 'lain@example.com'])->forceFill(['is_alumni' => true, 'alumni_user_id' => $target->id])
        : t1Pesanan(['email' => $target->email]);
    $pesanan->save();
    $pesanan->delete();

    expect(PesanProgram::count())->toBe(0)
        ->and(PesanProgram::withTrashed()->count())->toBe(1);
    expect(DataTerkaitAkun::ada($target))->toBeTrue();

    $this->actingAs($super)->from(route('admin.user.index'))
        ->delete(route('admin.user.destroy', $target))
        ->assertRedirect(route('admin.user.index'))
        ->assertSessionHas('error', 'Akun ini punya data terkait. Gunakan fitur Suspend.');

    expect(User::find($target->id))->not->toBeNull();
    if ($jenis === 'alumni_user_id') {
        expect(PesanProgram::withTrashed()->find($pesanan->id)->alumni_user_id)->toBe($target->id);
    }
})->with(['alumni_user_id', 'email']);

test('T1: pesanan soft-delete milik akun lain tidak menghalangi hapus akun bersih', function () {
    $super = t1User('super-admin');
    $target = t1User('guest', ['email' => 'bersih-trashed@example.com']);
    t1Pesanan(['email' => 'orang-lain@example.com'])->delete();

    expect(DataTerkaitAkun::ada($target))->toBeFalse();

    $this->actingAs($super)->delete(route('admin.user.destroy', $target))
        ->assertRedirect()
        ->assertSessionHas('success');

    expect(User::find($target->id))->toBeNull();
});

test('T1: permintaan JSON untuk hapus akun yang punya data terkait dijawab 409 dengan pesan yang sama', function () {
    $super = t1User('super-admin');
    $target = t1User('admin');
    t1Surat($target);

    $this->actingAs($super)->deleteJson(route('admin.user.destroy', $target))
        ->assertStatus(409)
        ->assertExactJson(['message' => 'Akun ini punya data terkait. Gunakan fitur Suspend.']);

    expect(User::find($target->id))->not->toBeNull();
});

test('T1: akun tanpa data terkait tetap bisa dihapus walau ada data milik akun lain', function () {
    $super = t1User('super-admin');
    $target = t1User('guest', ['email' => 'bersih@example.com']);
    $lain = t1User('admin');
    t1Surat($lain);
    t1Promo($lain);
    t1Referral($lain);
    t1Pesanan(['email' => 'bukan-bersih@example.com']);
    t1Sertifikat(ESertif::class, 'bukan-bersih@example.com');

    $this->actingAs($super)->delete(route('admin.user.destroy', $target))
        ->assertRedirect()
        ->assertSessionHas('success');

    expect(User::find($target->id))->toBeNull();
});

test('T1: permintaan JSON untuk hapus akun bersih dijawab 200 (bukan redirect) dan akun terhapus', function () {
    $super = t1User('super-admin');
    $target = t1User('guest', ['email' => 'bersih-json@example.com']);

    $this->actingAs($super)->from(route('admin.user.index'))
        ->deleteJson(route('admin.user.destroy', $target))
        ->assertOk()
        ->assertExactJson(['message' => 'data berhasil di hapus']);

    expect(User::find($target->id))->toBeNull();
});

test('T1: aturan data terkait tidak melangkahi UserPolicy (admin tetap tidak bisa menghapus super-admin)', function () {
    $admin = t1User('admin');
    $super = t1User('super-admin');

    $this->actingAs($admin)->delete(route('admin.user.destroy', $super))->assertForbidden();

    expect(User::find($super->id))->not->toBeNull();
});

// ----------------------------------------------------------------------
// ProfileController::destroy dan form Delete Account
// ----------------------------------------------------------------------

test('T1: admin dan super-admin yang mengirim DELETE /profile ditolak 403 dan akunnya tetap ada', function (string $role) {
    $user = t1User($role);

    $this->actingAs($user)->delete('/profile', ['password' => 'password'])->assertForbidden();

    expect(User::find($user->id))->not->toBeNull();
    $this->assertAuthenticatedAs($user);
})->with(['admin', 'super-admin']);

test('T1: guest dan alumni tetap bisa menghapus akunnya sendiri lewat /profile', function (string $role) {
    $user = t1User($role);

    $this->actingAs($user)->delete('/profile', ['password' => 'password'])
        ->assertSessionHasNoErrors()
        ->assertRedirect('/');

    expect(User::find($user->id))->toBeNull();
})->with(['guest', 'alumni']);

test('T1: form Delete Account disembunyikan untuk admin dan super-admin tetapi tampil untuk guest', function () {
    foreach (['admin', 'super-admin'] as $role) {
        $this->actingAs(t1User($role))->get('/profile')
            ->assertOk()
            ->assertDontSee('confirm-user-deletion');
    }

    $this->actingAs(t1User('guest'))->get('/profile')
        ->assertOk()
        ->assertSee('confirm-user-deletion');
});
