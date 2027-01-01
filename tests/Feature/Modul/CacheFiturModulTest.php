<?php

use App\Models\Setting;
use App\Support\FiturModul;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Support\ModulFixtures as F;

/**
 * Butir 8 dan K7, sisi permintaan HTTP: sidebar dan penjaga fitur memanggil aktif() di setiap halaman admin, jadi dua
 * permintaan admin berurutan tidak boleh menyentuh tabel settings pada permintaan kedua. info() (3 kueri) hanya untuk
 * halaman Modul dan banner arsip: tidak boleh jalan di halaman admin biasa.
 */
beforeEach(function () {
    F::tiruQr();
    $this->superAdmin = F::superAdmin();
    $this->admin = F::admin();
});

/** Kueri ke tabel settings yang terjadi selama $kerjakan berjalan (SQL-nya, untuk pesan gagal yang jelas). */
function fmKueriSettingsSql(Closure $kerjakan): array
{
    $sql = [];
    DB::listen(function ($kueri) use (&$sql) {
        if (preg_match('/[`"\[]settings[`"\]]/', $kueri->sql) === 1) {
            $sql[] = $kueri->sql;
        }
    });

    $kerjakan();

    return $sql;
}

test('butir 8: dua permintaan halaman admin berurutan: kueri settings hanya di permintaan pertama (nonaktif)', function (string $peran) {
    FiturModul::atur('surat', false, $this->superAdmin, 'Uji'); // atur() melupakan cache

    $pengguna = $peran === 'admin' ? $this->admin : $this->superAdmin;
    $this->actingAs($pengguna);

    $pertama = fmKueriSettingsSql(fn () => $this->get(route('admin.fbAds.index'))->assertOk());
    $kedua = fmKueriSettingsSql(fn () => $this->get(route('admin.fbAds.index'))->assertOk());

    expect($pertama)->not->toBeEmpty('permintaan pertama harus mengisi cache dari database')
        ->and($kedua)->toBe([], 'permintaan kedua tidak boleh menyentuh tabel settings: '.implode(' | ', $kedua));
})->with(['admin', 'super-admin']);

test('butir 8: dua permintaan berurutan pada keadaan aktif (bawaan, tanpa baris setting) juga nol kueri di permintaan kedua', function () {
    $this->actingAs($this->admin);

    fmKueriSettingsSql(fn () => $this->get(route('admin.fbAds.index'))->assertOk());
    $kedua = fmKueriSettingsSql(fn () => $this->get(route('admin.fbAds.index'))->assertOk());

    expect(Setting::count())->toBe(0)->and($kedua)->toBe([]);
});

test('butir 8: penjaga fitur di route surat ikut ber-cache: dua permintaan surat berurutan nol kueri settings pada yang kedua', function () {
    $surat = F::surat('draft');
    $this->actingAs($this->admin);

    $this->get(route('admin.surat.show', $surat->id))->assertOk();
    $kedua = fmKueriSettingsSql(fn () => $this->get(route('admin.surat.show', $surat->id))->assertOk());

    expect($kedua)->toBe([]);
});

test('butir 8: perubahan status langsung berlaku di permintaan berikutnya (cache tidak usang), mati lalu nyala', function () {
    $surat = F::surat('draft');
    $this->actingAs($this->admin);

    $this->get(route('admin.surat.show', $surat->id))->assertOk();                  // cache terisi: aktif
    FiturModul::atur('surat', false, $this->superAdmin, 'Uji');
    $this->get(route('admin.surat.show', $surat->id))->assertRedirect(route('dashboard')); // langsung ditolak
    FiturModul::atur('surat', true, $this->superAdmin);
    $this->get(route('admin.surat.show', $surat->id))->assertOk();                  // langsung terbuka lagi
});

test('K7: info() tidak dipanggil oleh halaman admin biasa (sidebar hanya memakai aktif() yang ber-cache)', function () {
    FiturModul::atur('surat', false, $this->superAdmin, 'Uji');
    $this->actingAs($this->superAdmin);
    $this->get(route('admin.fbAds.index'))->assertOk(); // memanaskan cache

    // info() akan menjalankan whereIn pada settings dan kueri nama user; keduanya tidak boleh muncul lagi.
    $kueriAdmin = [];
    DB::listen(function ($kueri) use (&$kueriAdmin) {
        $kueriAdmin[] = $kueri->sql;
    });
    $this->get(route('admin.fbAds.index'))->assertOk();

    expect(collect($kueriAdmin)->filter(fn ($sql) => preg_match('/[`"\[]settings[`"\]]/', $sql) === 1))->toBeEmpty();
});

test('K7: cache disimpan dengan kunci fitur_modul:{modul} dan tanpa kedaluwarsa (selamanya)', function () {
    FiturModul::aktif('surat');

    expect(Cache::has('fitur_modul:surat'))->toBeTrue()
        ->and(FiturModul::kunciCache('surat'))->toBe('fitur_modul:surat');

    // atur() melupakan kunci itu; bacaan berikutnya mengisi ulang dari database.
    FiturModul::atur('surat', false, $this->superAdmin, 'Uji');
    expect(Cache::has('fitur_modul:surat'))->toBeFalse();
    expect(FiturModul::aktif('surat'))->toBeFalse()->and(Cache::get('fitur_modul:surat'))->toBeFalse();
});

/** Permintaan DataTables ke daftar surat (X-Requested-With, seperti jQuery) oleh $pengguna. */
function fmDaftarSuratAjax($pengguna): Illuminate\Testing\TestResponse
{
    return test()->actingAs($pengguna)->call('GET', route('admin.surat.index'), [
        'draw' => 1, 'start' => 0, 'length' => 50,
        'columns' => [['data' => 'nomor_surat', 'name' => 'nomor_surat', 'searchable' => 'true', 'orderable' => 'true']],
        'order' => [['column' => 0, 'dir' => 'desc']],
    ], [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
}

test('R-DOK-2: mode arsip: kolom aksi DataTables per baris tidak membaca database (info() hanya untuk banner, sekali per halaman)', function () {
    foreach (range(1, 4) as $_) {
        F::surat('draft');
    }
    F::surat('published');
    FiturModul::atur('surat', false, $this->superAdmin, 'Uji');

    // Pemanasan: mengisi cache aktif() supaya yang tersisa hanya kueri milik rendering itu sendiri.
    expect(fmDaftarSuratAjax($this->superAdmin)->assertOk()->json('data'))->toHaveCount(5);

    $ajax = fmKueriSettingsSql(fn () => fmDaftarSuratAjax($this->superAdmin)->assertOk());
    expect($ajax)->toBe([], 'DataTables arsip membaca settings: '.implode(' | ', $ajax));

    // Halaman daftar dan detail: banner arsip membaca info() tepat sekali; sisanya (sidebar, penjaga) dari cache.
    $daftar = fmKueriSettingsSql(fn () => $this->actingAs($this->superAdmin)->get(route('admin.surat.index'))->assertOk()->assertSee('data-banner-arsip', false));
    expect($daftar)->toHaveCount(1);

    $detail = fmKueriSettingsSql(fn () => $this->actingAs($this->superAdmin)->get(route('admin.surat.show', F::surat('draft')->id))->assertOk()->assertSee('data-banner-arsip', false));
    expect($detail)->toHaveCount(1);
});
