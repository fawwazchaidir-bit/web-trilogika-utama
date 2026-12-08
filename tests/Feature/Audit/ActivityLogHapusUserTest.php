<?php

use App\Models\Surat;
use App\Models\User;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;

/**
 * Urutan di UserController::destroy: authorize -> guard DataTerkaitAkun -> catat 'user_dihapus' -> delete().
 * Hapus yang DITOLAK guard tidak boleh meninggalkan baris 'user_dihapus' (log menyatakan akun terhapus padahal
 * masih ada), dan kontrak respons PR #43 (409 JSON / redirect + pesan) tidak boleh berubah karena pencatatan.
 */
beforeEach(function () {
    foreach (['super-admin', 'admin', 'alumni', 'guest'] as $role) {
        Role::findOrCreate($role);
    }

    $this->super = User::factory()->create(['email' => 'super-hapus@example.test']);
    $this->super->assignRole('super-admin');
});

function hapusUserTarget(string $role = 'admin', array $atribut = []): User
{
    $user = User::factory()->create($atribut);
    $user->assignRole($role);

    return $user;
}

/** Target yang punya data terkait (surat buatannya), sehingga guard DataTerkaitAkun menolak penghapusan. */
function hapusUserDenganSurat(): User
{
    $target = hapusUserTarget('admin');
    Surat::create([
        'tipe' => 'external', 'perihal' => 'Penawaran', 'tanggal_surat' => '2026-12-01',
        'tujuan_nama' => 'Bapak Uji', 'tujuan_perusahaan' => 'PT Uji', 'isi_surat' => '<p>Isi</p>',
        'penandatangan_nama' => 'Direktur', 'penandatangan_jabatan' => 'Direktur', 'status' => 'published',
        'uuid' => (string) Str::uuid(), 'created_by' => $target->id,
    ]);

    return $target;
}

test('hapus user yang ditolak guard (web) tidak mencatat user_dihapus dan responsnya sama dengan main', function () {
    $target = hapusUserDenganSurat();
    Activity::query()->delete();

    $this->actingAs($this->super)->from(route('admin.user.index'))
        ->delete(route('admin.user.destroy', $target))
        ->assertRedirect(route('admin.user.index'))
        ->assertSessionHas('error', 'Akun ini punya data terkait. Gunakan fitur Suspend.')
        ->assertSessionMissing('success');

    expect(User::find($target->id))->not->toBeNull()
        ->and(Activity::where('event', 'user_dihapus')->count())->toBe(0);
});

test('hapus user yang ditolak guard (JSON) menjawab 409 persis versi main dan tidak mencatat user_dihapus', function () {
    $target = hapusUserDenganSurat();
    Activity::query()->delete();

    $this->actingAs($this->super)->deleteJson(route('admin.user.destroy', $target))
        ->assertStatus(409)
        ->assertExactJson(['message' => 'Akun ini punya data terkait. Gunakan fitur Suspend.']);

    expect(User::find($target->id))->not->toBeNull()
        ->and(Activity::where('event', 'user_dihapus')->count())->toBe(0);
});

test('hapus user yang tidak boleh oleh policy (403) tidak mencatat user_dihapus', function () {
    $admin = hapusUserTarget('admin');
    Activity::query()->delete();

    $this->actingAs($admin)->delete(route('admin.user.destroy', $this->super))->assertForbidden();

    expect(User::find($this->super->id))->not->toBeNull()
        ->and(Activity::where('event', 'user_dihapus')->count())->toBe(0);
});

test('hapus user yang sukses (web) mencatat tepat satu user_dihapus dengan nama, email, role akun', function () {
    $target = hapusUserTarget('guest', ['name' => 'Guest Bersih', 'email' => 'guest-bersih@example.test']);
    Activity::query()->delete();

    $this->actingAs($this->super)->from(route('admin.user.index'))
        ->delete(route('admin.user.destroy', $target))
        ->assertRedirect(route('admin.user.index'))
        ->assertSessionHas('success', 'data berhasil di hapus');

    expect(User::find($target->id))->toBeNull();

    $baris = Activity::where('event', 'user_dihapus')->get();
    expect($baris)->toHaveCount(1)
        ->and($baris->first()->subject_id)->toBe($target->id)
        ->and($baris->first()->causer_id)->toBe($this->super->id)
        ->and($baris->first()->properties->all())->toBe([
            'nama' => 'Guest Bersih', 'email' => 'guest-bersih@example.test', 'role' => 'guest',
        ]);
});

test('hapus user yang sukses (JSON) menjawab 200 persis versi main dan mencatat tepat satu user_dihapus', function () {
    $target = hapusUserTarget('guest', ['email' => 'guest-json@example.test']);
    Activity::query()->delete();

    $this->actingAs($this->super)->deleteJson(route('admin.user.destroy', $target))
        ->assertOk()
        ->assertExactJson(['message' => 'data berhasil di hapus']);

    expect(User::find($target->id))->toBeNull()
        ->and(Activity::where('event', 'user_dihapus')->count())->toBe(1);
});
