<?php

use App\Http\Middleware\EnsureFiturAktif;
use App\Support\FiturModul;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\Support\ModulFixtures as F;

/**
 * Middleware fitur:{modul}[,arsip] (butir 11) dan jaminan K5: nama, URI, dan metode semua route surat TIDAK berubah, hanya
 * middleware yang bertambah; route publik verifikasi tidak tersentuh; surat/create dan surat/check-nomor terdaftar sebelum
 * surat/{surat}.
 */
beforeEach(function () {
    $this->superAdmin = F::superAdmin();
    $this->admin = F::admin();

    // Route uji: dipasang saat test berjalan, memakai grup 'web' seperti route aplikasi.
    Route::middleware(['web', 'auth', 'fitur:tidak-ada'])->get('/uji-fitur/modul-salah', fn () => 'lolos');
    Route::middleware(['web', 'auth', 'fitur:surat,tebak'])->get('/uji-fitur/mode-salah', fn () => 'lolos');
    Route::middleware(['web', 'auth', 'fitur:surat'])->get('/uji-fitur/ubah', fn () => 'lolos');
    Route::middleware(['web', 'auth', 'fitur:surat,arsip'])->get('/uji-fitur/arsip', fn (Request $r) => response()->json([
        'mode_arsip' => $r->attributes->get('mode_arsip', false),
    ]));
});

test('butir 11: middleware dengan modul tak dikenal melempar exception yang terlihat, bukan lolos atau menolak diam-diam', function () {
    $this->withoutExceptionHandling();

    // Modul aktif atau nonaktif tidak penting: salah konfigurasi developer harus muncul pada SETIAP request.
    $this->actingAs($this->admin);
    expect(fn () => $this->get('/uji-fitur/modul-salah'))->toThrow(InvalidArgumentException::class, 'Modul fitur tidak dikenal: "tidak-ada"');

    FiturModul::atur('surat', false, $this->superAdmin, 'Uji');
    $this->actingAs($this->superAdmin);
    expect(fn () => $this->get('/uji-fitur/modul-salah'))->toThrow(InvalidArgumentException::class);
});

test('butir 11: tanpa penanganan khusus exception itu menjadi 500 (bukan 200 atau redirect)', function () {
    $this->actingAs($this->admin)->get('/uji-fitur/modul-salah')->assertStatus(500);
});

test('butir 11: mode selain "arsip" juga melempar exception, saat aktif maupun nonaktif', function () {
    $this->withoutExceptionHandling();
    $this->actingAs($this->superAdmin);

    expect(fn () => $this->get('/uji-fitur/mode-salah'))->toThrow(InvalidArgumentException::class, 'Mode middleware fitur tidak dikenal: "tebak"');

    FiturModul::atur('surat', false, $this->superAdmin, 'Uji');
    expect(fn () => $this->get('/uji-fitur/mode-salah'))->toThrow(InvalidArgumentException::class);
});

test('fitur:surat menolak semua orang saat nonaktif; fitur:surat,arsip hanya meloloskan super-admin dan menandai request', function () {
    // Aktif: lolos, tanpa tanda arsip.
    $this->actingAs($this->admin)->get('/uji-fitur/ubah')->assertOk()->assertSee('lolos');
    $this->actingAs($this->admin)->get('/uji-fitur/arsip')->assertOk()->assertJson(['mode_arsip' => false]);

    FiturModul::atur('surat', false, $this->superAdmin, 'Uji');

    $this->actingAs($this->superAdmin)->get('/uji-fitur/ubah')->assertRedirect(route('dashboard'));
    $this->actingAs($this->admin)->get('/uji-fitur/arsip')->assertRedirect(route('dashboard'));
    $this->actingAs($this->superAdmin)->get('/uji-fitur/arsip')->assertOk()->assertJson(['mode_arsip' => true]);
});

test('K5: snapshot route surat: nama, URI, metode, dan middleware fitur; tidak ada route surat yang hilang atau bertambah', function () {
    $diharapkan = [
        // nama => [metode, uri, middleware fitur]
        'admin.surat.check-nomor' => ['POST', 'admin/surat/check-nomor', 'fitur:surat'],
        'admin.surat.create' => ['GET|HEAD', 'admin/surat/create', 'fitur:surat'],
        'admin.surat.store' => ['POST', 'admin/surat', 'fitur:surat'],
        'admin.surat.edit' => ['GET|HEAD', 'admin/surat/{surat}/edit', 'fitur:surat'],
        'admin.surat.update' => ['PUT|PATCH', 'admin/surat/{surat}', 'fitur:surat'],
        'admin.surat.destroy' => ['DELETE', 'admin/surat/{surat}', 'fitur:surat'],
        'admin.surat.publish' => ['POST', 'admin/surat/{id}/publish', 'fitur:surat'],
        'admin.surat.index' => ['GET|HEAD', 'admin/surat', 'fitur:surat,arsip'],
        'admin.surat.show' => ['GET|HEAD', 'admin/surat/{surat}', 'fitur:surat,arsip'],
        'admin.surat.preview' => ['GET|HEAD', 'admin/surat/{id}/preview', 'fitur:surat,arsip'],
        'admin.surat.download' => ['GET|HEAD', 'admin/surat/{id}/download', 'fitur:surat,arsip'],
        // Publik: tanpa middleware fitur.
        'surat.verify' => ['GET|HEAD', 'surat/verify/{uuid}', null],
        'surat.verify.render' => ['GET|HEAD', 'surat/verify/{uuid}/render', null],
        'surat.verify.api' => ['GET|HEAD', 'api/surat/verify/{uuid}', null],
    ];

    $nyata = [];
    foreach (app('router')->getRoutes()->getRoutes() as $route) {
        $nama = (string) $route->getName();
        if (! str_contains($route->uri(), 'surat') && ! str_contains($nama, 'surat')) {
            continue;
        }
        $fitur = collect($route->gatherMiddleware())->filter(fn ($m) => is_string($m) && str_starts_with($m, 'fitur:'))->values();
        expect($fitur->count())->toBeLessThanOrEqual(1, "{$nama} memakai middleware fitur lebih dari sekali");

        $nyata[$nama] = [implode('|', $route->methods()), $route->uri(), $fitur->first()];
    }

    ksort($nyata);
    ksort($diharapkan);
    expect($nyata)->toBe($diharapkan);
});

test('K5: surat/create dan surat/check-nomor terdaftar sebelum surat/{surat} (urutan pencocokan)', function () {
    $urutan = collect(app('router')->getRoutes()->getRoutes())->map(fn ($r) => (string) $r->getName())->values();
    $posisi = fn (string $nama) => $urutan->search($nama);

    expect($posisi('admin.surat.create'))->toBeLessThan($posisi('admin.surat.show'))
        ->and($posisi('admin.surat.check-nomor'))->toBeLessThan($posisi('admin.surat.show'));

    // Dan terbukti dari perilaku: /admin/surat/create tidak tertangkap show({surat}).
    $this->actingAs($this->admin)->get('/admin/surat/create')->assertOk()->assertViewIs('surat.create');
});

test('K5: route Modul & Fitur hanya untuk super-admin, bernama admin.modul.index dan admin.modul.update', function () {
    $index = app('router')->getRoutes()->getByName('admin.modul.index');
    $update = app('router')->getRoutes()->getByName('admin.modul.update');

    expect($index->uri())->toBe('admin/modul')->and($index->methods())->toBe(['GET', 'HEAD'])
        ->and($update->uri())->toBe('admin/modul/{modul}')->and($update->methods())->toBe(['POST'])
        ->and($index->gatherMiddleware())->toContain('role:super-admin')
        ->and($update->gatherMiddleware())->toContain('role:super-admin');
});

test('alias middleware "fitur" menunjuk ke EnsureFiturAktif', function () {
    expect(app('router')->getMiddleware())->toHaveKey('fitur', EnsureFiturAktif::class);
});
