<?php

namespace Tests\Feature\Admin;

use App\Models\Category;
use App\Models\Program;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\Support\SiapkanFormAdmin;
use Tests\TestCase;

/**
 * S11: simpan program/kategori error 500 karena link atau slug kembar (kolom unique, termasuk baris
 * program yang sudah dihapus lunak). R15: kategori induk yang punya sub-kategori tidak boleh dipindah
 * ke bawah kategori lain, dan parent_id hanya boleh kategori level atas.
 */
class LinkSlugProgramDanKategoriTest extends TestCase
{
    use RefreshDatabase;
    use SiapkanFormAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->siapkanFormAdmin();
    }

    protected function tearDown(): void
    {
        $this->bersihkanFormAdmin();
        parent::tearDown();
    }

    private function program(array $atribut = []): Program
    {
        return Program::create(array_merge([
            'title' => 'Program Uji', 'harga' => 1000000, 'harga_dp' => 250000,
            'content' => '<p>x</p>', 'status' => 'active',
        ], $atribut));
    }

    private function simpanProgram(array $override = [])
    {
        return $this->actingAs($this->admin)->from(route('admin.program.create'))->post(route('admin.program.store'), array_merge([
            'title' => 'Pelatihan Baru',
            'harga' => 1500000,
            'harga_dp' => 500000,
            'content' => '<p>Deskripsi</p>',
            'status' => 'active',
            'image' => UploadedFile::fake()->image('sampul.jpg'),
        ], $override));
    }

    // ------------------------------------------------------------------
    // S11: program
    // ------------------------------------------------------------------

    public function test_s11_tambah_program_dengan_link_kembar_ditolak_bukan_error_500(): void
    {
        $this->program(['title' => 'Program Pertama', 'link' => 'daftar-k3']);

        $this->simpanProgram(['title' => 'Program Kedua', 'link' => 'daftar-k3'])
            ->assertRedirect(route('admin.program.create'))
            ->assertSessionHasErrors('link');

        $this->assertSame(1, Program::count());
    }

    public function test_s11_link_milik_program_yang_sudah_dihapus_juga_ditolak(): void
    {
        $lama = $this->program(['title' => 'Program Lama', 'link' => 'daftar-k3']);
        $lama->delete();

        $this->simpanProgram(['title' => 'Program Pengganti', 'link' => 'daftar-k3'])
            ->assertRedirect(route('admin.program.create'))
            ->assertSessionHasErrors('link');

        $this->assertSame(0, Program::count());
    }

    public function test_s11_pesan_link_kembar_berbahasa_indonesia(): void
    {
        $this->program(['link' => 'daftar-k3']);

        $this->simpanProgram(['title' => 'Program Kedua', 'link' => 'daftar-k3']);

        $this->assertStringContainsString('Link sudah dipakai program lain', session('errors')->first('link'));
    }

    public function test_s11_ubah_program_dengan_link_miliknya_sendiri_tetap_lolos(): void
    {
        $program = $this->program(['link' => 'daftar-k3']);

        $this->actingAs($this->admin)->put(route('admin.program.update', $program), [
            'title' => 'Program Uji Diubah', 'harga' => 1000000, 'harga_dp' => 250000,
            'content' => '<p>x</p>', 'status' => 'active', 'link' => 'daftar-k3',
        ])->assertRedirect(route('admin.program.index'))->assertSessionHasNoErrors();

        $this->assertSame('Program Uji Diubah', $program->fresh()->title);
    }

    public function test_s11_ubah_program_ke_link_program_lain_ditolak(): void
    {
        $this->program(['title' => 'Program A', 'link' => 'link-a']);
        $b = $this->program(['title' => 'Program B', 'link' => 'link-b']);

        $this->actingAs($this->admin)->from(route('admin.program.edit', $b))->put(route('admin.program.update', $b), [
            'title' => 'Program B', 'harga' => 1000000, 'harga_dp' => 250000,
            'content' => '<p>x</p>', 'status' => 'active', 'link' => 'link-a',
        ])->assertRedirect(route('admin.program.edit', $b))->assertSessionHasErrors('link');

        $this->assertSame('link-b', $b->fresh()->link);
    }

    public function test_s11_link_kosong_boleh_untuk_banyak_program(): void
    {
        $this->simpanProgram(['title' => 'Program Tanpa Link 1'])->assertRedirect(route('admin.program.index'));
        $this->simpanProgram(['title' => 'Program Tanpa Link 2'])->assertRedirect(route('admin.program.index'));

        $this->assertSame(2, Program::count());
    }

    public function test_s11_judul_sama_dengan_program_terhapus_tidak_error_dan_slug_diberi_akhiran(): void
    {
        $lama = $this->program(['title' => 'Pelatihan K3 Umum']);
        $this->assertSame('pelatihan-k3-umum', $lama->slug);

        // Hapus lewat admin (soft delete): baris tetap ada dan slug-nya masih menempati kolom unique.
        $this->actingAs($this->admin)->delete(route('admin.program.destroy', $lama))->assertRedirect();
        $this->assertSoftDeleted('programs', ['id' => $lama->id]);

        $this->simpanProgram(['title' => 'Pelatihan K3 Umum'])->assertRedirect(route('admin.program.index'));

        $baru = Program::firstWhere('title', 'Pelatihan K3 Umum');
        $this->assertNotNull($baru);
        $this->assertSame('pelatihan-k3-umum-2', $baru->slug);
    }

    // ------------------------------------------------------------------
    // S11: kategori
    // ------------------------------------------------------------------

    private function simpanKategori(string $nama, array $tambahan = [])
    {
        return $this->actingAs($this->admin)->from(route('admin.categories.create'))
            ->post(route('admin.categories.store'), ['name' => $nama] + $tambahan);
    }

    public function test_s11_nama_kategori_kembar_tidak_error_dan_slug_diberi_akhiran(): void
    {
        $this->simpanKategori('Webinar Khusus')->assertRedirect(route('admin.categories.index'));
        $this->simpanKategori('Webinar Khusus')->assertRedirect(route('admin.categories.index'));
        $this->simpanKategori('Webinar Khusus')->assertRedirect(route('admin.categories.index'));

        $this->assertSame(
            ['webinar-khusus', 'webinar-khusus-2', 'webinar-khusus-3'],
            Category::where('name', 'Webinar Khusus')->orderBy('id')->pluck('slug')->all(),
        );
    }

    public function test_s11_nama_berbeda_yang_menghasilkan_slug_sama_tidak_error(): void
    {
        $this->simpanKategori('K3 Umum')->assertRedirect(route('admin.categories.index'));
        $this->simpanKategori('K3-Umum!')->assertRedirect(route('admin.categories.index'));

        $this->assertSame(['k3-umum', 'k3-umum-2'], Category::where('slug', 'like', 'k3-umum%')->orderBy('id')->pluck('slug')->all());
    }

    public function test_s11_nama_kategori_tanpa_huruf_atau_angka_tetap_punya_slug(): void
    {
        $this->simpanKategori('!!!')->assertRedirect(route('admin.categories.index'));
        $this->simpanKategori('???')->assertRedirect(route('admin.categories.index'));

        $this->assertSame(['kategori', 'kategori-2'], Category::where('slug', 'like', 'kategori%')->orderBy('id')->pluck('slug')->all());
    }

    public function test_s11_ubah_kategori_dengan_nama_sama_tidak_mengubah_slug_bersufiks(): void
    {
        Category::create(['name' => 'Webinar Khusus', 'slug' => 'webinar-khusus']);
        $kedua = Category::create(['name' => 'Webinar Khusus', 'slug' => 'webinar-khusus-2']);

        $this->actingAs($this->admin)->put(route('admin.categories.update', $kedua), [
            'name' => 'Webinar Khusus', 'meta_title' => 'Judul SEO',
        ])->assertRedirect(route('admin.categories.index'));

        $kedua->refresh();
        $this->assertSame('webinar-khusus-2', $kedua->slug);
        $this->assertSame('Judul SEO', $kedua->meta_title);
    }

    public function test_s11_ubah_nama_kategori_ke_nama_yang_bentrok_diberi_akhiran(): void
    {
        Category::create(['name' => 'Seminar', 'slug' => 'seminar']);
        $lain = Category::create(['name' => 'Lain', 'slug' => 'lain']);

        $this->actingAs($this->admin)->put(route('admin.categories.update', $lain), ['name' => 'Seminar'])
            ->assertRedirect(route('admin.categories.index'));

        $this->assertSame('seminar-2', $lain->fresh()->slug);
    }

    public function test_s11_ubah_nama_kategori_menjadi_slug_baru_tanpa_bentrok(): void
    {
        $kategori = Category::create(['name' => 'Lama', 'slug' => 'lama']);

        $this->actingAs($this->admin)->put(route('admin.categories.update', $kategori), ['name' => 'Nama Baru'])
            ->assertRedirect(route('admin.categories.index'));

        $this->assertSame('nama-baru', $kategori->fresh()->slug);
    }

    // ------------------------------------------------------------------
    // R15: hierarki kategori dua level
    // ------------------------------------------------------------------

    private function pohon(): array
    {
        $induk = Category::create(['name' => 'Induk A', 'slug' => 'induk-a']);
        $anak = Category::create(['name' => 'Anak A1', 'slug' => 'anak-a1', 'parent_id' => $induk->id]);
        $lain = Category::create(['name' => 'Induk B', 'slug' => 'induk-b']);

        return [$induk, $anak, $lain];
    }

    public function test_r15_induk_yang_punya_anak_tidak_boleh_dipindah_ke_bawah_kategori_lain(): void
    {
        [$induk, $anak, $lain] = $this->pohon();

        $this->actingAs($this->admin)->from(route('admin.categories.edit', $induk))
            ->put(route('admin.categories.update', $induk), ['name' => 'Induk A', 'parent_id' => $lain->id])
            ->assertRedirect(route('admin.categories.edit', $induk))
            ->assertSessionHasErrors('parent_id');

        $this->assertNull($induk->fresh()->parent_id);
        $this->assertSame($induk->id, $anak->fresh()->parent_id);
    }

    public function test_r15_parent_id_hanya_boleh_kategori_level_atas_saat_tambah(): void
    {
        [, $anak] = $this->pohon();

        $this->simpanKategori('Cucu', ['parent_id' => $anak->id])
            ->assertRedirect(route('admin.categories.create'))
            ->assertSessionHasErrors('parent_id');

        $this->assertFalse(Category::where('name', 'Cucu')->exists());
    }

    public function test_r15_parent_id_hanya_boleh_kategori_level_atas_saat_ubah(): void
    {
        [, $anak, $lain] = $this->pohon();

        $this->actingAs($this->admin)->from(route('admin.categories.edit', $lain))
            ->put(route('admin.categories.update', $lain), ['name' => 'Induk B', 'parent_id' => $anak->id])
            ->assertRedirect(route('admin.categories.edit', $lain))
            ->assertSessionHasErrors('parent_id');

        $this->assertNull($lain->fresh()->parent_id);
    }

    public function test_r15_kategori_tanpa_anak_boleh_dipindah_ke_bawah_induk(): void
    {
        [$induk, , $lain] = $this->pohon();

        $this->actingAs($this->admin)->put(route('admin.categories.update', $lain), ['name' => 'Induk B', 'parent_id' => $induk->id])
            ->assertRedirect(route('admin.categories.index'))->assertSessionHasNoErrors();

        $this->assertSame($induk->id, $lain->fresh()->parent_id);
    }

    public function test_r15_tambah_sub_kategori_di_bawah_induk_tetap_berhasil(): void
    {
        [$induk] = $this->pohon();

        $this->simpanKategori('Anak A2', ['parent_id' => $induk->id])->assertRedirect(route('admin.categories.index'));

        $this->assertSame($induk->id, Category::firstWhere('name', 'Anak A2')->parent_id);
    }

    public function test_r15_induk_yang_punya_anak_tetap_bisa_diubah_nama_tanpa_parent(): void
    {
        [$induk, $anak] = $this->pohon();

        $this->actingAs($this->admin)->put(route('admin.categories.update', $induk), ['name' => 'Induk A Baru'])
            ->assertRedirect(route('admin.categories.index'))->assertSessionHasNoErrors();

        $this->assertSame('Induk A Baru', $induk->fresh()->name);
        $this->assertSame($induk->id, $anak->fresh()->parent_id);
    }

    public function test_r15_kategori_tidak_boleh_menjadi_parent_dirinya_sendiri(): void
    {
        [, , $lain] = $this->pohon();

        $this->actingAs($this->admin)->from(route('admin.categories.edit', $lain))
            ->put(route('admin.categories.update', $lain), ['name' => 'Induk B', 'parent_id' => $lain->id])
            ->assertSessionHasErrors('parent_id');

        $this->assertNull($lain->fresh()->parent_id);
    }
}
