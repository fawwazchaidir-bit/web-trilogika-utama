<?php

use App\Models\Setting;
use App\Models\Surat;
use App\Support\FiturModul;
use App\View\Composers\SidebarComposer;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Tests\Support\ModulFixtures as F;

/**
 * Tampilan tombol ON/OFF fitur Surat (tahap UI): menu sidebar admin dan super-admin, banner dan tombol pada mode arsip,
 * kolom aksi DataTables, dialog konfirmasi di halaman Modul & Fitur (jumlah draft), dan escape XSS. Sisi akses ditutup
 * AksesSuratTest, sisi server halaman Modul oleh HalamanModulTest.
 */
beforeEach(function () {
    F::tiruQr();
    $this->superAdmin = F::superAdmin();
    $this->admin = F::admin();
});

/** Permintaan DataTables ke daftar surat (X-Requested-With, seperti jQuery). */
function tmDaftarSurat(): Illuminate\Testing\TestResponse
{
    return test()->actingAs(test()->superAdmin)->call('GET', route('admin.surat.index'), [
        'draw' => 1, 'start' => 0, 'length' => 50,
        'columns' => [['data' => 'nomor_surat', 'name' => 'nomor_surat', 'searchable' => 'true', 'orderable' => 'true']],
        'order' => [['column' => 0, 'dir' => 'desc']],
    ], [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
}

/** Isi elemen berid tertentu (tanpa DOMDocument yang rewel soal HTML5): dari tag pembukanya sampai penutup div terdekat. */
function tmIsiDialog(string $html, string $id): string
{
    $mulai = strpos($html, 'id="'.$id.'"');
    expect($mulai)->not->toBeFalse("elemen #{$id} tidak ada di halaman");

    $akhir = strpos($html, 'class="modal-footer"', $mulai);

    return substr($html, $mulai, $akhir - $mulai);
}

// ---- Butir 2: menu admin tidak tampil; super-admin tampil sebagai arsip ----

test('butir 2: fitur aktif: admin dan super-admin melihat menu Surat Digital biasa (tanpa label arsip dan badge)', function (string $peran) {
    $pengguna = $peran === 'admin' ? $this->admin : $this->superAdmin;

    $this->actingAs($pengguna)->get(route('admin.fbAds.index'))->assertOk()
        ->assertSee('href="'.route('admin.surat.index').'"', false)
        ->assertSee('Surat Digital')
        ->assertDontSee('Surat Digital (arsip)')
        ->assertDontSee('data-badge-modul-nonaktif', false);
})->with(['admin', 'super-admin']);

test('butir 2: fitur nonaktif: menu Surat Digital tidak tampil di sidebar admin (tautan dan teksnya hilang)', function () {
    FiturModul::atur('surat', false, $this->superAdmin, 'Surat dipindah ke Portal');

    $this->actingAs($this->admin)->get(route('admin.fbAds.index'))->assertOk()
        ->assertDontSee(route('admin.surat.index'), false)
        ->assertDontSee('Surat Digital')
        ->assertSee('Sertifikat Kompetensi'); // grup lain di submenu yang sama tetap ada
});

test('sidebar super-admin: nonaktif = label "Surat Digital (arsip)" + badge abu-abu "nonaktif", tautan tetap ke daftar surat', function () {
    FiturModul::atur('surat', false, $this->superAdmin, 'Surat dipindah ke Portal');

    $html = $this->actingAs($this->superAdmin)->get(route('admin.fbAds.index'))->assertOk()
        ->assertSee('Surat Digital (arsip)')
        ->assertSee('href="'.route('admin.surat.index').'"', false)
        ->getContent();

    expect($html)->toMatch('~<span class="badge bg-secondary" data-badge-modul-nonaktif="surat">nonaktif</span>~');
});

test('sidebar: menyalakan lagi mengembalikan menu admin dan menghapus label arsip super-admin', function () {
    FiturModul::atur('surat', false, $this->superAdmin, 'Uji');
    FiturModul::atur('surat', true, $this->superAdmin);

    $this->actingAs($this->admin)->get(route('admin.fbAds.index'))->assertSee(route('admin.surat.index'), false);
    $this->actingAs($this->superAdmin)->get(route('admin.fbAds.index'))->assertDontSee('Surat Digital (arsip)');
});

test('menu Setting > Modul & Fitur hanya di sidebar super-admin, dan kunci setting aktif untuk admin/modul*', function () {
    $this->actingAs($this->superAdmin)->get(route('admin.fbAds.index'))->assertOk()
        ->assertSee('href="'.route('admin.modul.index').'"', false)
        ->assertSee('Modul &amp; Fitur', false);

    $this->actingAs($this->admin)->get(route('admin.fbAds.index'))->assertOk()
        ->assertDontSee(route('admin.modul.index'), false)
        ->assertDontSee('Modul &amp; Fitur', false);

    $grup = fn (string $path) => array_keys(array_filter((new SidebarComposer(Request::create($path)))->activeGroups()));
    expect($grup('/admin/modul'))->toBe(['setting']);
});

test('menu Modul & Fitur aktif (grup Setting terbuka) saat halamannya dibuka', function () {
    $html = $this->actingAs($this->superAdmin)->get(route('admin.modul.index'))->assertOk()->getContent();

    expect($html)->toMatch('~submenu-item active">\s*<a href="[^"]*/admin/modul">Modul &amp; Fitur</a>~')
        ->and(substr_count($html, 'has-sub active open'))->toBe(1);
});

test('K7: sidebar dan view surat tidak memanggil FiturModul sendiri (nilai lewat komposer, satu pembacaan ber-cache)', function () {
    foreach (['layouts/admin/sidebar', 'surat/index', 'surat/show', 'surat/partials/actions', 'surat/partials/banner-arsip'] as $view) {
        expect(file_get_contents(resource_path("views/{$view}.blade.php")))->not->toContain('FiturModul', "{$view} memanggil FiturModul");
    }
});

// ---- Butir 3: arsip (banner, tanpa tombol ubah, kolom aksi DataTables) ----

test('butir 3: banner arsip persis di daftar dan detail: tanggal Indonesia dan nama pelaku, ter-escape', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-14 09:30:00', 'Asia/Jakarta'));
    $surat = F::surat('published');
    FiturModul::atur('surat', false, $this->superAdmin, 'Surat dipindah ke Portal');

    $banner = 'Fitur Surat nonaktif sejak 14 Desember 2026 oleh Super O&#039;Brien &amp; Rekan.';

    foreach ([route('admin.surat.index'), route('admin.surat.show', $surat->id)] as $url) {
        $html = $this->actingAs($this->superAdmin)->get($url)->assertOk()
            ->assertSee('data-banner-arsip', false)
            ->assertSee($banner, false)
            ->assertSee('Pembuatan surat dilakukan di Portal.')
            ->assertDontSee("Super O'Brien & Rekan", false)
            ->getContent();

        expect(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(substr($html, strpos($html, 'data-banner-arsip'))), ENT_QUOTES)))
            ->toContain("Fitur Surat nonaktif sejak 14 Desember 2026 oleh Super O'Brien & Rekan. Pembuatan surat dilakukan di Portal.");
    }

    Carbon::setTestNow();
});

test('butir 3: tanpa mode arsip (fitur aktif) tidak ada banner, tombol Buat Surat Baru dan Publish tetap ada', function () {
    $draft = F::surat('draft');

    $this->actingAs($this->superAdmin)->get(route('admin.surat.index'))->assertOk()
        ->assertDontSee('data-banner-arsip', false)
        ->assertSee('Buat Surat Baru');

    $this->actingAs($this->superAdmin)->get(route('admin.surat.show', $draft->id))->assertOk()
        ->assertDontSee('data-banner-arsip', false)
        ->assertSee('Publish Surat');
});

test('butir 3: arsip: daftar tanpa tombol Buat Surat Baru; detail tanpa Publish Surat (surat draft maupun terbit)', function () {
    $draft = F::surat('draft');
    $terbit = F::surat('published');
    FiturModul::atur('surat', false, $this->superAdmin, 'Uji');

    $this->actingAs($this->superAdmin)->get(route('admin.surat.index'))->assertOk()
        ->assertDontSee('Buat Surat Baru')
        ->assertDontSee(route('admin.surat.create'), false);

    $detailDraft = $this->actingAs($this->superAdmin)->get(route('admin.surat.show', $draft->id))->assertOk()
        ->assertDontSee('Publish Surat')
        ->assertDontSee(route('admin.surat.publish', $draft->id), false)
        ->assertDontSee(route('admin.surat.edit', $draft->id), false)
        ->assertDontSee('action="'.route('admin.surat.destroy', $draft->id).'"', false) // URL hapus = awalan URL unduh
        ->assertSee(route('admin.surat.download', $draft->id), false) // Preview tetap ada
        ->assertSee(route('admin.surat.index'), false); // Kembali tetap ada
    expect($detailDraft->getContent())->not->toContain('onsubmit="return confirm');

    $this->actingAs($this->superAdmin)->get(route('admin.surat.show', $terbit->id))->assertOk()
        ->assertSee('QR Code Verifikasi')
        ->assertSee(route('surat.verify', $terbit->uuid), false); // verifikasi publik tetap tertaut
});

test('butir 3: kolom aksi DataTables pada respons JSON mode arsip hanya Lihat dan Preview/Unduh', function () {
    $draft = F::surat('draft');
    $terbit = F::surat('published');
    FiturModul::atur('surat', false, $this->superAdmin, 'Uji');

    $semuaAksi = collect(tmDaftarSurat()->assertOk()->json('data'))->pluck('action');
    expect($semuaAksi)->toHaveCount(2);

    foreach ([$draft, $terbit] as $surat) {
        $aksi = $semuaAksi->first(fn ($a) => str_contains($a, route('admin.surat.show', $surat->id)));

        expect($aksi)->toContain(route('admin.surat.show', $surat->id))
            ->and($aksi)->toContain(route('admin.surat.download', $surat->id))
            ->and($aksi)->not->toContain(route('admin.surat.edit', $surat->id))
            ->and($aksi)->not->toContain('method="POST"')
            ->and($aksi)->not->toContain('btn-danger')
            ->and($aksi)->not->toContain('btn-warning')
            ->and($aksi)->not->toContain('btn-success')
            ->and($aksi)->not->toContain('confirm(');
    }
});

test('butir 3: kolom aksi DataTables saat aktif tetap lengkap (edit, hapus, publish untuk draft; hapus untuk terbit super-admin)', function () {
    $draft = F::surat('draft');
    $terbit = F::surat('published');

    $aksi = collect(tmDaftarSurat()->assertOk()->json('data'))->pluck('action');
    $untukDraft = $aksi->first(fn ($a) => str_contains($a, route('admin.surat.show', $draft->id)));
    $untukTerbit = $aksi->first(fn ($a) => str_contains($a, route('admin.surat.show', $terbit->id)));

    expect($untukDraft)->toContain(route('admin.surat.edit', $draft->id))
        ->and($untukDraft)->toContain(route('admin.surat.destroy', $draft->id))
        ->and($untukDraft)->toContain(route('admin.surat.publish', $draft->id))
        ->and($untukTerbit)->toContain(route('admin.surat.destroy', $terbit->id))
        ->and($untukTerbit)->not->toContain(route('admin.surat.edit', $terbit->id));
});

test('butir 3: nama pelaku yang berisi HTML tidak pernah dirender mentah (banner, status, sidebar)', function () {
    $jahat = '<img src=x onerror=alert(1)>';
    $pelaku = F::pengguna('super-admin', $jahat);
    FiturModul::atur('surat', false, $pelaku, 'Uji');

    foreach ([route('admin.surat.index'), route('admin.modul.index')] as $url) {
        $this->actingAs($this->superAdmin)->get($url)->assertOk()
            ->assertDontSee($jahat, false)
            ->assertSee('&lt;img src=x onerror=alert(1)&gt;', false);
    }
});

test('banner arsip: akun pelaku sudah dihapus tampil sebagai "super-admin"; tanpa catatan tanggal banner tetap tampil', function () {
    $pelaku = F::pengguna('super-admin', 'Pelaku Sementara');
    FiturModul::atur('surat', false, $pelaku, 'Uji');
    $pelaku->delete();

    $this->actingAs($this->superAdmin)->get(route('admin.surat.index'))->assertOk()
        ->assertSee('oleh super-admin. Pembuatan surat dilakukan di Portal.')
        ->assertDontSee('Pelaku Sementara');

    // Baris setting ditulis langsung (tinker): tidak ada tanggal dan pelaku tercatat.
    Setting::query()->whereIn('key', ['fitur_surat_diubah_at', 'fitur_surat_diubah_oleh'])->delete();

    $this->actingAs($this->superAdmin)->get(route('admin.surat.index'))->assertOk()
        ->assertSee('Fitur Surat nonaktif. Pembuatan surat dilakukan di Portal.')
        ->assertDontSee('nonaktif sejak');
});

test('flash warning penolakan tampil di dashboard admin (K6) dan dapat ditutup', function () {
    FiturModul::atur('surat', false, $this->superAdmin, 'Uji');

    $this->actingAs($this->admin)->get(route('admin.surat.index'))->assertRedirect(route('dashboard'));

    $this->actingAs($this->admin)->get(route('dashboard'))->assertOk()
        ->assertSee('id="flash-peringatan"', false)
        ->assertSee(F::PESAN_HALAMAN)
        ->assertSee('data-bs-dismiss="alert"', false);
});

// ---- Halaman Modul & Fitur: kartu, status, dialog ----

test('halaman Modul: kartu aktif punya saklar tercentang, status "Aktif", dan dialog mematikan (alasan wajib, penghitung, tombol)', function () {
    $html = $this->actingAs($this->superAdmin)->get(route('admin.modul.index'))->assertOk()
        ->assertSee('data-aktif="1"', false)
        ->assertSee('role="switch"', false)
        ->getContent();

    expect($html)->toMatch('~id="sakelar-surat"[^>]*checked~s');

    $dialog = tmIsiDialog($html, 'dialog-surat');
    expect($dialog)->toContain('Matikan fitur Surat Digital?')
        ->and($dialog)->toContain('name="alasan"')
        ->and($dialog)->toContain('aria-required="true"')
        ->and($dialog)->toContain('data-maks="200"')
        ->and($dialog)->toContain('0 / 200')
        ->and($dialog)->toContain('(wajib)')
        ->and($dialog)->toContain('name="aktif" value="0"')
        ->and($dialog)->toContain('Link verifikasi QR pada surat yang sudah terbit tetap berfungsi.')
        ->and($dialog)->toContain('Tidak ada yang bisa membuat, mengubah, menghapus, atau menerbitkan surat, termasuk super-admin.')
        ->and($dialog)->toContain('Menu Surat Digital disembunyikan dari admin.')
        ->and($dialog)->toContain('Data surat dan penomoran tidak dihapus atau diubah.');

    // Modal Bootstrap, bukan confirm() polos; peramban tidak ikut memotong emoji (maxlength dihitung UTF-16).
    expect($html)->toContain('class="modal fade modul-dialog"')
        ->and($html)->not->toContain('confirm(')
        ->and($dialog)->not->toContain('maxlength');
});

test('halaman Modul: kartu nonaktif punya saklar tidak tercentang, status "Nonaktif sejak ... oleh ...", dan dialog menyalakan (alasan opsional)', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-14 09:30:00', 'Asia/Jakarta'));
    FiturModul::atur('surat', false, $this->superAdmin, 'Uji');

    $html = $this->actingAs($this->superAdmin)->get(route('admin.modul.index'))->assertOk()
        ->assertSee('data-aktif="0"', false)
        ->assertSee('Nonaktif sejak 14 Desember 2026 oleh Super O&#039;Brien &amp; Rekan', false)
        ->getContent();

    expect($html)->not->toMatch('~id="sakelar-surat"[^>]*checked~s');

    $dialog = tmIsiDialog($html, 'dialog-surat');
    expect($dialog)->toContain('Nyalakan kembali fitur Surat Digital?')
        ->and($dialog)->toContain('(opsional)')
        ->and($dialog)->toContain('name="aktif" value="1"')
        ->and($dialog)->not->toContain('aria-required')
        ->and($dialog)->not->toContain('Matikan fitur')
        ->and($dialog)->not->toContain('draft surat'); // dialog menyalakan tidak memuat hitungan draft

    Carbon::setTestNow();
});

test('R-DOK-1: lencana status kartu: Aktif hijau saat aktif, Nonaktif abu-abu saat nonaktif (tidak terbalik)', function () {
    $lencana = fn (string $html) => preg_match_all('~<span class="(badge [^"]*)" data-status-badge>\s*([^<]*?)\s*</span>~', $html, $m, PREG_SET_ORDER) ? array_map(fn ($c) => [$c[1], $c[2]], $m) : [];

    $aktif = $this->actingAs($this->superAdmin)->get(route('admin.modul.index'))->assertOk()->getContent();
    expect($lencana($aktif))->toBe([['badge bg-success', 'Aktif']]);

    FiturModul::atur('surat', false, $this->superAdmin, 'Uji');

    $nonaktif = $this->actingAs($this->superAdmin)->get(route('admin.modul.index'))->assertOk()->getContent();
    expect($lencana($nonaktif))->toBe([['badge bg-secondary', 'Nonaktif']]);
});

test('halaman Modul tahan gagal: form biasa (tanpa skrip) tersedia dengan alasan wajib dan tombol, saklar tersembunyi lewat CSS', function () {
    $html = $this->actingAs($this->superAdmin)->get(route('admin.modul.index'))->assertOk()->getContent();

    expect($html)->toMatch('~<form[^>]*id="form-surat"[^>]*data-fallback~s')
        ->and($html)->toContain('id="alasan-surat"')
        ->and($html)->toContain('Matikan Surat Digital</button>')
        ->and($html)->toContain('[data-sakelar-baris] { display: none; }')
        ->and($html)->toContain('.modul-js [data-fallback] { display: none; }');
});

test('butir 9: dialog memuat jumlah draft yang benar di teks dialog (bukan hanya di kartu), termasuk 0', function () {
    // 0 draft
    $html = $this->actingAs($this->superAdmin)->get(route('admin.modul.index'))->assertOk()->getContent();
    $dialog = tmIsiDialog($html, 'dialog-surat');
    expect($dialog)->toContain('data-dampak-draft="0"')
        ->and($dialog)->toContain('Tidak ada draft surat yang menunggu diterbitkan.')
        ->and($dialog)->not->toContain('draft surat belum terbit');

    // 3 draft + 2 terbit: hanya draft yang dihitung
    foreach (range(1, 3) as $_) {
        F::surat('draft');
    }
    foreach (range(1, 2) as $i) {
        F::surat('published', ['nomor_surat' => "00{$i}/TE-EKS/XII/2026"]);
    }

    $dialog = tmIsiDialog($this->actingAs($this->superAdmin)->get(route('admin.modul.index'))->getContent(), 'dialog-surat');
    expect($dialog)->toContain('data-dampak-draft="3"')
        ->and($dialog)->toContain('Ada 3 draft surat belum terbit; draft tetap tersimpan tetapi tidak bisa diterbitkan selama fitur nonaktif.')
        ->and($dialog)->not->toContain('Tidak ada draft surat');
});

test('butir 9: draft yang dihapus tidak dihitung (Surat tanpa soft delete: hapus = hilang), draft yang diterbitkan tidak lagi draft', function () {
    $draft = collect(range(1, 4))->map(fn () => F::surat('draft'))->values();

    $this->actingAs($this->superAdmin)->delete(route('admin.surat.destroy', $draft[0]->id))->assertRedirect();
    $this->actingAs($this->admin)->delete(route('admin.surat.destroy', $draft[1]->id))->assertRedirect();
    $this->actingAs($this->superAdmin)->post(route('admin.surat.publish', $draft[2]->id))->assertSessionHas('success');

    expect(Surat::count())->toBe(2); // 4 draft: 2 dihapus, 1 diterbitkan, 1 tetap draft

    $dialog = tmIsiDialog($this->actingAs($this->superAdmin)->get(route('admin.modul.index'))->getContent(), 'dialog-surat');
    expect($dialog)->toContain('data-dampak-draft="1"')
        ->and($dialog)->toContain('Ada 1 draft surat belum terbit;');
});

test('butir 9: kiriman gagal (alasan kosong) kembali ke halaman Modul dengan dialog terbuka otomatis dan galat di dalam dialog', function () {
    $this->actingAs($this->superAdmin)->from(route('admin.modul.index'))
        ->post(route('admin.modul.update', 'surat'), ['aktif' => '0', '_form' => 'modul-surat', 'alasan' => '   '])
        ->assertRedirect(route('admin.modul.index'));

    $html = $this->actingAs($this->superAdmin)->get(route('admin.modul.index'))->assertOk()->getContent();

    expect($html)->toContain('data-buka-otomatis="1"');

    $dialog = tmIsiDialog($html, 'dialog-surat');
    expect($dialog)->toContain('Alasan wajib diisi saat mematikan fitur.')
        ->and($dialog)->toContain('is-invalid')
        ->and($dialog)->toContain('aria-invalid="true"');

    // Tanpa kiriman gagal: dialog tidak terbuka sendiri dan tidak ada galat.
    $bersih = $this->actingAs($this->superAdmin)->get(route('admin.modul.index'))->getContent();
    expect($bersih)->toContain('data-buka-otomatis="0"')
        ->and($bersih)->not->toContain('aria-invalid="true"')
        ->and($bersih)->not->toContain('invalid-feedback');
});

test('alasan terlalu panjang: isian lama kembali ter-escape (tidak pernah HTML mentah) dan galatnya terbaca', function () {
    $alasan = '<script>alert(1)</script>'.str_repeat('x', 200);

    $this->actingAs($this->superAdmin)->from(route('admin.modul.index'))
        ->post(route('admin.modul.update', 'surat'), ['aktif' => '0', '_form' => 'modul-surat', 'alasan' => $alasan]);

    $html = $this->actingAs($this->superAdmin)->get(route('admin.modul.index'))->assertOk()
        ->assertDontSee('<script>alert(1)</script>', false)
        ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)
        ->assertSee('Alasan maksimal 200 karakter.')
        ->getContent();

    expect(FiturModul::aktif('surat'))->toBeTrue()
        // Galat dan isian lama hanya untuk kartu asal kiriman (modul lain tidak ikut terpengaruh).
        ->and(substr_count($html, 'Alasan maksimal 200 karakter.'))->toBe(2); // dialog + form biasa
});

test('tombol menyalakan: nonaktif lalu dinyalakan dari dialog (alasan opsional) mengembalikan kartu ke aktif', function () {
    FiturModul::atur('surat', false, $this->superAdmin, 'Uji');

    $this->actingAs($this->superAdmin)->post(route('admin.modul.update', 'surat'), ['aktif' => '1', '_form' => 'modul-surat', 'alasan' => ''])
        ->assertRedirect(route('admin.modul.index'))->assertSessionHas('success');

    $this->actingAs($this->superAdmin)->get(route('admin.modul.index'))->assertOk()
        ->assertSee('data-aktif="1"', false)
        ->assertDontSee('Nonaktif sejak');
});
