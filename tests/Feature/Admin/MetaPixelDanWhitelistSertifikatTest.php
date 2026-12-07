<?php

namespace Tests\Feature\Admin;

use App\Models\ESertif;
use App\Models\Peserta;
use App\Models\Program;
use App\Models\ProgramSchedule;
use App\Models\Schema;
use App\Models\SertifikatKompetensi;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * BL-5: (1) meta_pixel_id program hanya angka 5-20 digit dan dicetak lewat JSON (bukan mentah)
 * ke JavaScript; data lama yang tidak valid diabaikan. (2) DataTables e-sertifikat dan sertifikat
 * kompetensi hanya mencari/mengurutkan kolom yang tampil.
 */
class MetaPixelDanWhitelistSertifikatTest extends TestCase
{
    use RefreshDatabase;

    private const SERANGAN = "'); alert(1); //";

    private User $admin;

    private string $publicDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->publicDir = sys_get_temp_dir().'/pixel-test-'.bin2hex(random_bytes(6));
        File::makeDirectory($this->publicDir.'/image/program', 0755, true);
        $this->app->usePublicPath($this->publicDir);

        foreach (['super-admin', 'admin'] as $nama) {
            Role::findOrCreate($nama);
        }
        $this->admin = User::factory()->create();
        $this->admin->assignRole('admin');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->publicDir);

        parent::tearDown();
    }

    private function dataProgram(array $override = []): array
    {
        return array_merge([
            'title' => 'Program Pixel', 'harga' => 1500000, 'harga_dp' => 500000,
            'content' => '<p>x</p>', 'status' => 'active',
            'image' => UploadedFile::fake()->image('sampul.jpg'),
        ], $override);
    }

    private function programDenganPixel(?string $pixel): Program
    {
        $program = Program::forceCreate([
            'title' => 'Program Pixel', 'slug' => 'program-pixel', 'link' => 'program-pixel',
            'harga' => 1000000, 'harga_dp' => 0, 'content' => '<p>x</p>', 'status' => 'active',
            'image' => 'x.jpg', 'meta_pixel_id' => $pixel,
        ]);
        ProgramSchedule::create([
            'program_id' => $program->id, 'start_time' => now()->addDay(), 'end_time' => now()->addDays(2),
            'quota' => 10, 'status' => 'open',
        ]);

        return $program;
    }

    // ---- validasi form admin -------------------------------------------------------------------

    /** @dataProvider pixelTidakValid */
    public function test_tambah_program_menolak_meta_pixel_id_tidak_valid(string $nilai): void
    {
        $this->actingAs($this->admin)->post(route('admin.program.store'), $this->dataProgram(['meta_pixel_id' => $nilai]))
            ->assertSessionHasErrors('meta_pixel_id');

        $this->assertSame(0, Program::count());
    }

    /** @dataProvider pixelTidakValid */
    public function test_ubah_program_menolak_meta_pixel_id_tidak_valid(string $nilai): void
    {
        $program = $this->programDenganPixel(null);

        $this->actingAs($this->admin)->put(route('admin.program.update', $program->id), [
            'title' => 'Judul', 'harga' => 1000000, 'harga_dp' => 0, 'content' => '<p>x</p>',
            'status' => 'active', 'meta_pixel_id' => $nilai,
        ])->assertSessionHasErrors('meta_pixel_id');

        $this->assertNull($program->refresh()->meta_pixel_id);
    }

    public static function pixelTidakValid(): array
    {
        return [
            'serangan js' => [self::SERANGAN],
            'huruf' => ['abcdefghij'],
            'terlalu pendek' => ['1234'],
            'terlalu panjang' => [str_repeat('1', 21)],
            'campuran' => ['12345abc'],
        ];
    }

    public function test_meta_pixel_id_valid_dan_kosong_diterima(): void
    {
        $this->actingAs($this->admin)->post(route('admin.program.store'), $this->dataProgram(['meta_pixel_id' => '123456789012345']))
            ->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post(route('admin.program.store'), $this->dataProgram(['title' => 'Tanpa Pixel']))
            ->assertSessionHasNoErrors();

        $this->assertSame('123456789012345', Program::where('title', 'Program Pixel')->firstOrFail()->meta_pixel_id);
        $this->assertNull(Program::where('title', 'Tanpa Pixel')->firstOrFail()->meta_pixel_id);
    }

    public function test_meta_pixel_id_dipangkas_spasinya_sebelum_validasi(): void
    {
        $this->actingAs($this->admin)->post(route('admin.program.store'), $this->dataProgram(['meta_pixel_id' => '  123456789  ']))
            ->assertSessionHasNoErrors();

        $this->assertSame('123456789', Program::firstOrFail()->meta_pixel_id);
    }

    // ---- cetak di view ---------------------------------------------------------------------------

    public function test_pixel_valid_program_dicetak_sebagai_json_string(): void
    {
        config(['tracking.meta_pixel.enabled' => true]);
        $program = $this->programDenganPixel('123456789012345');

        $this->get(route('mendaftar.program', $program->link))
            ->assertOk()
            ->assertSee("fbq('init', \"123456789012345\");", false);
    }

    public function test_pixel_tidak_valid_di_database_tidak_dicetak_dan_memakai_pixel_default(): void
    {
        config(['tracking.meta_pixel.enabled' => true, 'tracking.meta_pixel.pixel_id' => '1234567890']);
        $program = $this->programDenganPixel(self::SERANGAN);

        $res = $this->get(route('mendaftar.program', $program->link))->assertOk();

        $res->assertDontSee('alert(1)', false);
        $res->assertSee("fbq('init', \"1234567890\");", false);
    }

    public function test_pixel_tidak_valid_tanpa_pixel_default_tidak_mencetak_skrip_pixel(): void
    {
        config(['tracking.meta_pixel.enabled' => false]);
        $program = $this->programDenganPixel(self::SERANGAN);

        $this->get(route('mendaftar.program', $program->link))
            ->assertOk()
            ->assertDontSee('alert(1)', false)
            ->assertDontSee("fbq('init'", false);
    }

    public function test_meta_pixel_id_berupa_array_ditolak_422_bukan_500(): void
    {
        $this->actingAs($this->admin)->post(route('admin.program.store'), $this->dataProgram(['meta_pixel_id' => ['x']]))
            ->assertSessionHasErrors('meta_pixel_id');
    }

    public function test_pixel_program_mati_bila_saklar_utama_mati(): void
    {
        config(['tracking.meta_pixel.enabled' => false]);
        $program = $this->programDenganPixel('123456789012345');

        $this->get(route('mendaftar.program', $program->link))
            ->assertOk()
            ->assertDontSee("fbq('init'", false)
            ->assertDontSee('facebook.com/tr?id=', false)
            ->assertDontSee('connect.facebook.net', false);
    }

    public function test_halaman_meta_ads_mencetak_pixel_iklan_yang_valid_sebagai_json_dan_url_ter_encode(): void
    {
        config(['tracking.meta_pixel.enabled' => true]);
        \App\Models\FbAds::create([
            'title' => 'Iklan', 'price' => 100, 'image' => 'i.jpg', 'link' => 'promo-ads',
            'pixels' => '123456789012345',
        ]);

        $this->withoutVite();
        $html = $this->get('/meta/promo-ads')->assertOk()->getContent();

        $this->assertStringContainsString('fbq(\'init\', "123456789012345");', $html);
        $this->assertStringContainsString('tr?id=123456789012345&ev=PageView', $html);
    }

    public function test_halaman_meta_ads_tidak_mencetak_pixel_iklan_yang_tidak_valid(): void
    {
        config(['tracking.meta_pixel.enabled' => true, 'tracking.meta_pixel.pixel_id' => '9876543210']);
        \App\Models\FbAds::create([
            'title' => 'Iklan', 'price' => 100, 'image' => 'i.jpg', 'link' => 'promo-ads',
            'pixels' => "12\\3'x&ev=Z",
        ]);

        $this->withoutVite();
        $html = $this->get('/meta/promo-ads')->assertOk()->getContent();

        // Pixel iklan yang rusak ditolak; jatuh ke pixel global yang valid, tidak pernah dicetak mentah.
        $this->assertStringNotContainsString("fbq('init', \"12", $html);
        $this->assertStringNotContainsString('facebook.com/tr?id=12', $html);
        $this->assertStringContainsString('fbq(\'init\', "9876543210");', $html);
    }

    public function test_halaman_meta_ads_mati_total_bila_saklar_utama_mati(): void
    {
        config(['tracking.meta_pixel.enabled' => false]);
        \App\Models\FbAds::create([
            'title' => 'Iklan', 'price' => 100, 'image' => 'i.jpg', 'link' => 'promo-ads',
            'pixels' => '123456789012345',
        ]);

        $this->withoutVite();
        $this->get('/meta/promo-ads')->assertOk()
            ->assertDontSee("fbq('init'", false)
            ->assertDontSee('facebook.com/tr?id=', false)
            ->assertSee("typeof fbq === 'function'", false); // skrip pendaftaran tak memutus alur tanpa fbq
    }

    // ---- whitelist DataTables sertifikat ---------------------------------------------------------------

    private function peserta(): Peserta
    {
        return Peserta::forceCreate(['nama' => 'Peserta Sertif', 'email' => 'ps@example.test', 'alamat' => 'Jl. Rahasia 99']);
    }

    private function bahanSertifikat(): array
    {
        $program = Program::forceCreate([
            'title' => 'Program Sertif', 'slug' => 'program-sertif', 'link' => 'program-sertif',
            'harga' => 1, 'harga_dp' => 0, 'content' => 'c', 'status' => 'active', 'image' => 'x.jpg',
        ]);
        $schema = Schema::forceCreate(['nomor' => 'SKM-1', 'jenis' => 'KKNI', 'judul' => 'Skema Satu']);

        return [$this->peserta(), $program, $schema];
    }

    private function dtUrl(string $url, string $namaKolomLain): string
    {
        $kolom = [
            ['data' => 'DT_RowIndex', 'name' => 'DT_RowIndex', 'searchable' => 'false', 'orderable' => 'false'],
            ['data' => 'no_sertifikat', 'name' => 'no_sertifikat', 'searchable' => 'true', 'orderable' => 'true'],
            ['data' => 'peserta_nama', 'name' => 'peserta.nama', 'searchable' => 'true', 'orderable' => 'true'],
            // kolom yang TIDAK tampil di tabel, dikirim penyerang dengan pencarian per-kolom
            ['data' => 'x', 'name' => $namaKolomLain, 'searchable' => 'true', 'orderable' => 'true', 'search' => ['value' => 'tidak-ada-di-data', 'regex' => 'false']],
        ];

        return $url.'?'.http_build_query([
            'draw' => 1, 'start' => 0, 'length' => 25,
            'columns' => $kolom, 'search' => ['value' => '', 'regex' => 'false'],
            'order' => [['column' => 3, 'dir' => 'asc']],
        ]);
    }

    private function ajax(string $url): array
    {
        $this->app->forgetInstance('datatables.request');
        $this->app->forgetInstance('datatables');

        $res = $this->actingAs($this->admin)
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'])
            ->get($url);
        $res->assertOk();

        return $res->json();
    }

    public function test_datatables_esertif_mengabaikan_pencarian_kolom_yang_tidak_tampil(): void
    {
        [$peserta, $program, $schema] = $this->bahanSertifikat();
        ESertif::forceCreate([
            'peserta_id' => $peserta->id, 'program_id' => $program->id, 'schema_id' => $schema->id,
            'status' => 'published', 'uuid' => (string) Str::uuid(), 'no_sertifikat' => 'ES/001', 'tanggal_terbit' => '2026-01-01',
            'predikat' => 'KOMPETEN', 'predikat_en' => 'COMPETENT',
        ]);

        $json = $this->ajax($this->dtUrl(route('admin.esertif.index'), 'peserta.alamat'));

        $this->assertSame(1, $json['recordsFiltered'], 'pencarian di kolom peserta.alamat (tidak tampil) harus diabaikan');
    }

    public function test_datatables_sertifikat_kompetensi_mengabaikan_pencarian_kolom_yang_tidak_tampil(): void
    {
        [$peserta, $program, $schema] = $this->bahanSertifikat();
        SertifikatKompetensi::forceCreate([
            'peserta_id' => $peserta->id, 'program_id' => $program->id, 'schema_id' => $schema->id,
            'status' => 'published', 'uuid' => (string) Str::uuid(), 'no_sertifikat' => 'SK/001', 'tanggal_terbit' => '2026-01-01',
        ]);

        $json = $this->ajax($this->dtUrl(route('admin.sertifikat-kompetensi.index'), 'peserta.alamat'));

        $this->assertSame(1, $json['recordsFiltered']);
    }

    public function test_datatables_sertifikat_tetap_bisa_mencari_kolom_yang_tampil(): void
    {
        [$peserta, $program, $schema] = $this->bahanSertifikat();
        ESertif::forceCreate([
            'peserta_id' => $peserta->id, 'program_id' => $program->id, 'schema_id' => $schema->id,
            'status' => 'published', 'uuid' => (string) Str::uuid(), 'no_sertifikat' => 'ES/001', 'tanggal_terbit' => '2026-01-01',
            'predikat' => 'KOMPETEN', 'predikat_en' => 'COMPETENT',
        ]);

        $kolom = [
            ['data' => 'no_sertifikat', 'name' => 'no_sertifikat', 'searchable' => 'true', 'orderable' => 'true'],
            ['data' => 'peserta_nama', 'name' => 'peserta.nama', 'searchable' => 'true', 'orderable' => 'true'],
        ];
        $url = route('admin.esertif.index').'?'.http_build_query([
            'draw' => 1, 'start' => 0, 'length' => 25, 'columns' => $kolom,
            'search' => ['value' => 'Peserta Sertif', 'regex' => 'false'],
        ]);

        $this->assertSame(1, $this->ajax($url)['recordsFiltered']);
    }
}
