<?php

use App\Support\FiturModul;
use Tests\Support\ModulFixtures as F;

/**
 * Butir 4: verifikasi QR publik TIDAK ikut mati. Surat yang sudah terbit dan tercetak ber-QR harus tetap bisa
 * diverifikasi saat fitur Surat dinonaktifkan: tiga URL publik tetap 200 untuk surat terbit, tanpa login.
 */
beforeEach(function () {
    F::tiruQr();
    $this->superAdmin = F::superAdmin();
    $this->terbit = F::surat('published', ['nomor_surat' => '007/TE-EKS/XII/2026']);
});

test('butir 4: saat nonaktif tiga URL verifikasi publik tetap 200 untuk surat terbit (tamu)', function () {
    FiturModul::atur('surat', false, $this->superAdmin, 'Surat dipindah ke Portal');
    expect(FiturModul::aktif('surat'))->toBeFalse();

    $uuid = $this->terbit->uuid;

    $this->get("/surat/verify/{$uuid}")
        ->assertOk()
        ->assertSee('Surat ini VALID dan dikeluarkan resmi oleh Trilogika Edutama');

    $this->get("/surat/verify/{$uuid}/render")
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf');

    $this->getJson("/api/surat/verify/{$uuid}")
        ->assertOk()
        ->assertJson(['valid' => true, 'data' => ['nomor_surat' => '007/TE-EKS/XII/2026']]);
});

test('butir 4: hasilnya sama saat aktif dan saat nonaktif (tidak ada perbedaan perilaku)', function () {
    $ambil = fn () => [
        $this->get("/surat/verify/{$this->terbit->uuid}")->getStatusCode(),
        $this->get("/surat/verify/{$this->terbit->uuid}/render")->getStatusCode(),
        $this->getJson("/api/surat/verify/{$this->terbit->uuid}")->json(),
    ];

    $aktif = $ambil();
    FiturModul::atur('surat', false, $this->superAdmin, 'Uji');
    $nonaktif = $ambil();

    expect($nonaktif)->toBe($aktif);
});

test('butir 4: pengguna yang login (admin) pun tetap bisa memverifikasi saat nonaktif; draft atau uuid ngawur tetap tidak valid', function () {
    FiturModul::atur('surat', false, $this->superAdmin, 'Uji');
    $draft = F::surat('draft');

    $this->actingAs(F::admin())->get("/surat/verify/{$this->terbit->uuid}")->assertOk()->assertSee('Surat ini VALID', false);

    // Perilaku lama (bukan hal baru): halaman verifikasi menjawab 200 berisi "tidak ditemukan", API 404, render 404.
    $acak = (string) Illuminate\Support\Str::uuid();
    $this->get("/surat/verify/{$acak}")->assertOk()->assertSee('Surat tidak ditemukan atau tidak valid.');
    $this->getJson("/api/surat/verify/{$acak}")->assertNotFound()->assertJson(['valid' => false]);
    $this->get("/surat/verify/{$acak}/render")->assertNotFound();
    $this->getJson("/api/surat/verify/{$draft->id}")->assertNotFound();
});

test('K5: route publik surat.verify, surat.verify.render, surat.verify.api tidak mendapat middleware fitur', function () {
    $router = app('router');

    foreach (['surat.verify', 'surat.verify.render', 'surat.verify.api'] as $nama) {
        $route = $router->getRoutes()->getByName($nama);
        $resolved = $router->resolveMiddleware($route->gatherMiddleware(), $route->excludedMiddleware());

        expect($route)->not->toBeNull()
            ->and(collect($resolved)->filter(fn ($m) => is_string($m) && str_contains($m, 'EnsureFiturAktif')))->toBeEmpty(
                "{$nama} tidak boleh dijaga fitur: verifikasi QR harus tetap jalan"
            )
            ->and(collect($route->gatherMiddleware())->filter(fn ($m) => is_string($m) && str_starts_with($m, 'fitur')))->toBeEmpty()
            ->and(collect($route->gatherMiddleware())->filter(fn ($m) => is_string($m) && in_array($m, ['auth', 'role:admin|super-admin'], true)))->toBeEmpty();
    }
});
