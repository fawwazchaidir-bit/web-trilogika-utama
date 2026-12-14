<?php

use App\Models\Surat;
use App\Support\FiturModul;
use App\View\Composers\SidebarComposer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\ModulFixtures as F;

/**
 * Matriks akses seluruh route surat admin: peran (tamu, alumni, admin, super-admin) x keadaan fitur (aktif, nonaktif)
 * x bentuk permintaan (halaman, JSON). Dokumen TUGAS-DEVELOPER-TOGGLE-FITUR-SURAT.md bagian 3 butir 1, 2, 3 (sisi
 * akses; menu, banner, dan tombol dites di tahap UI), serta K4 (penolakan sebelum route-model-binding) dan K6 (pesan).
 */
beforeEach(function () {
    F::tiruQr();
    $this->superAdmin = F::superAdmin();
    $this->admin = F::admin();
    $this->alumni = F::alumni();
});

/** Nama route => [metode, builder URL dari surat, payload]. Route statis memakai surat hanya untuk keseragaman. */
function fmDaftarRute(): array
{
    return [
        'index' => ['GET', fn (Surat $s) => route('admin.surat.index'), []],
        'create' => ['GET', fn (Surat $s) => route('admin.surat.create'), []],
        'store' => ['POST', fn (Surat $s) => route('admin.surat.store'), F::payload()],
        'show' => ['GET', fn (Surat $s) => route('admin.surat.show', $s->id), []],
        'edit' => ['GET', fn (Surat $s) => route('admin.surat.edit', $s->id), []],
        'update' => ['PUT', fn (Surat $s) => route('admin.surat.update', $s->id), F::payload(['perihal' => 'Perihal baru'])],
        'destroy' => ['DELETE', fn (Surat $s) => route('admin.surat.destroy', $s->id), []],
        'preview' => ['GET', fn (Surat $s) => route('admin.surat.preview', $s->id), []],
        'download' => ['GET', fn (Surat $s) => route('admin.surat.download', $s->id), []],
        'check-nomor' => ['POST', fn (Surat $s) => route('admin.surat.check-nomor'), ['tipe' => 'external']],
        'publish' => ['POST', fn (Surat $s) => route('admin.surat.publish', $s->id), []],
    ];
}

/** Route yang tetap terbuka bagi super-admin saat nonaktif (arsip baca-saja). */
const FM_ARSIP = ['index', 'show', 'preview', 'download'];

function fmKirim(string $metode, string $url, array $data, bool $json): TestResponse
{
    return $json ? test()->json($metode, $url, $data) : test()->call($metode, $url, $data);
}

/**
 * Ringkas hasil satu permintaan jadi satu kata:
 *  - tolak-fitur : ditolak penjaga fitur (redirect dashboard + flash warning, atau 403 JSON berpesan fitur);
 *  - login / belum-login : diminta masuk (halaman) / 401 (JSON);
 *  - forbidden : 403 dari pagar peran, bukan dari penjaga fitur;
 *  - lolos : sampai ke controller (2xx atau redirect biasa).
 */
function fmRingkas(TestResponse $respons): string
{
    $status = $respons->getStatusCode();

    if ($status === 302) {
        $lokasi = (string) $respons->headers->get('Location');

        return match (true) {
            str_ends_with($lokasi, '/login') => 'login',
            $lokasi === route('dashboard') && session('warning') === F::PESAN_HALAMAN => 'tolak-fitur',
            default => 'lolos',
        };
    }

    if ($status === 401) {
        return 'belum-login';
    }

    if ($status === 403) {
        return str_contains((string) $respons->headers->get('Content-Type'), 'json') && $respons->json('message') === F::PESAN_JSON
            ? 'tolak-fitur'
            : 'forbidden';
    }

    return $status >= 200 && $status < 300 ? 'lolos' : "status-{$status}";
}

/** Jalankan seluruh route dengan surat draft baru untuk tiap route (destroy dan publish tidak saling mengganggu). */
function fmJalankanSemua(?object $pengguna, bool $json): array
{
    $hasil = [];

    foreach (fmDaftarRute() as $nama => [$metode, $url, $data]) {
        $surat = F::surat('draft');
        $pengguna ? test()->actingAs($pengguna) : auth()->logout();
        $hasil[$nama] = fmRingkas(fmKirim($metode, $url($surat), $data, $json));
    }

    return $hasil;
}

function fmSemua(string $nilai, array $kecuali = []): array
{
    $hasil = array_fill_keys(array_keys(fmDaftarRute()), $nilai);

    return array_replace($hasil, $kecuali);
}

/** Harapan matriks. $json = true mengubah "login" menjadi "belum-login" (401). */
function fmHarapan(string $peran, bool $aktif, bool $json): array
{
    return match (true) {
        $peran === 'tamu' => fmSemua($json ? 'belum-login' : 'login'),
        $peran === 'alumni' && $aktif => fmSemua('forbidden'),
        $peran === 'admin' && $aktif => fmSemua('lolos', ['publish' => 'forbidden']),
        $peran === 'super-admin' && $aktif => fmSemua('lolos'),
        // Nonaktif: penjaga fitur menolak lebih dulu dan lebih tegas daripada pagar peran.
        $peran === 'super-admin' => fmSemua('tolak-fitur', array_fill_keys(FM_ARSIP, 'lolos')),
        default => fmSemua('tolak-fitur'),
    };
}

dataset('matriks surat', function () {
    foreach (['tamu', 'alumni', 'admin', 'super-admin'] as $peran) {
        foreach ([true, false] as $aktif) {
            foreach ([false, true] as $json) {
                yield sprintf('%s, fitur %s, %s', $peran, $aktif ? 'aktif' : 'nonaktif', $json ? 'JSON' : 'halaman') => [$peran, $aktif, $json];
            }
        }
    }
});

test('butir 1, 2, 3: matriks akses semua route surat x peran x keadaan x halaman/JSON', function (string $peran, bool $aktif, bool $json) {
    if (! $aktif) {
        FiturModul::atur('surat', false, F::superAdmin(), 'Uji matriks');
    }

    $pengguna = match ($peran) {
        'tamu' => null,
        'alumni' => $this->alumni,
        'admin' => $this->admin,
        'super-admin' => $this->superAdmin,
    };

    expect(fmJalankanSemua($pengguna, $json))->toBe(fmHarapan($peran, $aktif, $json));
})->with('matriks surat');

test('butir 2 (K6): admin ditolak halaman = redirect ke dashboard dengan flash warning persis, dashboard menampilkannya', function () {
    FiturModul::atur('surat', false, $this->superAdmin, 'Pindah ke Portal');

    $this->actingAs($this->admin)
        ->get(route('admin.surat.index'))
        ->assertRedirect(route('dashboard'))
        ->assertSessionHas('warning', F::PESAN_HALAMAN);

    // Flash itu benar-benar terbaca pengguna: layout admin (dipakai dashboard) memuat penampil warning.
    $this->get(route('dashboard'))->assertOk()->assertSee(F::PESAN_HALAMAN, false);
});

test('butir 2 (K6): admin ditolak JSON dan AJAX = 403 dengan badan persis {"message": ...}', function () {
    FiturModul::atur('surat', false, $this->superAdmin, 'Uji');

    $this->actingAs($this->admin)->getJson(route('admin.surat.index'))
        ->assertForbidden()
        ->assertExactJson(['message' => F::PESAN_JSON]);

    // DataTables memanggil index dengan X-Requested-With, bukan Accept: JSON.
    $this->actingAs($this->admin)
        ->call('GET', route('admin.surat.index'), [], [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'])
        ->assertForbidden()
        ->assertExactJson(['message' => F::PESAN_JSON]);

    $this->actingAs($this->admin)->postJson(route('admin.surat.check-nomor'), ['tipe' => 'external'])
        ->assertForbidden()
        ->assertExactJson(['message' => F::PESAN_JSON]);
});

test('butir 3: super-admin pada arsip: index, show, preview, download 200; DataTables index tetap berisi data', function () {
    $surat = F::surat('draft');
    FiturModul::atur('surat', false, $this->superAdmin, 'Uji');

    foreach (['admin.surat.index', ['admin.surat.show', $surat->id], ['admin.surat.preview', $surat->id], ['admin.surat.download', $surat->id]] as $rute) {
        $this->actingAs($this->superAdmin)->get(route(...(array) $rute))->assertOk();
    }

    $this->actingAs($this->superAdmin)->getJson(route('admin.surat.index'), ['X-Requested-With' => 'XMLHttpRequest'])
        ->assertOk()
        ->assertJsonPath('recordsTotal', 1);
});

test('butir 3: request arsip ditandai mode_arsip hanya saat nonaktif; request ubah yang lolos (aktif) tidak ditandai', function () {
    $surat = F::surat('draft');

    $this->actingAs($this->superAdmin)->get(route('admin.surat.show', $surat->id))->assertOk();
    expect(request()->attributes->get('mode_arsip'))->toBeNull();

    FiturModul::atur('surat', false, $this->superAdmin, 'Uji');
    $this->actingAs($this->superAdmin)->get(route('admin.surat.show', $surat->id))->assertOk();
    expect(request()->attributes->get('mode_arsip'))->toBeTrue();
});

test('butir 1: tanpa pengaturan tersimpan admin membuat, mengubah, menghapus; super-admin menerbitkan (seperti sebelum fitur ini)', function () {
    $this->actingAs($this->admin)->post(route('admin.surat.store'), F::payload())->assertRedirect(route('admin.surat.index'));
    $surat = Surat::latest('id')->firstOrFail();

    $this->actingAs($this->admin)->put(route('admin.surat.update', $surat->id), F::payload(['perihal' => 'Diubah']))
        ->assertRedirect(route('admin.surat.show', $surat->id));
    expect($surat->fresh()->perihal)->toBe('Diubah');

    $this->actingAs($this->superAdmin)->post(route('admin.surat.publish', $surat->id))->assertSessionHas('success');
    expect($surat->fresh()->status)->toBe('published');

    $this->actingAs($this->superAdmin)->delete(route('admin.surat.destroy', $surat->id))->assertRedirect(route('admin.surat.index'));
    expect(Surat::count())->toBe(0);
});

test('K4: saat nonaktif admin tidak bisa membedakan surat ada atau tidak: penolakan terjadi sebelum pengikatan {surat}', function (bool $json) {
    $ada = F::surat('draft');
    $tidakAda = $ada->id + 1000;
    FiturModul::atur('surat', false, $this->superAdmin, 'Uji');

    $rute = [
        'show' => ['GET', 'admin.surat.show'],
        'edit' => ['GET', 'admin.surat.edit'],
        'update' => ['PUT', 'admin.surat.update'],
        'destroy' => ['DELETE', 'admin.surat.destroy'],
        'preview' => ['GET', 'admin.surat.preview'],
        'download' => ['GET', 'admin.surat.download'],
        'publish' => ['POST', 'admin.surat.publish'],
    ];

    foreach (['admin' => $this->admin, 'alumni' => $this->alumni] as $peran => $pengguna) {
        foreach ($rute as $nama => [$metode, $namaRute]) {
            $this->actingAs($pengguna);
            $untukAda = fmKirim($metode, route($namaRute, $ada->id), F::payload(), $json);
            $untukTidakAda = fmKirim($metode, route($namaRute, $tidakAda), F::payload(), $json);

            expect([$peran, $nama, fmRingkas($untukTidakAda), $untukTidakAda->getStatusCode()])
                ->toBe([$peran, $nama, 'tolak-fitur', $untukAda->getStatusCode()]);
        }
    }

    // Super-admin: rute ubah juga ditolak sebelum binding (bukan 404); rute arsip tetap 404 untuk surat yang tidak ada.
    $this->actingAs($this->superAdmin);
    foreach (['edit', 'update', 'destroy', 'publish'] as $nama) {
        [$metode, $namaRute] = $rute[$nama];
        expect(fmRingkas(fmKirim($metode, route($namaRute, $tidakAda), F::payload(), $json)))->toBe('tolak-fitur');
    }
    expect(fmKirim('GET', route('admin.surat.show', $tidakAda), [], $json)->getStatusCode())->toBe(404);
})->with([false, true]);

test('K4: saat aktif surat yang tidak ada tetap 404 (perilaku lama tidak berubah)', function () {
    $this->actingAs($this->admin)->get(route('admin.surat.show', 999999))->assertNotFound();
    $this->actingAs($this->admin)->get(route('admin.surat.edit', 999999))->assertNotFound();
    $this->actingAs($this->admin)->delete(route('admin.surat.destroy', 999999))->assertNotFound();
});

test('K4: urutan middleware ter-resolve: Authenticate, AuthenticateSession, lalu fitur, lalu SubstituteBindings, lalu role', function () {
    $router = app('router');

    foreach (['admin.surat.show', 'admin.surat.edit', 'admin.surat.update', 'admin.surat.destroy', 'admin.surat.publish', 'admin.surat.preview'] as $nama) {
        $route = $router->getRoutes()->getByName($nama);
        $urutan = collect($router->resolveMiddleware($route->gatherMiddleware(), $route->excludedMiddleware()))
            ->map(fn ($m) => is_string($m) ? head(explode(':', $m)) : null)
            ->values();

        $posisi = fn (string $kelas) => $urutan->search($kelas);
        $fitur = $posisi(App\Http\Middleware\EnsureFiturAktif::class);

        expect($fitur)->not->toBeFalse($nama.' tidak dijaga fitur')
            ->and($fitur)->toBeGreaterThan($posisi(App\Http\Middleware\Authenticate::class))
            ->and($fitur)->toBeGreaterThan($posisi(Illuminate\Session\Middleware\AuthenticateSession::class))
            ->and($fitur)->toBeLessThan($posisi(Illuminate\Routing\Middleware\SubstituteBindings::class));
    }
});

test('sidebar (komposer): $fiturAktif[surat] mengikuti status modul, tanpa panggilan FiturModul di Blade', function () {
    $nilai = function () {
        $view = view('partials.flash-peringatan');
        (new SidebarComposer(Request::create('/admin/surat')))->compose($view);

        return $view->getData()['fiturAktif'];
    };

    expect($nilai())->toBe(['surat' => true]);

    FiturModul::atur('surat', false, $this->superAdmin, 'Uji');
    expect($nilai())->toBe(['surat' => false]);
});

test('super-admin pada arsip: file QR dan data surat tidak tersentuh oleh permintaan arsip', function () {
    $terbit = F::surat('published');
    FiturModul::atur('surat', false, $this->superAdmin, 'Uji');

    $this->actingAs($this->superAdmin)->get(route('admin.surat.show', $terbit->id))->assertOk();

    expect(Surat::find($terbit->id)->only('nomor_surat', 'uuid', 'status'))
        ->toBe(['nomor_surat' => $terbit->nomor_surat, 'uuid' => $terbit->uuid, 'status' => 'published']);
    Storage::disk('public')->assertExists($terbit->qr_code_path);
});
