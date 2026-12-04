<?php

namespace Tests\Feature\Admin;

use App\Models\Program;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * BL-1a: form admin program (tambah dan ubah) menolak harga negatif, harga_dp negatif atau
 * lebih besar dari harga, dan nilai non-angka. Harga 0 tetap sah (program gratis).
 */
class ValidasiHargaProgramTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private string $publicDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->publicDir = sys_get_temp_dir().'/validasi-harga-test-'.bin2hex(random_bytes(6));
        File::makeDirectory($this->publicDir, 0755, true);
        $this->app->usePublicPath($this->publicDir);
        Storage::fake('public');
        config(['services.lms.url' => null, 'services.lms.api_key' => null]);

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

    private function dataTambah(array $override = []): array
    {
        return array_merge([
            'title' => 'Pelatihan Uji Harga', 'harga' => 1500000, 'harga_dp' => 500000,
            'content' => '<p>Deskripsi</p>', 'status' => 'active',
            'image' => UploadedFile::fake()->image('sampul.jpg'),
        ], $override);
    }

    private function dataUbah(array $override = []): array
    {
        return array_merge([
            'title' => 'Judul Baru', 'harga' => 2000000, 'harga_dp' => 600000,
            'content' => '<p>Baru</p>', 'status' => 'inactive',
        ], $override);
    }

    private function programAda(): Program
    {
        return Program::create([
            'title' => 'Program Lama', 'slug' => 'program-lama', 'link' => 'program-lama',
            'harga' => 1000000, 'harga_dp' => 300000, 'content' => 'c',
            'image' => 'i.jpg', 'rundown' => 'r.jpg', 'status' => 'active',
        ]);
    }

    public static function inputTidakValid(): array
    {
        return [
            'harga negatif' => [['harga' => -500000], 'harga'],
            'harga negatif desimal' => [['harga' => '-0.01'], 'harga'],
            'harga bukan angka' => [['harga' => 'abc'], 'harga'],
            'harga melebihi kolom decimal(14,2)' => [['harga' => 1000000000000], 'harga'],
            'harga kosong' => [['harga' => ''], 'harga'],
            'harga_dp negatif' => [['harga_dp' => -1], 'harga_dp'],
            'harga_dp bukan angka' => [['harga_dp' => 'abc'], 'harga_dp'],
            'harga_dp lebih besar dari harga' => [['harga' => 1000000, 'harga_dp' => 1000001], 'harga_dp'],
        ];
    }

    #[DataProvider('inputTidakValid')]
    public function test_tambah_program_menolak_input_harga_tidak_valid(array $override, string $field): void
    {
        $this->actingAs($this->admin)
            ->post(route('admin.program.store'), $this->dataTambah($override))
            ->assertSessionHasErrors($field);

        $this->assertSame(0, Program::count());
    }

    #[DataProvider('inputTidakValid')]
    public function test_ubah_program_menolak_input_harga_tidak_valid(array $override, string $field): void
    {
        $program = $this->programAda();

        $this->actingAs($this->admin)
            ->put(route('admin.program.update', $program->id), $this->dataUbah($override))
            ->assertSessionHasErrors($field);

        $program->refresh();
        $this->assertEquals(1000000, $program->harga);
        $this->assertEquals(300000, $program->harga_dp);
    }

    public function test_harga_nol_dan_harga_dp_nol_tetap_sah_untuk_program_gratis(): void
    {
        $this->actingAs($this->admin)
            ->post(route('admin.program.store'), $this->dataTambah(['harga' => 0, 'harga_dp' => 0]))
            ->assertSessionHasNoErrors();

        $this->assertEquals(0, Program::firstOrFail()->harga);
    }

    public function test_harga_dp_sama_dengan_harga_sah(): void
    {
        $program = $this->programAda();

        $this->actingAs($this->admin)
            ->put(route('admin.program.update', $program->id), $this->dataUbah(['harga' => 700000, 'harga_dp' => 700000]))
            ->assertSessionHasNoErrors();

        $this->assertEquals(700000, $program->refresh()->harga);
    }
}
