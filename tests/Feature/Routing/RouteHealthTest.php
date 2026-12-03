<?php

use App\Models\Article;
use App\Models\Card;
use App\Models\Category;
use App\Models\DataSertifikasi;
use App\Models\ESertif;
use App\Models\FbAds;
use App\Models\FbMessage;
use App\Models\Partner;
use App\Models\PesanProgram;
use App\Models\Peserta;
use App\Models\Portofolio;
use App\Models\Program;
use App\Models\ProgramSchedule;
use App\Models\PromoCode;
use App\Models\ReferralCode;
use App\Models\Schema;
use App\Models\SertifikatKompetensi;
use App\Models\Surat;
use App\Models\Testimonial;
use App\Models\UnitKompetensi;
use App\Models\User;
use App\Models\UserData;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

/**
 * Kesehatan route: tidak ada route GET bernama yang menghasilkan HTTP 5xx.
 *
 * Penyebab 500 yang pernah ada: route menunjuk method/view yang tidak pernah dibuat
 * (resource show tanpa method show, view bulk-create, GuestController::testForm, dst.).
 * Test ini membuka SEMUA route GET bernama sebagai super-admin dua kali:
 *   1. "ada"   : parameter diisi data nyata (record dibuat di test ini),
 *   2. "hilang": parameter diisi ID/slug yang tidak ada (harus 404, bukan 500).
 * Respons 200/302/403/404/405/422 dst. boleh; hanya >= 500 yang gagal.
 */

/**
 * Route yang sengaja TIDAK dibuka, beserta alasannya. Setiap entri harus punya alasan.
 *
 * @return array<string, string> nama route => alasan
 */
function rhRouteDilewati(): array
{
    return [
        // Redeklarasi fungsi imgPath() di Blade: memanggil view ini membuat PHP fatal error
        // ("Cannot redeclare imgPath()") sehingga seluruh proses PHPUnit mati, bukan sekadar 500.
        // Diperbaiki di tugas terpisah (branch claude/fix-imgpath-redeclare); hapus entri ini
        // setelah branch itu digabung.
        'certificate.sertif-dummy' => 'imgPath() redeclare (tugas terpisah)',
        'admin.esertif.preview' => 'imgPath() redeclare (tugas terpisah)',
        'admin.sertifikat-kompetensi.preview' => 'imgPath() redeclare (tugas terpisah)',
        'admin.surat.preview' => 'imgPath() redeclare (tugas terpisah)',
        // GuestController::formApp memakai model Province/Regency yang `use`
        // AzisHapidin\IndoRegion\Traits\*. Paket itu tidak tercantum di composer.json/composer.lock
        // (dan tidak terpasang), sehingga memanggilnya menjadi PHP fatal error, bukan 500 biasa
        // yang bisa ditangkap test. Temuan terpisah: perlu keputusan soal dependensi.
        'form.app' => 'paket azishapidin/indoregion tidak ada di composer.json',
        // Callback OAuth/verifikasi email butuh pihak luar atau tanda tangan URL valid.
        'verification.verify' => 'butuh URL bertanda tangan',
    ];
}

/** Buat satu set record nyata; kembalikan ID/slug/uuid-nya. */
function rhBuatData(User $admin): array
{
    $buat = fn (string $model, array $attr) => $model::unguarded(fn () => $model::create($attr));

    $program = $buat(Program::class, [
        'title' => 'Program Uji Rute', 'harga' => 1000000, 'content' => 'isi', 'status' => 'active',
        'link' => 'program-uji-rute',
    ]);
    $jadwal = $buat(ProgramSchedule::class, ['program_id' => $program->id, 'status' => 'open', 'start_time' => '2026-02-01 09:00:00', 'end_time' => '2026-02-02 17:00:00']);
    $category = $buat(Category::class, ['name' => 'Kategori Uji', 'slug' => 'kategori-uji']);
    $schema = $buat(Schema::class, ['jenis' => 'KKNI', 'nomor' => 'SKM-1', 'judul' => 'Skema Uji']);
    $uk = $buat(UnitKompetensi::class, [
        'schema_id' => $schema->id, 'kode' => 'UK.1', 'judul' => 'Unit Uji', 'jenis_standar' => 'SKKNI',
    ]);
    $peserta = $buat(Peserta::class, ['nama' => 'Peserta Uji', 'alamat' => 'Jl. Uji 1', 'email' => 'peserta@example.com']);

    $esertifDraft = $buat(ESertif::class, [
        'peserta_id' => $peserta->id, 'program_id' => $program->id, 'schema_id' => $schema->id, 'status' => 'draft',
    ]);
    $esertifTerbit = $buat(ESertif::class, [
        'peserta_id' => $peserta->id, 'program_id' => $program->id, 'schema_id' => $schema->id, 'status' => 'published',
        'uuid' => (string) Str::uuid(), 'no_sertifikat' => 'ES/001', 'tanggal_terbit' => '2026-01-01',
        'predikat' => 'KOMPETEN', 'predikat_en' => 'COMPETENT',
    ]);
    $kompDraft = $buat(SertifikatKompetensi::class, [
        'peserta_id' => $peserta->id, 'program_id' => $program->id, 'schema_id' => $schema->id, 'status' => 'draft',
    ]);
    $kompTerbit = $buat(SertifikatKompetensi::class, [
        'peserta_id' => $peserta->id, 'program_id' => $program->id, 'schema_id' => $schema->id, 'status' => 'published',
        'uuid' => (string) Str::uuid(), 'no_sertifikat' => 'SK/001', 'tanggal_terbit' => '2026-01-01',
        'predikat' => 'KOMPETEN', 'predikat_en' => 'COMPETENT',
    ]);

    // Pemohon sertifikasi dengan data diri lengkap (termasuk wilayah) dan pemohon tanpa data diri.
    DB::table('provinces')->insert(['id' => 11, 'name' => 'Prov Uji']);
    DB::table('regencies')->insert(['id' => 1101, 'province_id' => 11, 'name' => 'Kab Uji']);
    DB::table('districts')->insert(['id' => 110101, 'regency_id' => 1101, 'name' => 'Kec Uji']);
    DB::table('villages')->insert(['id' => 1101012001, 'district_id' => 110101, 'name' => 'Kel Uji']);
    $pemohon = User::factory()->create();
    $buat(UserData::class, [
        'user_id' => $pemohon->id, 'nama' => 'Pemohon Uji', 'pendidikan' => 'S1', 'tanggal_lahir' => '1990-01-01',
        'tempat_lahir' => 'Bandung', 'alamat' => 'Jl. Uji', 'kalurahan' => 1101012001, 'kecamatan' => 110101,
        'kabupaten' => 1101, 'provinsi' => 11, 'jenis_kelamin' => 'L', 'warga_negara' => 'WNI',
        'telepon' => '0812', 'kode_pos' => '40111', 'nik' => '3200000000000001', 'nama_sekolah' => 'Univ Uji',
    ]);
    $sertifikasi = $buat(DataSertifikasi::class, [
        'user_id' => $pemohon->id, 'schema_id' => $schema->id, 'status' => 'diterima', 'tujuan' => 'sertifikasi',
    ]);
    $tanpaDataDiri = $buat(DataSertifikasi::class, [
        'user_id' => User::factory()->create()->id, 'schema_id' => $schema->id, 'status' => 'daftar', 'tujuan' => 'sertifikasi',
    ]);

    $pesanan = $buat(PesanProgram::class, [
        'id_program' => $program->id, 'nama' => 'Dewi', 'email' => 'dewi@example.com', 'no_hp' => '0812',
        'tempat_lahir' => 'Bandung', 'tgl_lahir' => '1995-03-04', 'jenis_kelamin' => 'Perempuan',
        'alamat_ktp' => 'Jl. KTP', 'alamat_domisili' => 'Jl. Domisili', 'pendidikan' => 'S1', 'nama_sekolah' => 'Univ',
    ]);
    // Status lunas: halaman detail tidak menyinkronkan ke Midtrans (pihak luar).
    $pesanan->forceFill(['status' => 'paid_full', 'harga' => 1000000, 'order_id' => 'ORD-UJI-1'])->save();

    $fbAds = $buat(FbAds::class, [
        'title' => 'Iklan Uji', 'price' => 1000, 'image' => 'x.jpg', 'pixels' => '123', 'link' => 'iklan-uji',
    ]);
    $fbMessage = $buat(FbMessage::class, ['fbads_id' => $fbAds->id, 'name' => 'Lead', 'no_tlp' => '0812', 'instansi' => 'PT Uji']);
    $article = $buat(Article::class, ['title' => 'Artikel Uji', 'content' => 'isi', 'image' => 'x.jpg', 'slug' => 'artikel-uji']);
    $porto = $buat(Portofolio::class, ['title' => 'Porto Uji', 'slug' => 'porto-uji', 'content' => 'isi', 'image' => 'x.jpg']);
    $card = $buat(Card::class, ['title' => 'Kartu', 'content' => 'isi', 'icon' => 'bi-star']);
    $partner = $buat(Partner::class, ['title' => 'Mitra', 'slug' => 'mitra', 'content' => 'isi']);
    $testimonial = $buat(Testimonial::class, ['name' => 'Budi', 'testimonial' => 'bagus']);
    $promo = $buat(PromoCode::class, ['code' => 'UJI10', 'name' => 'Promo Uji', 'value' => 10, 'created_by' => $admin->id]);
    $referral = $buat(ReferralCode::class, [
        'code' => 'REFUJI', 'name' => 'Referral Uji', 'type' => 'cashback', 'value' => 5, 'created_by' => $admin->id,
    ]);
    $surat = $buat(Surat::class, [
        'perihal' => 'Perihal Uji', 'tanggal_surat' => '2026-01-01', 'tujuan_nama' => 'Bapak Uji', 'isi_surat' => 'isi',
        'penandatangan_nama' => 'Direktur', 'penandatangan_jabatan' => 'Direktur', 'created_by' => $admin->id,
        'status' => 'published', 'uuid' => (string) Str::uuid(), 'nomor_surat' => '001/UJI/2026',
    ]);

    return [
        'program' => $program, 'jadwal' => $jadwal, 'category' => $category, 'schema' => $schema, 'uk' => $uk,
        'peserta' => $peserta, 'esertifDraft' => $esertifDraft, 'esertif' => $esertifTerbit,
        'kompDraft' => $kompDraft, 'komp' => $kompTerbit, 'sertifikasi' => $sertifikasi,
        'tanpaDataDiri' => $tanpaDataDiri, 'pesanan' => $pesanan, 'fbAds' => $fbAds, 'fbMessage' => $fbMessage,
        'article' => $article, 'porto' => $porto, 'card' => $card, 'partner' => $partner,
        'testimonial' => $testimonial, 'promo' => $promo, 'referral' => $referral, 'surat' => $surat,
        'user' => $admin,
    ];
}

/** Nilai parameter route. $d null = pakai ID/slug yang pasti tidak ada. */
function rhNilaiParameter(string $param, string $namaRoute, ?array $d): string
{
    if ($d === null) {
        return match ($param) {
            'uuid' => '00000000-0000-4000-8000-000000000000',
            'slug', 'link', 'token', 'hash', 'category' => 'tidak-ada',
            default => '999999',
        };
    }

    return (string) match ($param) {
        'slug' => match (true) {
            str_starts_with($namaRoute, 'article.') => $d['article']->slug,
            str_starts_with($namaRoute, 'portofolio.') => $d['porto']->slug,
            default => $d['program']->slug,
        },
        'link' => str_starts_with($namaRoute, 'page.meta') ? $d['fbAds']->link : $d['program']->link,
        'uuid' => match (true) {
            str_starts_with($namaRoute, 'pay.') => $d['pesanan']->uuid,
            str_starts_with($namaRoute, 'surat.') => $d['surat']->uuid,
            default => $d['esertif']->uuid,
        },
        'id' => match (true) {
            str_contains($namaRoute, 'data-sertifikasi') => $d['sertifikasi']->id,
            str_contains($namaRoute, 'esertif') => $d['esertif']->id,
            str_contains($namaRoute, 'sertifikat-kompetensi') => $d['komp']->id,
            str_contains($namaRoute, 'surat') => $d['surat']->id,
            default => $d['schema']->id,
        },
        'schemaId', 'schema' => $d['schema']->id,
        'category' => $d['category']->slug,
        'article' => $d['article']->id,
        'card' => $d['card']->id,
        'referralCode', 'referral_code' => $d['referral']->id,
        'data_sertifikasi' => $d['sertifikasi']->id,
        'esertif' => $d['esertif']->id,
        'fbAd' => $d['fbAds']->id,
        'fbMessage' => $d['fbMessage']->id,
        'partner' => $d['partner']->id,
        'pesan_program' => $d['pesanan']->id,
        'pesertum' => $d['peserta']->id,
        'portofolio' => $d['porto']->id,
        'program' => $d['program']->id,
        'promo_code' => $d['promo']->id,
        'sertifikat_kompetensi' => $d['komp']->id,
        'schedule' => $d['jadwal']->id,
        'surat' => $d['surat']->id,
        'testimonial' => $d['testimonial']->id,
        'unit_kompetensi' => $d['uk']->id,
        'user' => $d['user']->id,
        default => '999999',
    };
}

/** @return array<int, array{0: string, 1: string}> daftar [nama route, URL] */
function rhDaftarUrl(?array $data): array
{
    $dilewati = rhRouteDilewati();
    $hasil = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        $nama = $route->getName();
        if (! $nama || ! in_array('GET', $route->methods(), true) || isset($dilewati[$nama])) {
            continue;
        }
        $uri = preg_replace_callback('/\{(\w+)\??\}/', fn ($m) => rhNilaiParameter($m[1], $nama, $data), $route->uri());
        $hasil[] = [$nama, '/'.ltrim($uri, '/')];
    }

    return $hasil;
}

function rhPeriksa($test, ?array $data): array
{
    $rusak = [];
    foreach (rhDaftarUrl($data) as [$nama, $url]) {
        $res = $test->get($url);
        if ($res->getStatusCode() >= 500) {
            $e = $res->exception ?? null;
            $rusak[] = $res->getStatusCode().' '.$nama.' '.$url.($e ? ' => '.class_basename($e).': '.Str::limit($e->getMessage(), 120) : '');
        }
    }

    return $rusak;
}

beforeEach(function () {
    foreach (['super-admin', 'admin', 'alumni', 'guest'] as $role) {
        Role::findOrCreate($role);
    }
    $this->admin = User::factory()->create();
    $this->admin->assignRole('super-admin');
    $this->actingAs($this->admin);
});

test('tidak ada route GET bernama yang 5xx saat datanya ada', function () {
    $data = rhBuatData($this->admin);

    expect(rhPeriksa($this, $data))->toBe([]);
});

test('tidak ada route GET bernama yang 5xx saat datanya tidak ada (harus 404, bukan 500)', function () {
    expect(rhPeriksa($this, null))->toBe([]);
});

test('route yang dilewati hanya yang punya alasan dan memang terdaftar', function () {
    foreach (rhRouteDilewati() as $nama => $alasan) {
        expect(Route::has($nama))->toBeTrue("$nama tidak terdaftar; hapus dari daftar dilewati")
            ->and($alasan)->not->toBe('');
    }

    // Cakupan nyata: ratusan route dibuka, bukan daftar kosong.
    expect(count(rhDaftarUrl(null)))->toBeGreaterThan(100);
});

test('perbaikan 500: route yang tidak punya halamannya sekarang 404/405, bukan 500', function () {
    foreach ([
        '/metamassage',
        '/test/form',
        '/admin/categories/1',
        '/admin/pesan-program/create',
        '/admin/partner/1',
        '/admin/testimonial/1',
        '/admin/peserta/1',
        '/admin/promo-code/1',
        '/admin/esertif/bulk/create',
    ] as $url) {
        expect($this->get($url)->getStatusCode())->toBeIn([404, 405], $url);
    }
});

test('unduh PDF data sertifikasi: 404 bila ID atau data diri tidak ada, PDF bila lengkap', function () {
    $d = rhBuatData($this->admin);

    $this->get('/admin/downloadPdf/999999')->assertNotFound();
    $this->get('/admin/downloadPdf/'.$d['tanpaDataDiri']->id)->assertNotFound();

    $res = $this->get('/admin/downloadPdf/'.$d['sertifikasi']->id);
    $res->assertOk();
    expect($res->headers->get('content-type'))->toContain('application/pdf');
});

test('data-sertifikasi.data menunjuk method yang ada dan mengembalikan JSON DataTables', function () {
    rhBuatData($this->admin);

    $this->getJson('/admin/getDataSertifikasi?draw=1&start=0&length=10', ['X-Requested-With' => 'XMLHttpRequest'])
        ->assertOk()
        ->assertJsonStructure(['draw', 'recordsTotal', 'data']);
});

test('halaman daftar sertifikasi dengan skema yang tidak ada 404, bukan 500', function () {
    $this->get('/show-sertifikasi/999999')->assertNotFound();
});

test('sertifikat kompetensi: form edit terbuka (draft maupun terbit) dan update menyimpan perubahan', function () {
    $d = rhBuatData($this->admin);

    foreach (['komp', 'kompDraft'] as $kunci) {
        $this->get(route('admin.sertifikat-kompetensi.edit', $d[$kunci]->id))
            ->assertOk()
            ->assertSee('Edit Sertifikat Kompetensi');
    }

    $baru = Schema::unguarded(fn () => Schema::create(['jenis' => 'KKNI', 'nomor' => 'SKM-2', 'judul' => 'Skema Baru']));

    $this->put(route('admin.sertifikat-kompetensi.update', $d['komp']->id), [
        'peserta_id' => $d['peserta']->id,
        'program_id' => $d['program']->id,
        'schema_id' => $baru->id,
        'predikat' => 'BELUM KOMPETEN',
        'predikat_en' => 'NOT YET COMPETENT',
        // Field yang tidak boleh diubah lewat form ini harus diabaikan.
        'no_sertifikat' => 'DIUBAH',
        'status' => 'draft',
    ])->assertRedirect(route('admin.sertifikat-kompetensi.show', $d['komp']->id));

    $komp = $d['komp']->fresh();
    expect($komp->schema_id)->toBe($baru->id)
        ->and($komp->predikat)->toBe('BELUM KOMPETEN')
        ->and($komp->no_sertifikat)->toBe('SK/001')
        ->and($komp->status)->toBe('published');

    // Validasi: skema yang tidak ada ditolak.
    $this->put(route('admin.sertifikat-kompetensi.update', $d['komp']->id), [
        'peserta_id' => $d['peserta']->id, 'program_id' => $d['program']->id, 'schema_id' => 999999,
        'predikat' => 'KOMPETEN', 'predikat_en' => 'COMPETENT',
    ])->assertSessionHasErrors('schema_id');
});

test('sertifikat kompetensi terbit: admin biasa tidak boleh edit/update (hanya super-admin), draft tetap boleh', function () {
    $d = rhBuatData($this->admin);
    $lain = Peserta::unguarded(fn () => Peserta::create(['nama' => 'Peserta Lain', 'alamat' => 'Jl. Lain 2', 'email' => 'lain@example.test']));

    $adminBiasa = User::factory()->create();
    $adminBiasa->assignRole('admin');
    $this->actingAs($adminBiasa);

    $payload = fn (int $pesertaId) => [
        'peserta_id' => $pesertaId,
        'program_id' => $d['program']->id,
        'schema_id' => $d['schema']->id,
        'predikat' => 'KOMPETEN',
        'predikat_en' => 'COMPETENT',
    ];
    $pesertaAsli = $d['komp']->peserta_id;

    // Sertifikat sudah di-ACC: ditolak di server, data tidak berubah.
    $this->get(route('admin.sertifikat-kompetensi.edit', $d['komp']->id))->assertForbidden();
    $this->put(route('admin.sertifikat-kompetensi.update', $d['komp']->id), $payload($lain->id))->assertForbidden();
    expect($d['komp']->fresh()->peserta_id)->toBe($pesertaAsli);

    // Tombol Edit tidak ditampilkan di halaman detail untuk admin biasa pada sertifikat terbit.
    $this->get(route('admin.sertifikat-kompetensi.show', $d['komp']->id))
        ->assertOk()
        ->assertDontSee(route('admin.sertifikat-kompetensi.edit', $d['komp']->id));

    // Draft belum di-ACC, jadi admin biasa masih boleh mengubahnya (dan tombolnya tampil).
    $this->get(route('admin.sertifikat-kompetensi.show', $d['kompDraft']->id))
        ->assertSee(route('admin.sertifikat-kompetensi.edit', $d['kompDraft']->id));
    $this->get(route('admin.sertifikat-kompetensi.edit', $d['kompDraft']->id))->assertOk();
    $this->put(route('admin.sertifikat-kompetensi.update', $d['kompDraft']->id), $payload($lain->id))
        ->assertRedirect(route('admin.sertifikat-kompetensi.show', $d['kompDraft']->id));
    expect($d['kompDraft']->fresh()->peserta_id)->toBe($lain->id);

    // Super-admin tetap boleh mengubah sertifikat terbit (tombol tampil, update berhasil).
    $this->actingAs($this->admin);
    $this->get(route('admin.sertifikat-kompetensi.show', $d['komp']->id))
        ->assertSee(route('admin.sertifikat-kompetensi.edit', $d['komp']->id));
    $this->put(route('admin.sertifikat-kompetensi.update', $d['komp']->id), $payload($lain->id))
        ->assertRedirect(route('admin.sertifikat-kompetensi.show', $d['komp']->id));
    expect($d['komp']->fresh()->peserta_id)->toBe($lain->id);
});

test('halaman indeks pesanan tidak lagi memuat route update-status yang tidak ada', function () {
    foreach (['admin.pesan-program.index', 'admin.pesan-webinar.index'] as $nama) {
        $this->get(route($nama))->assertOk()->assertDontSee('update-status');
    }

    expect(Route::has('admin.pesan-program.update-status'))->toBeFalse();
});
