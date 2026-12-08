<?php

namespace Tests\Feature\Admin;

use App\Models\Article;
use App\Models\Category;
use App\Models\Portofolio;
use App\Models\Program;
use App\Models\ProgramSchedule;
use App\Models\Testimonial;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\Support\SiapkanFormAdmin;
use Tests\TestCase;

/**
 * S10: form admin tidak menampilkan pesan error dan mengosongkan isian saat validasi gagal.
 *
 * Skenario pemicu: admin mengunggah sampul 3 MB (batas 2 MB). Form harus kembali dengan pesan error yang
 * terbaca (blok global di layout admin) DAN isian terakhir terisi lagi, termasuk tulisan di editor Quill
 * (hidden content-old), select, radio, checkbox, tanggal, dan tag.
 */
class FormAdminErrorDanIsianLamaTest extends TestCase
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

    private function sampulBesar(): UploadedFile
    {
        return UploadedFile::fake()->image('sampul-besar.jpg')->size(3000);
    }

    /**
     * Kirim form yang pasti gagal validasi lalu ikuti redirect-nya kembali ke halaman form.
     */
    private function kirimGagal(string $halamanForm, string $metode, string $urlSimpan, array $data)
    {
        return $this->actingAs($this->admin)
            ->from($halamanForm)
            ->followingRedirects()
            ->{$metode}($urlSimpan, $data);
    }

    private function kategoriDanProgram(): array
    {
        $induk = Category::create(['name' => 'Induk', 'slug' => 'induk']);
        $anak = Category::create(['name' => 'Anak Satu', 'slug' => 'anak-satu', 'parent_id' => $induk->id]);
        $program = Program::create([
            'title' => 'Program Lama', 'harga' => 1000000, 'harga_dp' => 250000,
            'content' => '<p>Isi lama</p>', 'status' => 'active', 'tipe_pelaksanaan' => 'online',
        ]);

        return [$anak, $program];
    }

    // ------------------------------------------------------------------
    // Blok error global di layout admin
    // ------------------------------------------------------------------

    public function test_s10_layout_admin_menampilkan_daftar_error_validasi(): void
    {
        $this->actingAs($this->admin)
            ->withSession(['errors' => (new \Illuminate\Support\ViewErrorBag)->put('default', new \Illuminate\Support\MessageBag([
                'image' => ['Ukuran gambar maksimal 2 MB.'],
                'title' => ['Judul wajib diisi.'],
            ]))])
            ->get(route('admin.article.create'))
            ->assertOk()
            ->assertSee('id="admin-error-global"', false)
            ->assertSee('Data belum tersimpan')
            ->assertSee('Ukuran gambar maksimal 2 MB.')
            ->assertSee('Judul wajib diisi.');
    }

    public function test_s10_tanpa_error_blok_global_tidak_muncul(): void
    {
        $this->actingAs($this->admin)
            ->get(route('admin.article.create'))
            ->assertOk()
            ->assertDontSee('admin-error-global', false);
    }

    public function test_s10_halaman_yang_sudah_punya_blok_error_sendiri_tidak_menampilkan_dua_kali(): void
    {
        // Form kategori sudah punya daftar error sendiri; blok global tidak boleh menggandakannya.
        $respons = $this->actingAs($this->admin)
            ->from(route('admin.categories.create'))
            ->followingRedirects()
            ->post(route('admin.categories.store'), ['name' => '']);

        $respons->assertOk();
        // Pesan diambil dari validator aplikasi supaya tidak bergantung bahasa (locale 'id' dipasang PR reset password).
        $pesanNama = e(\Illuminate\Support\Facades\Validator::make(['name' => ''], ['name' => 'required'])->errors()->first('name'));
        $this->assertSame(1, substr_count($respons->getContent(), $pesanNama));
        $respons->assertDontSee('admin-error-global', false);
    }

    public function test_s10_kategori_memilih_diri_sendiri_sebagai_induk_mempertahankan_isian(): void
    {
        $kategori = Category::create(['name' => 'Kategori Lama', 'slug' => 'kategori-lama']);

        $this->actingAs($this->admin)
            ->from(route('admin.categories.edit', $kategori->id))
            ->put(route('admin.categories.update', $kategori->id), ['name' => 'Nama Baru Diketik', 'parent_id' => $kategori->id])
            ->assertRedirect(route('admin.categories.edit', $kategori->id))
            ->assertSessionHasErrors('parent_id')
            ->assertSessionHasInput('name', 'Nama Baru Diketik');
    }

    // ------------------------------------------------------------------
    // Program (tambah dan ubah)
    // ------------------------------------------------------------------

    public function test_s10_tambah_program_gagal_tampil_error_dan_isian_kembali(): void
    {
        [$anak] = $this->kategoriDanProgram();

        $respons = $this->kirimGagal(route('admin.program.create'), 'post', route('admin.program.store'), [
            'title' => 'Pelatihan Panjang',
            'status' => 'inactive',
            'tipe_pelaksanaan' => 'hybrid',
            'category_id' => $anak->id,
            'start_date' => '2026-12-20',
            'end_date' => '2026-12-31',
            'harga' => '1500000',
            'harga_dp' => '500000',
            'link' => 'pelatihan-panjang',
            'meta_pixel_id' => '1234567890',
            'content' => '<p>Tulisan <strong>panjang</strong> yang tidak boleh hilang</p>',
            'content_images' => ['program-content/abc.jpg', '../../etc/passwd', 'lain/xyz.jpg'],
            'image' => $this->sampulBesar(),
        ]);

        $respons->assertOk()
            ->assertSee('id="admin-error-global"', false)
            ->assertSee('Ukuran gambar maksimal 2 MB')
            ->assertSee('value="Pelatihan Panjang"', false)
            ->assertSee('value="1500000"', false)
            ->assertSee('value="500000"', false)
            ->assertSee('value="pelatihan-panjang"', false)
            ->assertSee('value="1234567890"', false)
            ->assertSee('value="2026-12-20"', false)
            ->assertSee('value="2026-12-31"', false)
            ->assertSee('value="hybrid" selected', false)
            ->assertSee('value="'.$anak->id.'" selected', false)
            ->assertSee('value="inactive" checked', false)
            ->assertDontSee('value="active" checked', false)
            // Editor Quill: isi lama masuk lewat hidden content-old (ter-escape sebagai atribut).
            ->assertSee('id="content-old" value="&lt;p&gt;Tulisan &lt;strong&gt;panjang&lt;/strong&gt; yang tidak boleh hilang&lt;/p&gt;"', false)
            // Gambar konten yang sudah terunggah dipulihkan, path asing/traversal dibuang.
            ->assertSee('program-content\/abc.jpg', false)
            ->assertDontSee('etc\/passwd', false)
            ->assertDontSee('lain\/xyz.jpg', false);
    }

    public function test_s10_tambah_program_tanpa_error_memakai_nilai_bawaan(): void
    {
        $this->actingAs($this->admin)
            ->get(route('admin.program.create'))
            ->assertOk()
            ->assertSee('value="active" checked', false)
            ->assertSee('value="online" selected', false)
            ->assertSee('id="content-old" value=""', false);
    }

    public function test_s10_ubah_program_gagal_tampil_error_dan_isian_baru_bukan_data_lama(): void
    {
        [$anak, $program] = $this->kategoriDanProgram();

        $respons = $this->kirimGagal(route('admin.program.edit', $program), 'put', route('admin.program.update', $program), [
            'title' => 'Judul Hasil Ketikan',
            'status' => 'inactive',
            'tipe_pelaksanaan' => 'offline',
            'category_id' => $anak->id,
            'harga' => '2000000',
            'harga_dp' => '600000',
            'link' => 'link-ketikan',
            'content' => '<p>Ketikan baru yang belum tersimpan</p>',
            'image' => $this->sampulBesar(),
        ]);

        $respons->assertOk()
            ->assertSee('id="admin-error-global"', false)
            ->assertSee('Ukuran gambar maksimal 2 MB')
            ->assertSee('value="Judul Hasil Ketikan"', false)
            ->assertDontSee('value="Program Lama"', false)
            ->assertSee('value="2000000"', false)
            ->assertSee('value="link-ketikan"', false)
            ->assertSee('value="offline" selected', false)
            ->assertSee('id="content-old" value="&lt;p&gt;Ketikan baru yang belum tersimpan&lt;/p&gt;"', false);

        // Data di database tidak berubah oleh simpan yang gagal.
        $this->assertSame('Program Lama', $program->fresh()->title);
    }

    public function test_s10_ubah_program_tanpa_error_menampilkan_data_tersimpan(): void
    {
        [, $program] = $this->kategoriDanProgram();

        $this->actingAs($this->admin)
            ->get(route('admin.program.edit', $program))
            ->assertOk()
            ->assertSee('value="Program Lama"', false)
            ->assertSee('id="content-old" value="&lt;p&gt;Isi lama&lt;/p&gt;"', false);
    }

    public function test_s10_isian_html_lama_dibersihkan_sehingga_tidak_ada_xss_di_editor(): void
    {
        $jahat = '<p>Aman</p><img src="x" onerror="alert(1)"><script>alert(2)</script><iframe src="https://evil.test"></iframe>';

        foreach ([
            [route('admin.program.create'), 'post', route('admin.program.store'), ['title' => 'T', 'harga' => 1, 'harga_dp' => 0, 'status' => 'active']],
            [route('admin.article.create'), 'post', route('admin.article.store'), ['title' => 'T']],
        ] as [$form, $metode, $simpan, $data]) {
            $html = $this->kirimGagal($form, $metode, $simpan, $data + ['content' => $jahat, 'image' => $this->sampulBesar()])
                ->assertOk()
                ->getContent();

            // Nilai hidden content-old: tag aman tetap ada (ter-escape), elemen berbahaya sudah dibuang.
            $this->assertMatchesRegularExpression('/id="content-old" value="([^"]*)"/', $html);
            preg_match('/id="content-old" value="([^"]*)"/', $html, $cocok);
            $nilai = html_entity_decode($cocok[1]);
            $this->assertStringContainsString('<p>Aman</p>', $nilai);
            $this->assertStringNotContainsString('onerror', $nilai);
            $this->assertStringNotContainsString('<script', $nilai);
            $this->assertStringNotContainsString('<iframe', $nilai);
            // Dan tidak ada HTML mentah dari isian yang lolos ke halaman.
            $this->assertStringNotContainsString('<script>alert(2)</script>', $html);
            $this->assertStringNotContainsString('onerror="alert(1)"', $html);
        }
    }

    // ------------------------------------------------------------------
    // Artikel
    // ------------------------------------------------------------------

    public function test_s10_tambah_artikel_gagal_tampil_error_isian_dan_tag_kembali(): void
    {
        $respons = $this->kirimGagal(route('admin.article.create'), 'post', route('admin.article.store'), [
            'title' => 'Artikel Panjang',
            'content' => '<p>Isi artikel yang panjang sekali</p>',
            'tags' => 'laravel, php',
            'meta_title' => 'Judul SEO',
            'image' => $this->sampulBesar(),
        ]);

        $respons->assertOk()
            ->assertSee('id="admin-error-global"', false)
            ->assertSee('Ukuran gambar maksimal 2 MB')
            ->assertSee('value="Artikel Panjang"', false)
            ->assertSee('id="content-old" value="&lt;p&gt;Isi artikel yang panjang sekali&lt;/p&gt;"', false)
            ->assertSee('>laravel, php</textarea>', false)
            ->assertSee('value="Judul SEO"', false);

        $this->assertSame(0, Article::count());
    }

    public function test_s10_ubah_artikel_gagal_tampil_error_dan_isian_baru(): void
    {
        $artikel = Article::create(['title' => 'Artikel Lama', 'content' => '<p>Lama</p>', 'image' => 'a.jpg']);

        $respons = $this->kirimGagal(route('admin.article.edit', $artikel), 'put', route('admin.article.update', $artikel), [
            'title' => 'Judul Artikel Ketikan',
            'content' => '<p>Ketikan baru artikel</p>',
            'created_at' => '2026-12-01T10:30',
            'tags' => 'tag-satu, tag-dua',
            'image' => $this->sampulBesar(),
        ]);

        $respons->assertOk()
            ->assertSee('id="admin-error-global"', false)
            ->assertSee('Ukuran gambar maksimal 2 MB')
            ->assertSee('value="Judul Artikel Ketikan"', false)
            ->assertSee('value="2026-12-01T10:30"', false)
            ->assertSee('id="content-old" value="&lt;p&gt;Ketikan baru artikel&lt;/p&gt;"', false)
            ->assertSee('>tag-satu, tag-dua</textarea>', false);
    }

    public function test_s10_ubah_artikel_tanpa_error_menampilkan_data_tersimpan(): void
    {
        $artikel = Article::create(['title' => 'Artikel Lama', 'content' => '<p>Lama</p>', 'image' => 'a.jpg']);

        $this->actingAs($this->admin)
            ->get(route('admin.article.edit', $artikel))
            ->assertOk()
            ->assertSee('value="Artikel Lama"', false)
            ->assertSee('id="content-old" value="&lt;p&gt;Lama&lt;/p&gt;"', false);
    }

    // ------------------------------------------------------------------
    // Portofolio
    // ------------------------------------------------------------------

    public function test_s10_tambah_portofolio_gagal_tampil_error_dan_isian_kembali(): void
    {
        $respons = $this->kirimGagal(route('admin.portofolio.create'), 'post', route('admin.portofolio.store'), [
            'title' => 'Portofolio Panjang',
            'content' => '<p>Deskripsi portofolio <em>panjang</em></p>',
            'created_at' => '2026-11-15T08:00',
            'image' => $this->sampulBesar(),
        ]);

        $respons->assertOk()
            ->assertSee('id="admin-error-global"', false)
            ->assertSee('Ukuran gambar maksimal 2 MB')
            ->assertSee('value="Portofolio Panjang"', false)
            ->assertSee('value="2026-11-15T08:00"', false)
            // Summernote: isi lama di dalam textarea, ter-escape.
            ->assertSee('&lt;p&gt;Deskripsi portofolio &lt;em&gt;panjang&lt;/em&gt;&lt;/p&gt;</textarea>', false);

        $this->assertSame(0, Portofolio::count());
    }

    public function test_s10_ubah_portofolio_gagal_tampil_error_dan_isian_baru(): void
    {
        $portofolio = Portofolio::create(['title' => 'Porto Lama', 'content' => '<p>Lama</p>', 'image' => 'p.jpg']);

        $respons = $this->kirimGagal(route('admin.portofolio.edit', $portofolio), 'put', route('admin.portofolio.update', $portofolio), [
            'title' => 'Porto Ketikan',
            'content' => '<p>Ketikan baru porto</p>',
            'created_at' => '2026-10-10T09:15',
            'image' => $this->sampulBesar(),
        ]);

        $respons->assertOk()
            ->assertSee('id="admin-error-global"', false)
            ->assertSee('Ukuran gambar maksimal 2 MB')
            ->assertSee('value="Porto Ketikan"', false)
            ->assertSee('value="2026-10-10T09:15"', false)
            ->assertSee('&lt;p&gt;Ketikan baru porto&lt;/p&gt;</textarea>', false);
    }

    public function test_s10_ubah_portofolio_tanpa_error_menampilkan_data_tersimpan(): void
    {
        $portofolio = Portofolio::create(['title' => 'Porto Lama', 'content' => '<p>Lama</p>', 'image' => 'p.jpg']);

        $this->actingAs($this->admin)
            ->get(route('admin.portofolio.edit', $portofolio))
            ->assertOk()
            ->assertSee('value="Porto Lama"', false)
            ->assertSee('&lt;p&gt;Lama&lt;/p&gt;</textarea>', false);
    }

    // ------------------------------------------------------------------
    // Jadwal program
    // ------------------------------------------------------------------

    public function test_s10_tambah_jadwal_gagal_tampil_error_dan_isian_kembali(): void
    {
        [, $program] = $this->kategoriDanProgram();

        $respons = $this->kirimGagal(route('admin.program.schedules.create', $program), 'post', route('admin.program.schedules.store', $program), [
            'start_time' => '2026-12-20T09:00',
            'end_time' => '2026-12-19T09:00', // sebelum mulai: gagal
            'quota' => 25,
            'status' => 'draft',
            'notes' => 'Bawa laptop sendiri',
        ]);

        $respons->assertOk()
            ->assertSee('id="admin-error-global"', false)
            ->assertSee('value="2026-12-20T09:00"', false)
            ->assertSee('value="2026-12-19T09:00"', false)
            ->assertSee('value="25"', false)
            ->assertSee('value="draft" selected', false)
            ->assertDontSee('value="open" selected', false)
            ->assertSee('>Bawa laptop sendiri</textarea>', false);

        $this->assertSame(0, ProgramSchedule::count());
    }

    public function test_s10_tambah_jadwal_tanpa_error_memakai_nilai_bawaan(): void
    {
        [, $program] = $this->kategoriDanProgram();

        $this->actingAs($this->admin)
            ->get(route('admin.program.schedules.create', $program))
            ->assertOk()
            ->assertSee('value="1"', false)
            ->assertSee('value="open" selected', false);
    }

    public function test_s10_ubah_jadwal_gagal_tampil_error_dan_isian_baru(): void
    {
        [, $program] = $this->kategoriDanProgram();
        $jadwal = ProgramSchedule::create([
            'program_id' => $program->id, 'start_time' => '2026-12-01 09:00:00',
            'end_time' => '2026-12-02 09:00:00', 'quota' => 10, 'status' => 'open',
        ]);

        $respons = $this->kirimGagal(route('admin.program.schedules.edit', $jadwal), 'patch', route('admin.program.schedules.update', $jadwal), [
            'start_time' => '2026-12-20T09:00',
            'end_time' => '2026-12-19T09:00',
            'quota' => 40,
            'status' => 'closed',
            'notes' => 'Catatan ketikan',
        ]);

        $respons->assertOk()
            ->assertSee('id="admin-error-global"', false)
            ->assertSee('value="2026-12-20T09:00"', false)
            ->assertSee('value="40"', false)
            ->assertSee('value="closed" selected', false)
            ->assertSee('>Catatan ketikan</textarea>', false);
    }

    public function test_s10_ubah_jadwal_tanpa_error_menampilkan_data_tersimpan(): void
    {
        [, $program] = $this->kategoriDanProgram();
        $jadwal = ProgramSchedule::create([
            'program_id' => $program->id, 'start_time' => '2026-12-01 09:00:00',
            'end_time' => '2026-12-02 09:00:00', 'quota' => 10, 'status' => 'done', 'notes' => 'Catatan tersimpan',
        ]);

        $this->actingAs($this->admin)
            ->get(route('admin.program.schedules.edit', $jadwal))
            ->assertOk()
            ->assertSee('value="2026-12-01T09:00"', false)
            ->assertSee('value="10"', false)
            ->assertSee('value="done" selected', false)
            ->assertSee('>Catatan tersimpan</textarea>', false);
    }

    // ------------------------------------------------------------------
    // Testimoni
    // ------------------------------------------------------------------

    public function test_s10_tambah_testimoni_gagal_tampil_error_isian_dan_checkbox_kembali(): void
    {
        $respons = $this->kirimGagal(route('admin.testimonial.create'), 'post', route('admin.testimonial.store'), [
            'name' => 'Budi Alumni',
            'position' => 'Analis',
            'company' => 'PT Maju',
            'youtube_url' => 'bukan-url',  // gagal
            'rating' => 4,
            'testimonial' => 'Pelatihannya sangat bermanfaat sekali',
            'is_highlight' => '1',
            // is_active tidak dikirim = admin mencentang-lepas "Aktifkan"
        ]);

        $respons->assertOk()
            ->assertSee('id="admin-error-global"', false)
            ->assertSee('value="Budi Alumni"', false)
            ->assertSee('value="Analis"', false)
            ->assertSee('value="PT Maju"', false)
            ->assertSee('value="bukan-url"', false)
            ->assertSee('<option value="4" selected>', false)
            ->assertSee('>Pelatihannya sangat bermanfaat sekali</textarea>', false);

        $html = $respons->getContent();
        // Aktifkan tidak dicentang lagi (bukan kembali ke bawaan "checked"); highlight dicentang.
        $this->assertDoesNotMatchRegularExpression('/name="is_active"[^>]*checked/', $html);
        $this->assertMatchesRegularExpression('/id="is_highlight"\s*checked/', $html);

        $this->assertSame(0, Testimonial::count());
    }

    public function test_s10_tambah_testimoni_tanpa_error_aktif_tercentang_bawaan(): void
    {
        $html = $this->actingAs($this->admin)
            ->get(route('admin.testimonial.create'))
            ->assertOk()
            ->getContent();

        $this->assertMatchesRegularExpression('/name="is_active"[^>]*checked/', $html);
    }

    public function test_s10_ubah_testimoni_checkbox_tak_dicentang_tidak_kembali_ke_data_lama(): void
    {
        $testimoni = Testimonial::create([
            'name' => 'Sari', 'testimonial' => 'Bagus', 'rating' => 5, 'is_active' => true, 'is_highlight' => true,
        ]);

        $html = $this->kirimGagal(route('admin.testimonial.edit', $testimoni), 'put', route('admin.testimonial.update', $testimoni), [
            'name' => 'Sari Ketikan',
            'testimonial' => 'Bagus sekali',
            'rating' => 3,
            'youtube_url' => 'bukan-url',
            // is_active dan is_highlight tidak dikirim: admin melepas centangnya
        ])->assertOk()->getContent();

        $this->assertStringContainsString('value="Sari Ketikan"', $html);
        $this->assertDoesNotMatchRegularExpression('/name="is_active"\s*checked/', $html);
        $this->assertDoesNotMatchRegularExpression('/id="is_highlight"\s*checked/', $html);
    }
}
