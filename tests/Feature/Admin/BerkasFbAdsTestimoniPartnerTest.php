<?php

namespace Tests\Feature\Admin;

use App\Models\FbAds;
use App\Models\Partner;
use App\Models\Testimonial;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\Support\SiapkanFormAdmin;
use Tests\TestCase;

/**
 * R13: thumbnail FB Ads di admin rusak (path storage/fbadds, padahal berkas di public/image/fbadds), dan hapus
 * FB Ads/testimoni meninggalkan file. R14: logo partner dan foto testimoni menerima SVG (bisa memuat script).
 */
class BerkasFbAdsTestimoniPartnerTest extends TestCase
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

    private function iklan(string $image = 'iklan.jpg'): FbAds
    {
        return FbAds::create([
            'title' => 'Iklan Uji', 'price' => 100000, 'image' => $image,
            'pixels' => '1234567890', 'link' => 'iklan-uji-'.bin2hex(random_bytes(3)),
        ]);
    }

    private function testimoni(?string $photo = null): Testimonial
    {
        return Testimonial::create([
            'name' => 'Sari', 'testimonial' => 'Bagus sekali', 'rating' => 5, 'photo' => $photo,
        ]);
    }

    private function svg(string $nama = 'logo.svg'): UploadedFile
    {
        return UploadedFile::fake()->create($nama, 5, 'image/svg+xml');
    }

    // ------------------------------------------------------------------
    // R13: FB Ads
    // ------------------------------------------------------------------

    public function test_r13_thumbnail_fb_ads_di_admin_memakai_path_image_fbadds(): void
    {
        $this->iklan('20261207_gambar.jpg');

        $this->app->forgetInstance('datatables.request');
        $this->app->forgetInstance('datatables');

        $respons = $this->actingAs($this->admin)
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'])
            ->get(route('admin.fbAds.index'))
            ->assertOk();

        $gambar = $respons->json('data.0.image');
        $this->assertStringContainsString('/image/fbadds/20261207_gambar.jpg', $gambar);
        $this->assertStringNotContainsString('storage/fbadds', $gambar);
    }

    public function test_r13_hapus_fb_ads_menghapus_file_gambar(): void
    {
        $iklan = $this->iklan('hapus-aku.jpg');
        $berkas = $this->publicDir.'/image/fbadds/hapus-aku.jpg';
        File::put($berkas, 'isi-gambar');

        $this->actingAs($this->admin)->delete(route('admin.fbAds.destroy', $iklan))
            ->assertOk()
            ->assertJson(['status' => 'success']);

        $this->assertDatabaseMissing('fb_ads', ['id' => $iklan->id]);
        $this->assertFileDoesNotExist($berkas);
    }

    public function test_r13_hapus_fb_ads_tidak_menyentuh_file_di_luar_folder_fbadds(): void
    {
        $luar = $this->publicDir.'/image/rahasia.txt';
        File::put($luar, 'jangan dihapus');
        $iklan = $this->iklan('../rahasia.txt');

        $this->actingAs($this->admin)->delete(route('admin.fbAds.destroy', $iklan))
            ->assertOk()
            ->assertJson(['status' => 'success']);

        $this->assertDatabaseMissing('fb_ads', ['id' => $iklan->id]);
        $this->assertFileExists($luar);
    }

    public function test_r13_hapus_fb_ads_tanpa_file_atau_gambar_kosong_tetap_berhasil(): void
    {
        foreach (['tidak-ada.jpg', ''] as $image) {
            $iklan = $this->iklan($image);

            $this->actingAs($this->admin)->delete(route('admin.fbAds.destroy', $iklan))
                ->assertOk()
                ->assertJson(['status' => 'success']);

            $this->assertDatabaseMissing('fb_ads', ['id' => $iklan->id]);
        }

        $this->assertDirectoryExists($this->publicDir.'/image/fbadds');
    }

    // ------------------------------------------------------------------
    // R13: testimoni
    // ------------------------------------------------------------------

    public function test_r13_hapus_testimoni_menghapus_foto(): void
    {
        Storage::disk('public')->put('alumni/foto-sari.jpg', 'isi-foto');
        $testimoni = $this->testimoni('alumni/foto-sari.jpg');

        $this->actingAs($this->admin)->delete(route('admin.testimonial.destroy', $testimoni))
            ->assertRedirect(route('admin.testimonial.index'));

        $this->assertDatabaseMissing('testimonials', ['id' => $testimoni->id]);
        Storage::disk('public')->assertMissing('alumni/foto-sari.jpg');
    }

    public function test_r13_hapus_testimoni_tanpa_foto_atau_foto_hilang_tetap_berhasil(): void
    {
        foreach ([null, 'alumni/sudah-hilang.jpg'] as $photo) {
            $testimoni = $this->testimoni($photo);

            $this->actingAs($this->admin)->delete(route('admin.testimonial.destroy', $testimoni))
                ->assertRedirect(route('admin.testimonial.index'));

            $this->assertDatabaseMissing('testimonials', ['id' => $testimoni->id]);
        }
    }

    public function test_r13_hapus_testimoni_dengan_path_janggal_tidak_menghapus_file_lain(): void
    {
        Storage::disk('public')->put('rahasia.txt', 'jangan dihapus');
        Storage::disk('public')->put('program-content/gambar.jpg', 'jangan dihapus juga');

        foreach (['../rahasia.txt', 'alumni/../rahasia.txt', 'program-content/gambar.jpg', '/rahasia.txt'] as $photo) {
            $testimoni = $this->testimoni($photo);

            $this->actingAs($this->admin)->delete(route('admin.testimonial.destroy', $testimoni))
                ->assertRedirect(route('admin.testimonial.index'));

            $this->assertDatabaseMissing('testimonials', ['id' => $testimoni->id]);
        }

        Storage::disk('public')->assertExists('rahasia.txt');
        Storage::disk('public')->assertExists('program-content/gambar.jpg');
    }

    // ------------------------------------------------------------------
    // R14: tanpa SVG
    // ------------------------------------------------------------------

    public function test_r14_tambah_partner_dengan_logo_svg_ditolak(): void
    {
        $this->actingAs($this->admin)->from(route('admin.partner.create'))
            ->post(route('admin.partner.store'), ['title' => 'Mitra', 'content' => 'Isi', 'image' => $this->svg()])
            ->assertRedirect(route('admin.partner.create'))
            ->assertSessionHasErrors('image');

        $this->assertSame(0, Partner::count());
        $this->assertSame([], $this->berkas('partner'));
    }

    public function test_r14_ubah_partner_dengan_logo_svg_ditolak_dan_logo_lama_tetap(): void
    {
        $partner = Partner::create(['title' => 'Mitra', 'content' => 'Isi', 'image' => 'lama.png']);
        File::put($this->publicDir.'/image/partner/lama.png', 'logo-lama');

        $this->actingAs($this->admin)->from(route('admin.partner.edit', $partner))
            ->patch(route('admin.partner.update', $partner), ['title' => 'Mitra', 'content' => 'Isi', 'image' => $this->svg()])
            ->assertRedirect(route('admin.partner.edit', $partner))
            ->assertSessionHasErrors('image');

        $this->assertSame('lama.png', $partner->fresh()->image);
        $this->assertSame(['lama.png'], $this->berkas('partner'));
    }

    public function test_r14_partner_menerima_png_jpg_gif_dan_webp(): void
    {
        foreach (['logo.png', 'logo.jpg', 'logo.gif', 'logo.webp'] as $nama) {
            $this->actingAs($this->admin)
                ->post(route('admin.partner.store'), [
                    'title' => 'Mitra '.$nama, 'content' => 'Isi', 'image' => UploadedFile::fake()->image($nama, 50, 50),
                ])
                ->assertRedirect(route('admin.partner.index'))
                ->assertSessionHasNoErrors();
        }

        $this->assertSame(4, Partner::count());
    }

    public function test_r14_tambah_testimoni_dengan_foto_svg_ditolak(): void
    {
        $this->actingAs($this->admin)->from(route('admin.testimonial.create'))
            ->post(route('admin.testimonial.store'), [
                'name' => 'Sari', 'testimonial' => 'Bagus', 'rating' => 5, 'photo' => $this->svg('foto.svg'),
            ])
            ->assertRedirect(route('admin.testimonial.create'))
            ->assertSessionHasErrors('photo');

        $this->assertSame(0, Testimonial::count());
        $this->assertSame([], Storage::disk('public')->files('alumni'));
    }

    public function test_r14_ubah_testimoni_dengan_foto_svg_ditolak_dan_foto_lama_tetap(): void
    {
        Storage::disk('public')->put('alumni/lama.jpg', 'foto-lama');
        $testimoni = $this->testimoni('alumni/lama.jpg');

        $this->actingAs($this->admin)->from(route('admin.testimonial.edit', $testimoni))
            ->put(route('admin.testimonial.update', $testimoni), [
                'name' => 'Sari', 'testimonial' => 'Bagus', 'rating' => 5, 'photo' => $this->svg('foto.svg'),
            ])
            ->assertRedirect(route('admin.testimonial.edit', $testimoni))
            ->assertSessionHasErrors('photo');

        $this->assertSame('alumni/lama.jpg', $testimoni->fresh()->photo);
        Storage::disk('public')->assertExists('alumni/lama.jpg');
    }

    public function test_r14_testimoni_menerima_webp_dan_pesan_svg_berbahasa_indonesia(): void
    {
        $this->actingAs($this->admin)->post(route('admin.testimonial.store'), [
            'name' => 'Sari', 'testimonial' => 'Bagus', 'rating' => 5,
            'photo' => UploadedFile::fake()->image('foto.webp', 50, 50),
        ])->assertRedirect(route('admin.testimonial.index'))->assertSessionHasNoErrors();

        $testimoni = Testimonial::firstWhere('name', 'Sari');
        Storage::disk('public')->assertExists($testimoni->photo);

        $this->actingAs($this->admin)->from(route('admin.testimonial.create'))
            ->post(route('admin.testimonial.store'), [
                'name' => 'Budi', 'testimonial' => 'Bagus', 'rating' => 5, 'photo' => $this->svg('foto.svg'),
            ]);

        $this->assertStringContainsString('SVG tidak diperbolehkan', session('errors')->first('photo'));
    }
}
