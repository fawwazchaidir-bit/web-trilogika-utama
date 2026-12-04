<?php

namespace Tests\Feature\Admin;

use App\Models\Program;
use App\Models\User;
use App\Services\ProgramImageStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Mockery;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * BL-4: urutan penyimpanan sampul/rundown program harus aman:
 * simpan berkas baru -> update database -> baru hapus berkas lama.
 * Bila update database gagal, berkas baru dibuang dan berkas lama tetap utuh.
 */
class CoverProgramAmanTest extends TestCase
{
    use RefreshDatabase;

    private string $publicDir;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->publicDir = sys_get_temp_dir().'/cover-aman-'.bin2hex(random_bytes(6));
        File::makeDirectory($this->publicDir.'/image/program', 0755, true);
        $this->app->usePublicPath($this->publicDir);

        Role::findOrCreate('admin');
        $this->admin = User::factory()->create();
        $this->admin->assignRole('admin');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->publicDir);
        Mockery::close();

        parent::tearDown();
    }

    private function berkas(string $nama): string
    {
        return public_path('image/program/'.$nama);
    }

    private function semuaBerkas(): array
    {
        return array_map('basename', File::glob(public_path('image/program/*')));
    }

    private function programLama(): Program
    {
        File::put($this->berkas('lama.jpg'), 'sampul-lama');
        File::put($this->berkas('lama_rd.jpg'), 'rundown-lama');

        return Program::create([
            'title' => 'Program Uji', 'harga' => 1000000, 'harga_dp' => 250000,
            'content' => '<p>x</p>', 'status' => 'active', 'image' => 'lama.jpg', 'rundown' => 'lama_rd.jpg',
        ]);
    }

    private function dataUbah(array $override = []): array
    {
        return array_merge([
            'title' => 'Judul Baru', 'harga' => 2000000, 'harga_dp' => 600000,
            'content' => '<p>Baru</p>', 'status' => 'inactive',
        ], $override);
    }

    public function test_update_database_gagal_berkas_lama_tetap_dan_berkas_baru_dibuang(): void
    {
        $program = $this->programLama();
        Program::updating(function () {
            throw new \RuntimeException('simulasi update gagal');
        });

        $this->actingAs($this->admin)->put(route('admin.program.update', $program->id), $this->dataUbah([
            'image' => UploadedFile::fake()->image('baru.png'),
            'rundown' => UploadedFile::fake()->image('rd-baru.png'),
        ]))->assertStatus(500);

        $program->refresh();
        $this->assertSame('lama.jpg', $program->image);
        $this->assertSame('lama_rd.jpg', $program->rundown);
        $this->assertFileExists($this->berkas('lama.jpg'));
        $this->assertFileExists($this->berkas('lama_rd.jpg'));
        $this->assertEqualsCanonicalizing(['lama.jpg', 'lama_rd.jpg'], $this->semuaBerkas(), 'tidak ada berkas yatim');
    }

    public function test_update_sukses_berkas_lama_dihapus_dan_tidak_ada_berkas_yatim(): void
    {
        $program = $this->programLama();

        $this->actingAs($this->admin)->put(route('admin.program.update', $program->id), $this->dataUbah([
            'image' => UploadedFile::fake()->image('baru.png'),
            'rundown' => UploadedFile::fake()->image('rd-baru.png'),
        ]))->assertSessionHasNoErrors();

        $program->refresh();
        $this->assertFileDoesNotExist($this->berkas('lama.jpg'));
        $this->assertFileDoesNotExist($this->berkas('lama_rd.jpg'));
        $this->assertEqualsCanonicalizing([$program->image, $program->rundown], $this->semuaBerkas());
        $this->assertFileExists($this->berkas($program->image));
    }

    public function test_update_hanya_sampul_berkas_rundown_tidak_disentuh(): void
    {
        $program = $this->programLama();

        $this->actingAs($this->admin)->put(route('admin.program.update', $program->id), $this->dataUbah([
            'image' => UploadedFile::fake()->image('baru.png'),
        ]))->assertSessionHasNoErrors();

        $program->refresh();
        $this->assertSame('lama_rd.jpg', $program->rundown);
        $this->assertFileExists($this->berkas('lama_rd.jpg'));
        $this->assertFileDoesNotExist($this->berkas('lama.jpg'));
    }

    public function test_tambah_program_gagal_simpan_tidak_meninggalkan_berkas_yatim(): void
    {
        Program::creating(function () {
            throw new \RuntimeException('simulasi simpan gagal');
        });

        $this->actingAs($this->admin)->post(route('admin.program.store'), [
            'title' => 'Program Baru', 'harga' => 1500000, 'harga_dp' => 500000,
            'content' => '<p>x</p>', 'status' => 'active',
            'image' => UploadedFile::fake()->image('sampul.jpg'),
            'rundown' => UploadedFile::fake()->image('rd.jpg'),
        ])->assertStatus(500);

        $this->assertSame(0, Program::count());
        $this->assertSame([], $this->semuaBerkas());
    }

    public function test_rundown_gagal_disimpan_sampul_baru_dibuang_dan_berkas_lama_utuh(): void
    {
        $program = $this->programLama();

        $rundown = Mockery::mock(UploadedFile::class);
        $rundown->shouldReceive('hashName')->andReturn('rd-rusak.jpg');
        $rundown->shouldReceive('move')->andThrow(new \RuntimeException('disk penuh'));

        try {
            app(ProgramImageStorage::class)->store($program, UploadedFile::fake()->image('baru.png'), $rundown);
            $this->fail('Pengecualian disk penuh seharusnya dilempar ulang.');
        } catch (\RuntimeException $e) {
            $this->assertSame('disk penuh', $e->getMessage());
        }

        $this->assertEqualsCanonicalizing(['lama.jpg', 'lama_rd.jpg'], $this->semuaBerkas());
    }

    public function test_gagal_menghapus_berkas_lama_tidak_membatalkan_update_yang_sudah_tersimpan(): void
    {
        // "Berkas lama" berupa direktori: file_exists true tetapi unlink gagal.
        File::makeDirectory($this->berkas('lama.jpg'));
        $program = Program::create([
            'title' => 'Program Uji', 'harga' => 1000000, 'harga_dp' => 250000,
            'content' => '<p>x</p>', 'status' => 'active', 'image' => 'lama.jpg',
        ]);

        $this->actingAs($this->admin)->put(route('admin.program.update', $program->id), $this->dataUbah([
            'image' => UploadedFile::fake()->image('baru.png'),
        ]))->assertRedirect(route('admin.program.index'))->assertSessionHasNoErrors();

        $program->refresh();
        $this->assertNotSame('lama.jpg', $program->image);
        $this->assertFileExists($this->berkas($program->image));
    }

    public function test_discard_new_tetap_membuang_berkas_lain_walau_satu_berkas_gagal_dihapus(): void
    {
        File::makeDirectory($this->berkas('baru-rusak.jpg'));
        File::put($this->berkas('baru-rd.jpg'), 'x');

        app(ProgramImageStorage::class)->discardNew(
            ['image' => null, 'rundown' => null],
            ['image' => 'baru-rusak.jpg', 'rundown' => 'baru-rd.jpg'],
        );

        $this->assertFileDoesNotExist($this->berkas('baru-rd.jpg'));
    }
}
