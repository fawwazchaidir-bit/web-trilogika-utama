<?php

use App\Models\User;
use App\View\Composers\SidebarComposer;
use Illuminate\Http\Request;
use Spatie\Permission\Models\Role;

/**
 * TUGAS S2 — status aktif grup menu sidebar dihitung di View Composer, bukan di Blade.
 */
function grupAktif(string $path): array
{
    return array_keys(array_filter((new SidebarComposer(Request::create($path)))->activeGroups()));
}

test('grup aktif mengikuti URL', function (string $path, array $diharapkan) {
    expect(grupAktif($path))->toEqualCanonicalizing($diharapkan);
})->with([
    'pendaftaran PBK' => ['/admin/pesan-program', ['pendaftaran']],
    'detail pendaftar' => ['/admin/pesan-program/5/edit', ['pendaftaran']],
    'pendaftaran webinar' => ['/admin/pesan-webinar', ['pendaftaran']],
    'program (pages)' => ['/admin/program/1/edit', ['pages', 'pagesSuperadmin']],
    'testimonial hanya di sidebar admin' => ['/admin/testimonial', ['pages']],
    'facebook ads' => ['/admin/fbAds', ['fb']],
    'pesan facebook' => ['/admin/fbMessage/3', ['fb']],
    'kode promo' => ['/admin/promo-code', ['promoReferral']],
    'laporan cashback' => ['/admin/cashback-report/2', ['promoReferral']],
    'e-sertifikat' => ['/admin/esertif', ['sertifikasi']],
    'surat' => ['/admin/surat/create', ['sertifikasi']],
    'skema' => ['/admin/schema', ['setting']],
    'user' => ['/admin/user', ['setting']],
    'data sertifikasi' => ['/admin/data-sertifikasi', ['setting']],
    'rekonsiliasi pembayaran' => ['/admin/pembayaran/rekonsiliasi', ['pembayaran']],
    'dashboard' => ['/dashboard', []],
    'halaman publik' => ['/program/abc', []],
]);

test('sidebar admin menandai grup yang aktif dan tidak berubah antar role', function (string $role) {
    Role::findOrCreate($role);
    $user = User::factory()->create();
    $user->assignRole($role);

    $html = $this->actingAs($user)->get('/admin/fbAds')->assertOk()->getContent();

    // Grup Facebook terbuka, grup Pendaftaran tidak.
    expect(substr_count($html, 'has-sub active open'))->toBe(1);
})->with(['admin', 'super-admin']);

test('view sidebar tidak berisi PHP mentah maupun query', function () {
    $isi = file_get_contents(resource_path('views/layouts/admin/sidebar.blade.php'));

    expect($isi)->not->toContain('@php')
        ->and($isi)->not->toMatch('/<\?php/')
        ->and($isi)->not->toMatch('/\bDB::|::where\(|::count\(|->count\(/');
});
