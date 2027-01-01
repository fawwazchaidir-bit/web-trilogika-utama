<?php

use App\Models\Setting;
use App\Support\FiturModul;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\Finder\Finder;
use Tests\Support\ModulFixtures as F;

/**
 * K2: tombol ON/OFF hanya boleh ditulis lewat FiturModul::atur(). Halaman pengaturan lain yang menulis Setting
 * (penandatangan sertifikat, persentase cashback referral) memakai kunci tetap; kunci fitur_* tidak boleh bisa disusupkan
 * lewat mereka, dan cache modul tidak boleh usang bila barisnya diubah lewat jalur lain (tinker, kode lain).
 */
beforeEach(function () {
    $this->superAdmin = F::superAdmin();
});

test('K2: Setting::setValue menolak kunci berawalan fitur_ (satu-satunya penulis adalah FiturModul::atur)', function (string $kunci) {
    expect(fn () => Setting::setValue($kunci, '0', 'boolean'))->toThrow(InvalidArgumentException::class, 'FiturModul::atur()');

    expect(Setting::where('key', $kunci)->exists())->toBeFalse()
        ->and(FiturModul::aktif('surat'))->toBeTrue();
})->with(['fitur_surat_aktif', 'fitur_surat_diubah_oleh', 'fitur_apa_saja', 'fitur_']);

test('K2: setValue untuk kunci biasa tetap bekerja seperti sebelumnya', function () {
    $setting = Setting::setValue('sertifikat_pejabat_nama', 'Bu Uji', 'text', 'Nama pejabat');

    expect($setting->value)->toBe('Bu Uji')->and(Setting::getValue('sertifikat_pejabat_nama'))->toBe('Bu Uji');
});

test('K2: halaman pengaturan lain yang menulis Setting tidak bisa menyentuh kunci fitur_ walau dikirimi parameter ekstra', function () {
    $admin = F::admin();
    $this->actingAs($admin);

    $this->postJson(route('admin.sertifikat-kompetensi.settings.save'), [
        'pejabat_nama' => 'Bu Uji', 'pejabat_instansi' => 'Kepala Uji',
        'fitur_surat_aktif' => '0', 'key' => 'fitur_surat_aktif', 'value' => '0',
    ])->assertOk();

    $this->post(route('admin.referral-code.update-config'), [
        'cashback_percentage' => 7, 'fitur_surat_aktif' => '0', 'key' => 'fitur_surat_aktif', 'value' => '0',
    ])->assertRedirect();

    expect(Setting::where('key', 'like', 'fitur_%')->count())->toBe(0)
        ->and(FiturModul::aktif('surat'))->toBeTrue()
        ->and(Setting::getValue('sertifikat_pejabat_nama'))->toBe('Bu Uji')
        ->and(Setting::getValue('referral_cashback_percentage'))->toBe('7');
});

test('K2: tidak ada pemanggil Setting::setValue di app/ yang kuncinya bukan literal (kunci dari masukan pengguna dilarang)', function () {
    $melanggar = [];

    foreach ((new Finder)->files()->in(app_path())->name('*.php') as $berkas) {
        $kode = $berkas->getContents();
        // Pemanggil sah: kunci berupa string literal (boleh di baris berikutnya). Possessive agar lookahead tidak mundur.
        if (preg_match_all('/Setting::setValue\(\s*+(?![\'"])/', $kode, $cocok) > 0) {
            $melanggar[] = $berkas->getRelativePathname();
        }
        // Kunci literal yang berawalan fitur_ hanya boleh ada di FiturModul (dan Setting sebagai penolaknya).
        if (preg_match('/Setting::setValue\(\s*+[\'"]fitur_/', $kode) === 1) {
            $melanggar[] = $berkas->getRelativePathname().' (kunci fitur_)';
        }
    }

    expect($melanggar)->toBe([], 'Setting::setValue dengan kunci dinamis atau fitur_*: '.implode(', ', $melanggar));
});

test('K2: tidak ada route yang menerima nama kunci Setting dari pengguna (hanya penulis kunci tetap yang ada)', function () {
    // Penulis Setting yang diketahui: ReferralCodeController (referral_cashback_percentage) dan SertifikatKompetensiController
    // (sertifikat_pejabat_nama/instansi). Kunci baru yang menulis Setting dari controller wajib ditinjau di sini.
    $penulis = [];
    foreach ((new Finder)->files()->in(app_path('Http/Controllers'))->name('*.php') as $berkas) {
        if (preg_match('/Setting::(setValue|updateOrCreate|create|firstOrCreate|upsert)\(|DB::table\([\'"]settings[\'"]\)/', $berkas->getContents())) {
            $penulis[] = $berkas->getRelativePathname();
        }
    }
    sort($penulis);

    expect($penulis)->toBe(['ReferralCodeController.php', 'SertifikatKompetensiController.php']);
});

test('K2: menulis Setting fitur_* lewat jalur lain (mis. tinker) tetap melupakan cache, jadi tidak ada nilai usang', function () {
    expect(FiturModul::aktif('surat'))->toBeTrue(); // cache terisi: aktif

    Setting::updateOrCreate(['key' => 'fitur_surat_aktif'], ['value' => '0', 'type' => 'boolean']);
    expect(FiturModul::aktif('surat'))->toBeFalse();

    Setting::where('key', 'fitur_surat_aktif')->first()->update(['value' => '1']);
    expect(FiturModul::aktif('surat'))->toBeTrue();

    Setting::where('key', 'fitur_surat_aktif')->update(['value' => '0']);
    // Update massal lewat query builder tidak memicu event model: batas yang diketahui. atur() tetap menjadi jalur resmi.
    expect(Cache::get('fitur_modul:surat'))->toBeTrue();
    Cache::forget('fitur_modul:surat');
    expect(FiturModul::aktif('surat'))->toBeFalse();

    Setting::where('key', 'fitur_surat_aktif')->first()->delete();
    expect(FiturModul::aktif('surat'))->toBeTrue(); // baris hilang = bawaan aktif
});

test('K2: kunci Setting biasa yang berubah tidak menyentuh cache modul', function () {
    FiturModul::aktif('surat');
    Cache::put('fitur_modul:surat', false); // penanda: bila terhapus berarti salah sasaran

    Setting::setValue('sertifikat_pejabat_nama', 'Bu Uji');

    expect(Cache::get('fitur_modul:surat'))->toBeFalse();
});
