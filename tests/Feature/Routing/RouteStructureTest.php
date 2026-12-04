<?php

use Illuminate\Support\Facades\Route;

/**
 * TUGAS S4 — struktur routes/web.php: tidak ada duplikasi, penamaan admin
 * seragam, middleware admin tidak bocor, dan semua nama route yang dipanggil
 * dari kode/view benar-benar terdaftar (cegah "Route [x] not defined").
 */
function semuaRoute(): array
{
    return Route::getRoutes()->getRoutes();
}

function adminRoutes(): array
{
    return array_values(array_filter(semuaRoute(), fn ($r) => str_starts_with($r->uri(), 'admin/') || $r->uri() === 'admin'));
}

test('tidak ada URI + method yang terdaftar dua kali', function () {
    $terlihat = [];
    $ganda = [];
    foreach (semuaRoute() as $route) {
        foreach ($route->methods() as $method) {
            if ($method === 'HEAD') {
                continue;
            }
            $kunci = $method.' '.$route->uri();
            if (isset($terlihat[$kunci])) {
                $ganda[] = $kunci;
            }
            $terlihat[$kunci] = true;
        }
    }

    expect($ganda)->toBe([]);
});

test('setiap resource di routes/web.php hanya didaftarkan sekali', function () {
    // Laravel diam-diam menimpa route dengan URI+method sama, jadi duplikasi
    // hanya bisa dilihat dari sumbernya.
    preg_match_all('/Route::resource\(\s*[\'"]\/?(?:admin\/)?([A-Za-z0-9_\-]+)[\'"]/', file_get_contents(base_path('routes/web.php')), $m);

    expect(collect($m[1])->duplicates()->all())->toBe([]);
});

test('nama route unik dan semua route admin memakai pola admin.<modul>.<aksi>', function () {
    $tanpaPola = [];
    foreach (adminRoutes() as $route) {
        $nama = $route->getName();
        if (! $nama || ! preg_match('/^admin\.[A-Za-z0-9-]+(\.[A-Za-z0-9-]+)+$/', $nama)) {
            $tanpaPola[] = $route->methods()[0].' '.$route->uri().' => '.($nama ?? '(tanpa nama)');
        }
    }

    expect($tanpaPola)->toBe([]);
});

test('semua route /admin dilindungi auth dan role admin atau super-admin', function () {
    $bocor = [];
    foreach (adminRoutes() as $route) {
        $mw = Route::gatherRouteMiddleware($route);
        $punyaAuth = (bool) array_filter($mw, fn ($m) => is_string($m) && str_contains($m, 'Authenticate'));
        $punyaRole = (bool) array_filter($mw, fn ($m) => is_string($m) && str_contains($m, 'RoleMiddleware:admin|super-admin'));
        if (! $punyaAuth || ! $punyaRole) {
            $bocor[] = $route->methods()[0].' '.$route->uri();
        }
    }

    expect($bocor)->toBe([]);
});

test('route khusus super-admin tetap ada dan terkunci ke super-admin', function () {
    $khusus = [
        'admin.esertif.publish',
        'admin.sertifikat-kompetensi.publish',
        'admin.surat.publish',
        'admin.user.update-role',
    ];

    foreach ($khusus as $nama) {
        $route = Route::getRoutes()->getByName($nama);
        $mw = $route ? Route::gatherRouteMiddleware($route) : [];
        expect(array_filter($mw, fn ($m) => is_string($m) && str_contains($m, 'RoleMiddleware:super-admin')))
            ->not->toBeEmpty("$nama harus dibatasi role super-admin");
    }
});

test('URL publik dan webhook tidak berubah', function () {
    $diharapkan = [
        'POST /api/payments/midtrans/notification',
        'POST /api/webhooks/lms/course-update',
        'GET /daftar/{link}',
        'POST /pesan-program/store',
        'GET /pay-program/{uuid}',
        'POST /pay-success/{pesanProgram}',
        'GET /sertifikat/validasi/{uuid}',
        'GET /sertifikat/search',
        'POST /api/promo-code/validate',
    ];

    $ada = [];
    foreach (semuaRoute() as $route) {
        foreach ($route->methods() as $method) {
            $ada[] = $method.' /'.ltrim($route->uri(), '/');
        }
    }

    foreach ($diharapkan as $kunci) {
        expect($ada)->toContain($kunci);
    }
});

test('resource pesan-program hanya terdaftar sekali dengan nama admin.pesan-program.*', function () {
    $namaResource = collect(semuaRoute())
        ->filter(fn ($r) => str_starts_with($r->uri(), 'admin/pesan-program') && $r->getName())
        ->map->getName();

    expect($namaResource->duplicates()->all())->toBe([])
        ->and(Route::has('admin.pesan-program.index'))->toBeTrue()
        ->and(Route::has('pesan.program.index'))->toBeFalse()
        ->and(route('admin.pesan-program.index', [], false))->toBe('/admin/pesan-program');
});

test('semua nama route yang dipanggil dari app dan view terdaftar', function () {
    // Nama yang SUDAH tidak terdaftar sebelum S4 (route-nya di-comment).
    // Jangan tambah baris baru di sini: perbaiki pemanggilnya.
    $dikenalRusak = ['certificate.verify', 'page.delivery_policy', 'page.refund_policy', 'berkas.store', 'berkas.update', 'token'];

    $hilang = [];
    $dirs = [app_path(), resource_path('views')];
    foreach ($dirs as $dir) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.php')) {
                continue;
            }
            $isi = file_get_contents($file->getPathname());
            preg_match_all('/\b(?:route|to_route)\(\s*([\'"])([A-Za-z0-9_.\-]+)\1/', $isi, $m);
            preg_match_all('/->route\(\s*([\'"])([A-Za-z0-9_.\-]+)\1/', $isi, $m2);
            foreach (array_merge($m[2], $m2[2]) as $nama) {
                if (! Route::has($nama) && ! in_array($nama, $dikenalRusak, true)) {
                    $hilang[$nama][] = str_replace(base_path().'/', '', $file->getPathname());
                }
            }
        }
    }

    expect($hilang)->toBe([]);
});
