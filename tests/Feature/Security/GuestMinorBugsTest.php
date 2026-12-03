<?php

namespace Tests\Feature\Security;

use App\Http\Controllers\PageController;
use App\Models\Article;
use App\Models\DataSertifikasi;
use App\Models\Schema as SchemaSertifikasi;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * TUGAS 2.9 (bagian GuestController & PageController) — bug kecil yang memicu 500.
 */
class GuestMinorBugsTest extends TestCase
{
    use RefreshDatabase;

    private function buatSchema(string $judul): SchemaSertifikasi
    {
        return SchemaSertifikasi::create([
            'jenis' => 'okupasi',
            'nomor' => 'SKM-'.uniqid(),
            'judul' => $judul,
            'deskripsi' => 'Deskripsi uji',
            'status' => 'active',
        ]);
    }

    public function test_slug_artikel_salah_menghasilkan_404_bukan_500(): void
    {
        $this->get('/article/slug-yang-tidak-ada')->assertNotFound();
    }

    public function test_slug_artikel_valid_tetap_tampil(): void
    {
        Article::create([
            'title' => 'Artikel Uji',
            'content' => '<p>Isi</p>',
            'image' => 'x.jpg',
            'slug' => 'artikel-uji',
        ]);

        $this->get('/article/artikel-uji')->assertOk()->assertSee('Artikel Uji');
    }

    public function test_daftar_sertifikasi_memakai_schema_yang_dipilih_bukan_yang_pertama(): void
    {
        $pertama = $this->buatSchema('Skema Pertama');
        $kedua = $this->buatSchema('Skema Kedua');
        $user = User::factory()->create();

        $response = $this->actingAs($user)->post(route('daftar.sertifikasi'), [
            'tujuan' => 'Sertifikasi awal',
            'schema_id' => $kedua->id,
        ]);

        $response->assertRedirect('dashboard');
        $response->assertSessionHas('success', fn ($pesan) => str_contains($pesan, 'Skema Kedua')
            && ! str_contains($pesan, 'Skema Pertama'));
        $this->assertDatabaseHas('data_sertifikasis', [
            'user_id' => $user->id,
            'schema_id' => $kedua->id,
            'status' => 'daftar',
        ]);
        $this->assertDatabaseMissing('data_sertifikasis', ['schema_id' => $pertama->id]);
    }

    public function test_daftar_sertifikasi_schema_tidak_ada_ditolak_422(): void
    {
        $this->buatSchema('Skema Pertama');
        $user = User::factory()->create();

        $this->actingAs($user)->postJson(route('daftar.sertifikasi'), [
            'tujuan' => 'Sertifikasi awal',
            'schema_id' => 9999,
        ])->assertStatus(422)->assertJsonValidationErrors('schema_id');

        $this->actingAs($user)->postJson(route('daftar.sertifikasi'), [
            'tujuan' => 'Sertifikasi awal',
        ])->assertStatus(422)->assertJsonValidationErrors('schema_id');

        $this->assertSame(0, DataSertifikasi::count());
    }

    public function test_daftar_sertifikasi_schema_terhapus_ditolak(): void
    {
        $schema = $this->buatSchema('Skema Dihapus');
        $schema->delete();
        $user = User::factory()->create();

        $this->actingAs($user)->postJson(route('daftar.sertifikasi'), [
            'tujuan' => 'Sertifikasi awal',
            'schema_id' => $schema->id,
        ])->assertStatus(422)->assertJsonValidationErrors('schema_id');

        $this->assertSame(0, DataSertifikasi::count());
    }

    public function test_daftar_sertifikasi_input_array_ditolak_422_bukan_500(): void
    {
        $user = User::factory()->create();
        $schema = $this->buatSchema('Skema Array');

        $this->actingAs($user)->postJson(route('daftar.sertifikasi'), [
            'tujuan' => 'sertifikasi',
            'schema_id' => [$schema->id, $schema->id],
        ])->assertStatus(422)->assertJsonValidationErrors('schema_id');

        $this->actingAs($user)->postJson(route('daftar.sertifikasi'), [
            'tujuan' => ['x'],
            'schema_id' => $schema->id,
        ])->assertStatus(422)->assertJsonValidationErrors('tujuan');

        $this->assertDatabaseCount('data_sertifikasis', 0);
    }

    public function test_method_mati_page_controller_sudah_dihapus(): void
    {
        $this->assertFalse(method_exists(PageController::class, 'edit'));
        $this->assertFalse(method_exists(PageController::class, 'update'));
    }
}
