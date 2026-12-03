<?php

namespace Tests\Feature\Security;

use App\Models\Article;
use App\Models\Portofolio;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Review PR #1 (poin 2): edit/hapus artikel & portofolio tanpa gambar lama,
 * serta path gambar lama portofolio yang salah (image/program vs image/portofolio).
 *
 * public_path() diarahkan ke folder sementara supaya test tidak menyentuh
 * file asli di public/image.
 */
class ImageReplacementTest extends TestCase
{
    use RefreshDatabase;

    private string $publicDir;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->publicDir = sys_get_temp_dir().'/trilogika-public-'.bin2hex(random_bytes(4));
        foreach (['article', 'portofolio', 'program'] as $folder) {
            File::makeDirectory($this->publicDir.'/image/'.$folder, 0755, true);
        }
        $this->app->usePublicPath($this->publicDir);

        Role::findOrCreate('admin');
        $this->admin = User::factory()->create();
        $this->admin->assignRole('admin');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->publicDir);

        parent::tearDown();
    }

    private function article(string $image = ''): Article
    {
        return Article::create(['title' => 'Artikel Uji', 'content' => 'Isi', 'image' => $image]);
    }

    private function portofolio(string $image = ''): Portofolio
    {
        return Portofolio::create(['title' => 'Portofolio Uji', 'content' => 'Isi', 'image' => $image]);
    }

    private function simpanFile(string $folder, string $name): string
    {
        $path = $this->publicDir.'/image/'.$folder.'/'.$name;
        File::put($path, 'gambar-lama');

        return $path;
    }

    private function files(string $folder): array
    {
        return array_map('basename', File::files($this->publicDir.'/image/'.$folder));
    }

    // ------------------------------------------------------------------
    // Artikel
    // ------------------------------------------------------------------

    public function test_edit_artikel_tanpa_gambar_lama_tidak_error(): void
    {
        $article = $this->article('');

        $this->actingAs($this->admin)
            ->put(route('admin.article.update', $article), [
                'title' => 'Judul Baru',
                'content' => 'Isi baru',
                'created_at' => '2026-01-01 00:00:00',
                'image' => UploadedFile::fake()->image('baru.jpg'),
            ])
            ->assertRedirect(route('admin.article.index'));

        $article->refresh();
        $this->assertNotSame('', $article->image);
        $this->assertSame([$article->image], $this->files('article'));
    }

    public function test_edit_artikel_menghapus_gambar_lama_yang_ada(): void
    {
        $old = $this->simpanFile('article', 'lama.jpg');
        $article = $this->article('lama.jpg');

        $this->actingAs($this->admin)
            ->put(route('admin.article.update', $article), [
                'title' => 'Judul Baru',
                'content' => 'Isi baru',
                'created_at' => '2026-01-01 00:00:00',
                'image' => UploadedFile::fake()->image('baru.jpg'),
            ])
            ->assertRedirect(route('admin.article.index'));

        $this->assertFileDoesNotExist($old);
        $this->assertCount(1, $this->files('article'));
    }

    public function test_edit_artikel_dengan_nama_gambar_lama_yang_filenya_sudah_hilang(): void
    {
        $article = $this->article('hilang.jpg');

        $this->actingAs($this->admin)
            ->put(route('admin.article.update', $article), [
                'title' => 'Judul Baru',
                'content' => 'Isi baru',
                'created_at' => '2026-01-01 00:00:00',
                'image' => UploadedFile::fake()->image('baru.jpg'),
            ])
            ->assertRedirect(route('admin.article.index'));

        $this->assertCount(1, $this->files('article'));
    }

    public function test_hapus_artikel_tanpa_gambar_tidak_error(): void
    {
        $article = $this->article('');

        $this->actingAs($this->admin)
            ->delete(route('admin.article.destroy', $article))
            ->assertRedirect();

        $this->assertDatabaseMissing('articles', ['id' => $article->id]);
    }

    // ------------------------------------------------------------------
    // Portofolio
    // ------------------------------------------------------------------

    public function test_edit_portofolio_menghapus_gambar_lama_di_folder_portofolio(): void
    {
        $old = $this->simpanFile('portofolio', 'lama.jpg');
        $portofolio = $this->portofolio('lama.jpg');

        $this->actingAs($this->admin)
            ->put(route('admin.portofolio.update', $portofolio), [
                'title' => 'Judul Baru',
                'content' => 'Isi baru',
                'created_at' => '2026-01-01 00:00:00',
                'image' => UploadedFile::fake()->image('baru.jpg'),
            ])
            ->assertRedirect(route('admin.portofolio.index'));

        $this->assertFileDoesNotExist($old);
        $this->assertCount(1, $this->files('portofolio'));
    }

    public function test_edit_portofolio_tidak_menyentuh_file_dengan_nama_sama_di_folder_program(): void
    {
        // Folder program TIDAK boleh ikut dibaca/dihapus oleh portofolio.
        $other = $this->simpanFile('program', 'lama.jpg');
        $portofolio = $this->portofolio('lama.jpg');

        $this->actingAs($this->admin)
            ->put(route('admin.portofolio.update', $portofolio), [
                'title' => 'Judul Baru',
                'content' => 'Isi baru',
                'created_at' => '2026-01-01 00:00:00',
                'image' => UploadedFile::fake()->image('baru.jpg'),
            ])
            ->assertRedirect(route('admin.portofolio.index'));

        $this->assertFileExists($other);
    }

    public function test_edit_portofolio_tanpa_gambar_lama_tidak_error(): void
    {
        $portofolio = $this->portofolio('');

        $this->actingAs($this->admin)
            ->put(route('admin.portofolio.update', $portofolio), [
                'title' => 'Judul Baru',
                'content' => 'Isi baru',
                'created_at' => '2026-01-01 00:00:00',
                'image' => UploadedFile::fake()->image('baru.jpg'),
            ])
            ->assertRedirect(route('admin.portofolio.index'));

        $this->assertCount(1, $this->files('portofolio'));
    }

    public function test_hapus_portofolio_tanpa_gambar_tidak_error(): void
    {
        $portofolio = $this->portofolio('');

        $this->actingAs($this->admin)
            ->delete(route('admin.portofolio.destroy', $portofolio))
            ->assertRedirect();

        $this->assertDatabaseMissing('portofolios', ['id' => $portofolio->id]);
    }
}
