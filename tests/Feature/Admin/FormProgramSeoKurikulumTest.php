<?php

namespace Tests\Feature\Admin;

use App\Http\Requests\UpdateProgramRequest;
use App\Models\Program;
use App\Models\ProgramSchedule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * BL-6: form admin program punya input meta SEO (judul 60, deskripsi 160 karakter) dan
 * kurikulum (bagian + materi), nilainya tersimpan benar (JSON satu lapis) dan dipakai di
 * halaman publik (tag title/description/keywords + daftar kurikulum). Rule schedule_* yang
 * mati di UpdateProgramRequest dihapus.
 */
class FormProgramSeoKurikulumTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private string $publicDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->publicDir = sys_get_temp_dir().'/form-seo-'.bin2hex(random_bytes(6));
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

    private function kurikulum(): array
    {
        return [
            ['title' => 'Modul 1 – Pengantar "Dasar"', 'materi' => [['name' => 'Materi A / B', 'jp' => '2'], ['name' => 'Materi C', 'jp' => '4']]],
            ['title' => 'Modul 2', 'materi' => []],
        ];
    }

    private function dataTambah(array $override = []): array
    {
        return array_merge([
            'title' => 'Program SEO', 'harga' => 1500000, 'harga_dp' => 500000,
            'content' => '<p>Deskripsi</p>', 'status' => 'active',
            'image' => UploadedFile::fake()->image('sampul.jpg'),
        ], $override);
    }

    private function dataUbah(array $override = []): array
    {
        return array_merge([
            'title' => 'Judul Baru', 'harga' => 2000000, 'harga_dp' => 600000,
            'content' => '<p>Baru</p>', 'status' => 'active',
        ], $override);
    }

    private function program(array $atribut = []): Program
    {
        $program = Program::forceCreate(array_merge([
            'title' => 'Program Uji', 'slug' => 'program-uji', 'link' => 'program-uji',
            'harga' => 1000000, 'harga_dp' => 0, 'content' => '<p>x</p>', 'status' => 'active', 'image' => 'x.jpg',
        ], $atribut));
        ProgramSchedule::create([
            'program_id' => $program->id, 'start_time' => now()->addDay(), 'end_time' => now()->addDays(2),
            'quota' => 10, 'status' => 'open',
        ]);

        return $program;
    }

    // ---- simpan & ubah -----------------------------------------------------------------------------

    public function test_tambah_program_menyimpan_meta_seo_dan_kurikulum_satu_lapis_json(): void
    {
        $this->actingAs($this->admin)->post(route('admin.program.store'), $this->dataTambah([
            'meta_title' => 'Pelatihan K3 Umum Bersertifikat BNSP',
            'meta_description' => 'Ikuti pelatihan K3 umum bersertifikat BNSP bersama Trilogika.',
            'meta_keywords' => 'k3, bnsp, pelatihan',
            'curriculum' => json_encode($this->kurikulum()),
        ]))->assertSessionHasNoErrors();

        $program = Program::firstOrFail();
        $this->assertSame('Pelatihan K3 Umum Bersertifikat BNSP', $program->meta_title);
        $this->assertSame('k3, bnsp, pelatihan', $program->meta_keywords);
        $this->assertSame($this->kurikulum(), $program->kurikulum);

        $mentah = DB::table('programs')->where('id', $program->id)->value('kurikulum');
        $this->assertIsArray(json_decode($mentah, true), 'tidak ter-encode ganda');
    }

    public function test_ubah_program_menyimpan_meta_seo_dan_kurikulum(): void
    {
        $program = $this->program();

        $this->actingAs($this->admin)->put(route('admin.program.update', $program->id), $this->dataUbah([
            'meta_title' => 'Judul SEO', 'meta_description' => 'Deskripsi SEO', 'meta_keywords' => 'a, b',
            'curriculum' => json_encode($this->kurikulum()),
        ]))->assertSessionHasNoErrors();

        $program->refresh();
        $this->assertSame('Judul SEO', $program->meta_title);
        $this->assertSame('Deskripsi SEO', $program->meta_description);
        $this->assertSame($this->kurikulum(), $program->kurikulum);
    }

    public function test_ubah_program_dengan_kurikulum_kosong_mengosongkan_kurikulum(): void
    {
        $program = $this->program(['kurikulum' => json_encode($this->kurikulum())]);

        $this->actingAs($this->admin)->put(route('admin.program.update', $program->id), $this->dataUbah([
            'curriculum' => '[]',
        ]))->assertSessionHasNoErrors();

        $this->assertSame([], $program->refresh()->kurikulum);
    }

    // ---- validasi ---------------------------------------------------------------------------------------

    /** @dataProvider dataTidakValid */
    public function test_tambah_dan_ubah_menolak_data_tidak_valid(array $override, string $kolom): void
    {
        $this->actingAs($this->admin)->post(route('admin.program.store'), $this->dataTambah($override))
            ->assertSessionHasErrors($kolom);
        $this->assertSame(0, Program::count());

        $program = $this->program();
        $this->actingAs($this->admin)->put(route('admin.program.update', $program->id), $this->dataUbah($override))
            ->assertSessionHasErrors($kolom);
        $this->assertNull($program->refresh()->meta_title);
    }

    public static function dataTidakValid(): array
    {
        return [
            'judul meta maks 60' => [['meta_title' => str_repeat('a', 61)], 'meta_title'],
            'deskripsi meta maks 160' => [['meta_description' => str_repeat('a', 161)], 'meta_description'],
            'kata kunci maks 255' => [['meta_keywords' => str_repeat('a', 256)], 'meta_keywords'],
            'kurikulum bukan json' => [['curriculum' => 'bukan json'], 'curriculum'],
            'kurikulum bukan daftar' => [['curriculum' => '"teks"'], 'curriculum'],
            'judul bagian bukan teks' => [['curriculum' => '[{"title":123,"materi":[]}]'], 'curriculum'],
            'judul bagian terlalu panjang' => [['curriculum' => json_encode([['title' => str_repeat('a', 256), 'materi' => []]])], 'curriculum'],
            'materi tanpa nama' => [['curriculum' => json_encode([['title' => 'M', 'materi' => [['jp' => '2']]]])], 'curriculum'],
            'materi bukan daftar' => [['curriculum' => json_encode([['title' => 'M', 'materi' => 'x']])], 'curriculum'],
            'jp bukan angka' => [['curriculum' => json_encode([['title' => 'M', 'materi' => [['name' => 'x', 'jp' => 'banyak']]]])], 'curriculum'],
            'terlalu banyak bagian' => [['curriculum' => json_encode(array_fill(0, 51, ['title' => 'M', 'materi' => []]))], 'curriculum'],
        ];
    }

    public function test_batas_meta_tepat_diterima(): void
    {
        $this->actingAs($this->admin)->post(route('admin.program.store'), $this->dataTambah([
            'meta_title' => str_repeat('a', 60), 'meta_description' => str_repeat('b', 160),
        ]))->assertSessionHasNoErrors();
    }

    public function test_update_program_request_tidak_lagi_punya_rule_schedule(): void
    {
        $kunci = array_keys((new UpdateProgramRequest)->rules());

        $this->assertSame([], array_values(array_filter($kunci, fn ($k) => str_starts_with($k, 'schedule_'))));
    }

    // ---- form -------------------------------------------------------------------------------------------------

    public function test_form_tambah_punya_input_meta_dan_kurikulum(): void
    {
        $this->actingAs($this->admin)->get(route('admin.program.create'))
            ->assertOk()
            ->assertSee('name="meta_title"', false)
            ->assertSee('maxlength="60"', false)
            ->assertSee('name="meta_description"', false)
            ->assertSee('maxlength="160"', false)
            ->assertSee('name="meta_keywords"', false)
            ->assertSee('name="curriculum"', false)
            ->assertSee('id="kurikulum-builder"', false);
    }

    public function test_form_ubah_terisi_data_meta_dan_kurikulum(): void
    {
        $program = $this->program([
            'meta_title' => 'Judul SEO Lama', 'meta_description' => 'Deskripsi SEO lama', 'meta_keywords' => 'kunci lama',
            'kurikulum' => json_encode($this->kurikulum()),
        ]);

        $res = $this->actingAs($this->admin)->get(route('admin.program.edit', $program->id))->assertOk();

        $res->assertSee('name="meta_title"', false)
            ->assertSee('Judul SEO Lama')
            ->assertSee('Deskripsi SEO lama')
            ->assertSee('kunci lama')
            ->assertSee('name="curriculum"', false)
            ->assertSee('id="kurikulum-builder"', false)
            // data awal builder dicetak sebagai JSON aman (tanda < > & dan kutip di-escape)
            ->assertSee('Materi A \/ B', false);
        $this->assertStringNotContainsString('Pengantar "Dasar"', $res->getContent());
    }

    public function test_form_ubah_mempertahankan_input_lama_setelah_validasi_gagal(): void
    {
        $program = $this->program();
        $kirim = json_encode([['title' => 'Dari Old Input', 'materi' => []]]);

        $this->actingAs($this->admin)->from(route('admin.program.edit', $program->id))
            ->put(route('admin.program.update', $program->id), $this->dataUbah([
                'meta_title' => str_repeat('a', 61), 'curriculum' => $kirim,
            ]))->assertSessionHasErrors('meta_title');

        $this->actingAs($this->admin)->get(route('admin.program.edit', $program->id))
            ->assertOk()->assertSee('Dari Old Input');
    }

    // ---- halaman publik ---------------------------------------------------------------------------------------------

    public function test_halaman_detail_memakai_meta_seo_program(): void
    {
        $program = $this->program([
            'meta_title' => 'Pelatihan K3 Umum | Trilogika',
            'meta_description' => 'Deskripsi "SEO" <b>program</b> K3',
            'meta_keywords' => 'k3, bnsp',
        ]);

        $res = $this->get(route('program.slug', $program->slug))->assertOk();

        $res->assertSee('<title>Pelatihan K3 Umum | Trilogika</title>', false)
            // Tag HTML dibuang dari deskripsi (meta description bukan HTML), tanda kutip tetap di-escape.
            ->assertSee('<meta name="description" content="Deskripsi &quot;SEO&quot; program K3">', false)
            ->assertSee('<meta name="keywords" content="k3, bnsp">', false);
    }

    public function test_halaman_detail_tanpa_meta_seo_membuat_judul_dan_deskripsi_otomatis(): void
    {
        // BL-9: meta kosong -> judul program + akhiran situs, deskripsi dari ringkasan isi program.
        $program = $this->program(['content' => '<p>Belajar K3 dasar untuk pekerja konstruksi.</p>']);

        $this->get(route('program.slug', $program->slug))->assertOk()
            ->assertSee('<title>Program Uji | Trilogika Edutama</title>', false)
            ->assertSee('<meta name="description" content="Belajar K3 dasar untuk pekerja konstruksi.">', false);
    }

    public function test_halaman_detail_menampilkan_kurikulum_yang_diisi_admin(): void
    {
        $program = $this->program(['kurikulum' => json_encode($this->kurikulum())]);

        $this->get(route('program.slug', $program->slug))->assertOk()
            ->assertSee('Modul 1 – Pengantar &quot;Dasar&quot;', false)
            ->assertSee('Materi A / B')
            ->assertSee('Modul 2');
    }

    // ---- temuan review ------------------------------------------------------------------------------------------

    public function test_halaman_katalog_tidak_memakai_meta_seo_program_yang_bocor_dari_loop(): void
    {
        $this->program(['meta_title' => 'META A', 'meta_description' => 'DESC A', 'slug' => 'a', 'link' => 'a']);
        $this->program(['title' => 'Program B', 'meta_title' => 'META B', 'meta_description' => 'DESC B', 'slug' => 'b', 'link' => 'b']);

        foreach (['/programs', '/programs?sort=oldest'] as $url) {
            $this->get($url)->assertOk()
                ->assertDontSee('META A')->assertDontSee('META B')
                ->assertDontSee('DESC A', false)->assertDontSee('DESC B', false)
                ->assertSee('<title>Katalog Program Pelatihan dan Sertifikasi | Trilogika Edutama</title>', false);
        }
    }

    public function test_builder_tidak_mengirim_kurikulum_bila_admin_tidak_mengubahnya(): void
    {
        $program = $this->program(['kurikulum' => json_encode(['Bab 1' => ['Materi lama']])]);

        $html = $this->actingAs($this->admin)->get(route('admin.program.edit', $program->id))->assertOk()->getContent();

        // Input tersembunyi non-aktif sampai admin benar-benar menyentuh builder; server mempertahankan data lama.
        $this->assertMatchesRegularExpression('/<input[^>]*id="curriculum-json"[^>]*\bdisabled\b/', $html);
        $this->assertStringContainsString('format kurikulum lama', $html);
    }

    public function test_kurikulum_lama_tidak_terhapus_saat_edit_tanpa_field_curriculum(): void
    {
        $lama = ['Bab 1' => ['Materi lama']];
        $program = $this->program(['kurikulum' => json_encode($lama)]);

        $this->actingAs($this->admin)->put(route('admin.program.update', $program->id), $this->dataUbah())
            ->assertSessionHasNoErrors();

        $this->assertSame($lama, $program->refresh()->kurikulum);
    }

    public function test_bagian_tanpa_judul_dan_jp_kosong_tetap_diterima(): void
    {
        $program = $this->program();
        $data = [['title' => '', 'materi' => [['name' => 'Materi X', 'jp' => '']]]];

        $this->actingAs($this->admin)->put(route('admin.program.update', $program->id), $this->dataUbah([
            'curriculum' => json_encode($data),
        ]))->assertSessionHasNoErrors();

        $this->assertSame($data, $program->refresh()->kurikulum);
    }
}
