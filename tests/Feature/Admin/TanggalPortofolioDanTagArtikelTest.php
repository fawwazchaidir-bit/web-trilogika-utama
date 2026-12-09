<?php

namespace Tests\Feature\Admin;

use App\Models\Article;
use App\Models\Portofolio;
use App\Models\Tag;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\SiapkanFormAdmin;
use Tests\TestCase;

/**
 * R11: portofolio tanpa tanggal tersimpan dengan created_at NULL (tampil paling bawah, tanggal publik
 * berubah tiap hari). R12: tag artikel tersinkron sebelum validasi, tidak bisa dikosongkan, dan tag
 * kosong/berspasi ikut tersimpan.
 */
class TanggalPortofolioDanTagArtikelTest extends TestCase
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
        Carbon::setTestNow();
        $this->bersihkanFormAdmin();
        parent::tearDown();
    }

    private function gambar(): UploadedFile
    {
        return UploadedFile::fake()->image('cover.jpg', 120, 120);
    }

    private function namaTag(Article $artikel): array
    {
        return $artikel->tags()->orderBy('name')->pluck('name')->all();
    }

    // ------------------------------------------------------------------
    // R11: tanggal portofolio
    // ------------------------------------------------------------------

    public function test_r11_tambah_portofolio_tanpa_tanggal_memakai_waktu_sekarang(): void
    {
        Carbon::setTestNow('2026-12-07 10:00:00');

        $this->actingAs($this->admin)->post(route('admin.portofolio.store'), [
            'title' => 'Proyek Tanpa Tanggal',
            'content' => '<p>Isi</p>',
            'image' => $this->gambar(),
            'created_at' => '',
        ])->assertRedirect(route('admin.portofolio.index'));

        $porto = Portofolio::firstWhere('title', 'Proyek Tanpa Tanggal');
        $this->assertNotNull($porto->created_at);
        $this->assertSame('2026-12-07 10:00:00', $porto->created_at->format('Y-m-d H:i:s'));
    }

    public function test_r11_tambah_portofolio_tanpa_field_tanggal_juga_memakai_waktu_sekarang(): void
    {
        Carbon::setTestNow('2026-12-07 10:00:00');

        $this->actingAs($this->admin)->post(route('admin.portofolio.store'), [
            'title' => 'Proyek Tanpa Field',
            'content' => '<p>Isi</p>',
            'image' => $this->gambar(),
        ])->assertRedirect(route('admin.portofolio.index'));

        $this->assertSame('2026-12-07', Portofolio::firstWhere('title', 'Proyek Tanpa Field')->created_at->toDateString());
    }

    public function test_r11_tambah_portofolio_dengan_tanggal_memakai_tanggal_itu(): void
    {
        $this->actingAs($this->admin)->post(route('admin.portofolio.store'), [
            'title' => 'Proyek Lama',
            'content' => '<p>Isi</p>',
            'image' => $this->gambar(),
            'created_at' => '2025-03-04T08:30',
        ])->assertRedirect(route('admin.portofolio.index'));

        $this->assertSame('2025-03-04 08:30:00', Portofolio::firstWhere('title', 'Proyek Lama')->created_at->format('Y-m-d H:i:s'));
    }

    public function test_r11_tanggal_portofolio_yang_bukan_tanggal_ditolak_bukan_error_500(): void
    {
        $this->actingAs($this->admin)->from(route('admin.portofolio.create'))->post(route('admin.portofolio.store'), [
            'title' => 'Proyek',
            'content' => '<p>Isi</p>',
            'image' => $this->gambar(),
            'created_at' => 'kemarin sore',
        ])->assertRedirect(route('admin.portofolio.create'))->assertSessionHasErrors('created_at');

        $this->assertSame(0, Portofolio::count());
    }

    public function test_r11_ubah_portofolio_dengan_tanggal_dikosongkan_mempertahankan_tanggal_lama(): void
    {
        $porto = Portofolio::create([
            'title' => 'Proyek', 'content' => '<p>Isi</p>', 'image' => 'p.jpg', 'created_at' => '2025-01-02 03:04:05',
        ]);

        $this->actingAs($this->admin)->put(route('admin.portofolio.update', $porto), [
            'title' => 'Proyek Diubah',
            'content' => '<p>Isi baru</p>',
            'created_at' => '',
        ])->assertRedirect(route('admin.portofolio.index'));

        $porto->refresh();
        $this->assertSame('Proyek Diubah', $porto->title);
        $this->assertSame('2025-01-02 03:04:05', $porto->created_at->format('Y-m-d H:i:s'));
    }

    public function test_r11_ubah_portofolio_lama_bertanggal_null_tanpa_input_terisi_waktu_sekarang(): void
    {
        Carbon::setTestNow('2026-12-07 10:00:00');
        $porto = Portofolio::create(['title' => 'Proyek', 'content' => '<p>Isi</p>', 'image' => 'p.jpg']);
        DB::table('portofolios')->where('id', $porto->id)->update(['created_at' => null]);

        $this->actingAs($this->admin)->put(route('admin.portofolio.update', $porto), [
            'title' => 'Proyek',
            'content' => '<p>Isi</p>',
        ])->assertRedirect(route('admin.portofolio.index'));

        $this->assertSame('2026-12-07', $porto->fresh()->created_at->toDateString());
    }

    public function test_r11_ubah_portofolio_dengan_tanggal_baru_memakai_tanggal_baru(): void
    {
        $porto = Portofolio::create([
            'title' => 'Proyek', 'content' => '<p>Isi</p>', 'image' => 'p.jpg', 'created_at' => '2025-01-02 03:04:05',
        ]);

        $this->actingAs($this->admin)->put(route('admin.portofolio.update', $porto), [
            'title' => 'Proyek',
            'content' => '<p>Isi</p>',
            'created_at' => '2024-06-07T12:00',
        ])->assertRedirect(route('admin.portofolio.index'));

        $this->assertSame('2024-06-07 12:00:00', $porto->fresh()->created_at->format('Y-m-d H:i:s'));
    }

    // ------------------------------------------------------------------
    // R12: tag artikel
    // ------------------------------------------------------------------

    public function test_r12_tambah_artikel_tag_dipotong_spasi_dan_entri_kosong_dibuang(): void
    {
        $this->actingAs($this->admin)->post(route('admin.article.store'), [
            'title' => 'Artikel Tag',
            'content' => '<p>Isi</p>',
            'image' => $this->gambar(),
            'tags' => '  laravel , , php ,laravel,   ,',
        ])->assertRedirect(route('admin.article.index'));

        $artikel = Article::firstWhere('title', 'Artikel Tag');
        $this->assertSame(['laravel', 'php'], $this->namaTag($artikel));
        $this->assertSame(['laravel', 'php'], Tag::orderBy('name')->pluck('name')->all());
        $this->assertFalse(Tag::where('name', '')->exists());
    }

    public function test_r12_tambah_artikel_tanpa_tag_tidak_membuat_tag(): void
    {
        $this->actingAs($this->admin)->post(route('admin.article.store'), [
            'title' => 'Artikel Tanpa Tag',
            'content' => '<p>Isi</p>',
            'image' => $this->gambar(),
            'tags' => ' , ',
        ])->assertRedirect(route('admin.article.index'));

        $this->assertSame(0, Tag::count());
    }

    public function test_r12_ubah_artikel_dengan_validasi_gagal_tidak_mengubah_tag(): void
    {
        $artikel = Article::create(['title' => 'Artikel', 'content' => '<p>Isi</p>', 'image' => 'a.jpg']);
        $artikel->tags()->sync([Tag::create(['name' => 'lama-1'])->id, Tag::create(['name' => 'lama-2'])->id]);

        $this->actingAs($this->admin)->from(route('admin.article.edit', $artikel))
            ->put(route('admin.article.update', $artikel), [
                'title' => '', // wajib: validasi gagal
                'content' => '<p>Isi</p>',
                'created_at' => '2026-01-01 00:00:00',
                'tags' => 'baru-1, baru-2',
            ])
            ->assertRedirect(route('admin.article.edit', $artikel))
            ->assertSessionHasErrors('title');

        // Sebelumnya tag sudah tersinkron ke "baru-*" walau simpan ditolak.
        $this->assertSame(['lama-1', 'lama-2'], $this->namaTag($artikel));
        $this->assertFalse(Tag::where('name', 'baru-1')->exists());
    }

    public function test_r12_ubah_artikel_dengan_tag_dikosongkan_melepas_semua_tag(): void
    {
        $artikel = Article::create(['title' => 'Artikel', 'content' => '<p>Isi</p>', 'image' => 'a.jpg']);
        $artikel->tags()->sync([Tag::create(['name' => 'lama-1'])->id, Tag::create(['name' => 'lama-2'])->id]);

        $this->actingAs($this->admin)->put(route('admin.article.update', $artikel), [
            'title' => 'Artikel',
            'content' => '<p>Isi</p>',
            'created_at' => '2026-01-01 00:00:00',
            'tags' => '',
        ])->assertRedirect(route('admin.article.index'));

        $this->assertSame([], $this->namaTag($artikel));
    }

    public function test_r12_ubah_artikel_tag_diganti_dipotong_dan_tanpa_entri_kosong(): void
    {
        $artikel = Article::create(['title' => 'Artikel', 'content' => '<p>Isi</p>', 'image' => 'a.jpg']);
        $artikel->tags()->sync([Tag::create(['name' => 'lama'])->id]);

        $this->actingAs($this->admin)->put(route('admin.article.update', $artikel), [
            'title' => 'Artikel',
            'content' => '<p>Isi</p>',
            'created_at' => '2026-01-01 00:00:00',
            'tags' => ' baru ,  , lama , baru',
        ])->assertRedirect(route('admin.article.index'));

        $this->assertSame(['baru', 'lama'], $this->namaTag($artikel));
        $this->assertFalse(Tag::where('name', '')->exists());
        $this->assertFalse(Tag::where('name', ' baru ')->exists());
    }

    public function test_r12_tag_yang_terlalu_panjang_ditolak_bukan_error_500(): void
    {
        $this->actingAs($this->admin)->from(route('admin.article.create'))->post(route('admin.article.store'), [
            'title' => 'Artikel',
            'content' => '<p>Isi</p>',
            'image' => $this->gambar(),
            'tags' => 'ok, '.str_repeat('a', 256),
        ])->assertRedirect(route('admin.article.create'))->assertSessionHasErrors('tags');

        $this->assertSame(0, Article::count());
        $this->assertSame(0, Tag::count());
    }
}
