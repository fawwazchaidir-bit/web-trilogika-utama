<?php

namespace Tests\Feature\Security;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * TUGAS 1.3 — C5: upload gambar konten program.
 */
class ProgramImageUploadTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');

        Role::findOrCreate('admin');
        $this->admin = User::factory()->create();
        $this->admin->assignRole('admin');
    }

    private function upload($file)
    {
        return $this->actingAs($this->admin)
            ->post(route('admin.program.upload-content-image'), ['content_images' => $file]);
    }

    public function test_gambar_valid_tersimpan_dengan_nama_dari_server(): void
    {
        $response = $this->upload(UploadedFile::fake()->image('foto asli user.png', 200, 200));

        $response->assertOk();
        $path = $response->getContent();

        $this->assertMatchesRegularExpression('#^program-content/[A-Za-z0-9]{40}\.png$#', $path);
        Storage::disk('public')->assertExists($path);
    }

    public function test_array_file_juga_divalidasi(): void
    {
        $this->upload([UploadedFile::fake()->image('ok.jpg')])->assertOk();

        $this->upload([UploadedFile::fake()->createWithContent('shell.php', '<?php system($_GET["c"]);')])
            ->assertSessionHasErrors('content_images.0');
    }

    public function test_file_php_ditolak(): void
    {
        $this->upload(UploadedFile::fake()->createWithContent('shell.php', '<?php system($_GET["c"]);'))
            ->assertSessionHasErrors('content_images');

        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_file_php_berkedok_header_gif_tidak_tersimpan_sebagai_php(): void
    {
        // Polyglot: header GIF valid + kode PHP, nama .php
        $gif = base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');
        $file = UploadedFile::fake()->createWithContent('shell.php', $gif.'<?php system($_GET["c"]); ?>');

        $response = $this->upload($file);

        if ($response->isOk()) {
            $this->assertStringEndsWith('.gif', $response->getContent());
        } else {
            $response->assertSessionHasErrors('content_images');
        }

        foreach (Storage::disk('public')->allFiles() as $stored) {
            $this->assertStringEndsNotWith('.php', $stored);
        }
    }

    public function test_pesan_error_internal_tidak_bocor(): void
    {
        $this->upload('bukan-file')->assertSessionHasErrors('content_images');
    }

    public function test_delete_dibatasi_ke_folder_program_content(): void
    {
        Storage::disk('public')->put('program-content/a.png', 'x');
        Storage::disk('public')->put('rahasia.txt', 'x');

        $delete = fn (string $path) => $this->actingAs($this->admin)
            ->call('DELETE', route('admin.program.delete-content-image'), [], [], [], [], $path);

        $delete('rahasia.txt')->assertStatus(422);
        $delete('program-content/../rahasia.txt')->assertStatus(422);
        Storage::disk('public')->assertExists('rahasia.txt');

        $delete('program-content/a.png')->assertOk();
        Storage::disk('public')->assertMissing('program-content/a.png');
    }

    public function test_non_admin_tidak_bisa_upload(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)
            ->post(route('admin.program.upload-content-image'), [
                'content_images' => UploadedFile::fake()->image('a.png'),
            ]);

        $this->assertContains($response->getStatusCode(), [302, 403]);
        Storage::disk('public')->assertDirectoryEmpty('/');
    }
}
