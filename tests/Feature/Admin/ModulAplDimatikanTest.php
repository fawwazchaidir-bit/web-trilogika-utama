<?php

use App\Models\User;
use Spatie\Permission\Models\Role;

/**
 * Paket 8: alur APL di web utama dimatikan (sumber kebenarannya aplikasi LSP).
 * phpunit.xml menyalakannya supaya test lama atas kodenya tetap jalan; di sini dimatikan lagi.
 */
function aplPengguna(string $role): User
{
    Role::findOrCreate($role, 'web');

    return User::factory()->create()->assignRole($role);
}

test('default konfigurasi modul APL adalah mati', function () {
    $lama = getenv('MODUL_APL_AKTIF');
    putenv('MODUL_APL_AKTIF');
    unset($_ENV['MODUL_APL_AKTIF'], $_SERVER['MODUL_APL_AKTIF']);

    try {
        expect((require config_path('fitur.php'))['modul_apl'])->toBeFalse();
    } finally {
        putenv("MODUL_APL_AKTIF={$lama}");
        $_ENV['MODUL_APL_AKTIF'] = $_SERVER['MODUL_APL_AKTIF'] = $lama;
    }
});

test('semua rute alur APL menjawab 404 saat dimatikan', function () {
    config(['fitur.modul_apl' => false]);

    $this->actingAs(aplPengguna('guest'));
    foreach (['/apl-01', '/from-app', '/bukti-persyaratan', '/daftar-sertifikasi', '/show-sertifikasi/1'] as $url) {
        $this->get($url)->assertNotFound();
    }
    foreach (['/form-app', '/bukti-persyaratan', '/daftar-sertifikasi', '/regence', '/district', '/village'] as $url) {
        $this->post($url)->assertNotFound();
    }

    $this->actingAs(aplPengguna('super-admin'));
    $this->get('/admin/data-sertifikasi')->assertNotFound();
    $this->get('/admin/downloadPdf/1')->assertNotFound();
    $this->patchJson('/admin/update_status_sertifikasi', ['id' => 1, 'status' => 'diterima'])->assertNotFound();
});

test('menu APL disembunyikan, Skema dan penerbitan sertifikat tidak terpengaruh', function () {
    config(['fitur.modul_apl' => false]);

    $this->actingAs(aplPengguna('guest'))->get('/dashboard')->assertOk()->assertDontSee('Form APL 01');

    $this->actingAs(aplPengguna('admin'))->get('/admin/schema')->assertOk()
        ->assertSee(route('admin.schema.index'), false)
        ->assertDontSee(route('admin.data-sertifikasi.index'), false);
});

test('saat dinyalakan lagi, menu dan halaman APL kembali (untuk ekspor data lama)', function () {
    config(['fitur.modul_apl' => true]);

    $this->actingAs(aplPengguna('guest'))->get('/dashboard')->assertOk()->assertSee('Form APL 01');
    $this->actingAs(aplPengguna('admin'))->get('/admin/data-sertifikasi')->assertOk();
});
