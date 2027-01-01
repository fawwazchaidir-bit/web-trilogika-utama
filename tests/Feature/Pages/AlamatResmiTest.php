<?php

use App\Models\Surat;
use App\Models\User;
use App\Services\SuratService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\Finder\Finder;

/**
 * Alamat resmi lembaga (keputusan CEO 1 Jan 2027): "Grha Trilogika, Jl. Ontoseno no. 47, Jambon 01/21, Trihanggo, Gamping,
 * Sleman, DI Yogyakarta 55291" seragam di footer situs, halaman Kontak, profil lembaga, kop surat PDF (dua versi), dan data
 * schema.org. Alamat lama ("Jl. Kabupaten" dan "Jalan Kabupaten, Jambon RT 01 RW 21") tidak boleh tersisa di sumber.
 */
const ALAMAT_RESMI = 'Grha Trilogika, Jl. Ontoseno no. 47, Jambon 01/21, Trihanggo, Gamping, Sleman, DI Yogyakarta 55291';

beforeEach(function () {
    Schema::disableForeignKeyConstraints();
    Cache::flush();
    config(['seo.base_url' => 'https://trilogikaedutama.id', 'seo.allow_indexing' => true]);
});

/** Teks terlihat dari HTML: tag dibuang, entitas diurai, spasi dan pemenggalan baris dilipat jadi satu spasi. */
function teksAlamat(string $html): string
{
    $html = preg_replace('#<(script|style)\b.*?</\1>#si', ' ', $html) ?? $html;

    return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
}

function alamatJsonLd(string $html): array
{
    preg_match_all('/<script type="application\/ld\+json">(.*?)<\/script>/s', $html, $m);

    return collect($m[1])->flatMap(fn ($json) => json_decode($json, true)['@graph'] ?? [])->all();
}

function buatSuratAlamat(): Surat
{
    return Surat::create([
        'nomor_surat' => '001/ALAMAT', 'tipe' => 'external', 'perihal' => 'Uji alamat', 'tanggal_surat' => '2027-01-02', 'tujuan_nama' => 'Bapak Uji',
        'isi_surat' => '<p>Isi surat uji.</p>', 'penandatangan_nama' => 'Penanda Tangan', 'penandatangan_jabatan' => 'Direktur', 'uuid' => (string) Str::uuid(),
        'status' => 'published', 'created_by' => User::factory()->create()->id,
    ]);
}

test('footer situs (dimuat di semua halaman depan) memuat alamat resmi', function () {
    $html = $this->get('/')->assertOk()->getContent();

    expect(teksAlamat($html))->toContain('Alamat: '.ALAMAT_RESMI.' Telepon:');
});

test('halaman Kontak: kartu Alamat memuat alamat resmi, bukan alamat lama', function () {
    $html = $this->get('/contact')->assertOk()->getContent();

    expect($html)->toMatch('#<h3>Alamat</h3>\s*<p>'.preg_quote(ALAMAT_RESMI, '#').'</p>#')
        ->and($html)->not->toContain('Jl. Kabupaten')->not->toContain('Jalan Kabupaten');
});

test('profil lembaga: kalimat lokasi memuat alamat resmi', function () {
    $html = $this->get('/profil-lembaga')->assertOk()->getContent();
    $teks = teksAlamat($html);

    expect($teks)->toContain('Lembaga Diklat Profesi yang berlokasi di '.ALAMAT_RESMI.'. Kami hadir sebagai mitra strategis')
        ->and($teks)->not->toContain('Jalan Kabupaten')->not->toContain('Jl. Kabupaten');
});

test('kop surat PDF memuat alamat resmi di kedua versi (lama dan v2), dengan data surat sungguhan', function (string $view) {
    $surat = buatSuratAlamat();
    $html = view($view, app(SuratService::class)->getSuratData($surat->id))->render();
    $teks = teksAlamat($html);

    expect($teks)->toContain(ALAMAT_RESMI.' Email: info@trilogikaedutama.id')
        ->and($teks)->not->toContain('Jalan Kabupaten')->not->toContain('Jambon RT 01 RW 21');
})->with(['surat.pdf_v2', 'surat.pdf']);

test('PDF surat tetap dapat dibuat dengan kop baru (jalur nyata generatePDF/getPDFContent)', function () {
    $surat = buatSuratAlamat();
    $pdf = app(SuratService::class)->getPDFContent($surat->id);

    expect(is_string($pdf))->toBeTrue()->and(str_starts_with($pdf, '%PDF'))->toBeTrue();
});

test('JSON-LD Organization memuat alamat resmi (jalan, kota, wilayah, kode pos)', function () {
    $html = $this->get('/')->assertOk()->getContent();
    $org = collect(alamatJsonLd($html))->first(fn ($n) => in_array('Organization', (array) $n['@type']));

    expect($org)->not->toBeNull('JSON-LD Organization tidak tercetak di beranda')
        ->and($org['address']['streetAddress'])->toBe('Grha Trilogika, Jl. Ontoseno no. 47, Jambon 01/21, Trihanggo, Gamping')
        ->and($org['address']['addressLocality'])->toBe('Sleman')
        ->and($org['address']['addressRegion'])->toBe('Daerah Istimewa Yogyakarta')
        ->and($org['address']['postalCode'])->toBe('55291')
        ->and($org['address']['addressCountry'])->toBe('ID')
        ->and(json_encode($org['address']))->toContain('Ontoseno')->not->toContain('Jl. Kabupaten');
});

test('alamat di config/seo.php sama dengan alamat resmi (jalan + kota + wilayah + kode pos)', function () {
    $a = config('seo.organization.address');

    expect($a['street'].', '.$a['locality'])->toBe('Grha Trilogika, Jl. Ontoseno no. 47, Jambon 01/21, Trihanggo, Gamping, Sleman')
        ->and($a['postal_code'])->toBe('55291');
});

test('alamat di footer, Kontak, profil, dan Kebijakan Privasi identik (satu alamat resmi di semua halaman publik)', function () {
    foreach (['/', '/contact', '/profil-lembaga', '/privacy-policy'] as $url) {
        expect(teksAlamat($this->get($url)->assertOk()->getContent()))->toContain(ALAMAT_RESMI);
    }

    // Kebijakan Privasi memuat alamat di badan halamannya sendiri (bagian 11), bukan hanya lewat footer.
    expect(teksAlamat($this->get('/privacy-policy')->getContent()))->toContain('Alamat: '.ALAMAT_RESMI.' Email: info@trilogikaedutama.id');
});

test('sumber aplikasi tidak lagi memuat alamat lama; setiap "Jambon" adalah bagian dari alamat resmi (pemenggalan baris bebas); sisa "Kabupaten" hanya label wilayah', function () {
    // Alamat lama: "Jl./Jalan Kabupaten", "Jambon RT 01 RW 21", dan alamat Nogosaren/Siliwangi dari view lama yang tidak tayang.
    $dilarang = ['Jl. Kabupaten', 'Jalan Kabupaten', 'Jambon RT 01 RW 21', 'Jambon 01/21, Trihanggo, Gamping, Sleman, Yogyakarta 55291', 'Nogosaren', 'Siliwangi', '55592'];
    $akar = base_path();
    $finder = Finder::create()->files()->ignoreUnreadableDirs()
        ->in(array_filter([$akar.'/resources/views', $akar.'/app', $akar.'/config', $akar.'/routes', $akar.'/database', $akar.'/public'], 'is_dir'))
        ->exclude(['storage', 'vendor', 'node_modules'])
        ->name(['*.php', '*.html', '*.txt', '*.xml', '*.json'])->notName(['*.map']);

    $pelanggaran = [];
    $berkasBerjambon = [];

    foreach ($finder as $berkas) {
        if (! $berkas->isReadable()) {
            continue;
        }

        $isi = (string) file_get_contents($berkas->getPathname());
        $relatif = str_replace($akar.'/', '', $berkas->getPathname());

        foreach ($dilarang as $frasa) {
            if (str_contains($isi, $frasa)) {
                $pelanggaran[] = "{$relatif}: memuat \"{$frasa}\"";
            }
        }

        // Lipat <br> dan spasi, sehingga alamat resmi yang dipenggal di baris lain tetap dikenali.
        $terlipat = (string) preg_replace('/\s+/u', ' ', (string) preg_replace('#<br\s*/?>#i', ' ', $isi));
        $jambon = substr_count($terlipat, 'Jambon');

        if ($jambon > 0) {
            $berkasBerjambon[] = $relatif;

            if ($jambon !== substr_count($terlipat, 'Ontoseno no. 47, Jambon 01/21')) {
                $pelanggaran[] = "{$relatif}: ada \"Jambon\" di luar alamat resmi ({$jambon} kemunculan)";
            }
        }
    }

    expect($pelanggaran)->toBe([])
        // Penjaga supaya tes ini tidak diam-diam memindai folder kosong atau melewatkan tempat yang wajib diseragamkan.
        ->and($berkasBerjambon)->toContain(
            'resources/views/layouts/front/footer.blade.php',
            'resources/views/guest/contact.blade.php',
            'resources/views/guest/profil-lembaga.blade.php',
            'resources/views/surat/pdf.blade.php',
            'resources/views/surat/pdf_v2.blade.php',
            'resources/views/guest/privacy-policy.blade.php',
            'config/seo.php',
        );
});
