<?php

namespace Tests\Feature\Admin;

use App\Models\Peserta;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Support\SiapkanFormAdmin;
use Tests\TestCase;

/**
 * S14: tambah/ubah peserta dengan alamat kosong error 500 (kolom pesertas.alamat NOT NULL, validasi
 * nullable), dan hapus peserta tidak menghapus file foto-nya.
 */
class PesertaAlamatDanFotoTest extends TestCase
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

    private function peserta(array $atribut = []): Peserta
    {
        return Peserta::create(array_merge([
            'nama' => 'Budi Peserta', 'email' => 'budi@example.test', 'alamat' => 'Jl. Mawar 1',
        ], $atribut));
    }

    // ------------------------------------------------------------------
    // Alamat wajib
    // ------------------------------------------------------------------

    public function test_s14_tambah_peserta_tanpa_alamat_ditolak_bukan_error_500(): void
    {
        $this->actingAs($this->admin)->from(route('admin.peserta.create'))
            ->post(route('admin.peserta.store'), ['nama' => 'Budi Peserta'])
            ->assertRedirect(route('admin.peserta.create'))
            ->assertSessionHasErrors('alamat');

        $this->assertSame(0, Peserta::count());
    }

    public function test_s14_tambah_peserta_dengan_alamat_spasi_saja_ditolak(): void
    {
        $this->actingAs($this->admin)->from(route('admin.peserta.create'))
            ->post(route('admin.peserta.store'), ['nama' => 'Budi Peserta', 'alamat' => '   '])
            ->assertSessionHasErrors('alamat');

        $this->assertSame(0, Peserta::count());
    }

    public function test_s14_tambah_peserta_dengan_alamat_tersimpan(): void
    {
        $this->actingAs($this->admin)
            ->post(route('admin.peserta.store'), ['nama' => 'Budi Peserta', 'alamat' => 'Jl. Melati 5'])
            ->assertRedirect(route('admin.peserta.index'));

        $this->assertSame('Jl. Melati 5', Peserta::firstWhere('nama', 'Budi Peserta')->alamat);
    }

    public function test_s14_ubah_peserta_dengan_alamat_dikosongkan_ditolak_dan_data_tetap(): void
    {
        $peserta = $this->peserta();

        $this->actingAs($this->admin)->from(route('admin.peserta.edit', $peserta))
            ->put(route('admin.peserta.update', $peserta), ['nama' => 'Budi Diubah', 'alamat' => ''])
            ->assertRedirect(route('admin.peserta.edit', $peserta))
            ->assertSessionHasErrors('alamat');

        $peserta->refresh();
        $this->assertSame('Budi Peserta', $peserta->nama);
        $this->assertSame('Jl. Mawar 1', $peserta->alamat);
    }

    public function test_s14_ubah_peserta_dengan_alamat_baru_tersimpan(): void
    {
        $peserta = $this->peserta();

        $this->actingAs($this->admin)
            ->put(route('admin.peserta.update', $peserta), ['nama' => 'Budi Diubah', 'alamat' => 'Jl. Kenanga 9'])
            ->assertRedirect(route('admin.peserta.index'));

        $this->assertSame('Jl. Kenanga 9', $peserta->fresh()->alamat);
    }

    public function test_s14_form_peserta_menandai_alamat_wajib(): void
    {
        $peserta = $this->peserta();

        $this->actingAs($this->admin)->get(route('admin.peserta.create'))
            ->assertOk()
            ->assertSee('rows="3" required>', false);

        $this->actingAs($this->admin)->get(route('admin.peserta.edit', $peserta))
            ->assertOk()
            ->assertSee('rows="3" required>Jl. Mawar 1</textarea>', false);
    }

    // ------------------------------------------------------------------
    // Hapus peserta menghapus file foto
    // ------------------------------------------------------------------

    public function test_s14_hapus_peserta_menghapus_file_foto(): void
    {
        $this->actingAs($this->admin)->post(route('admin.peserta.store'), [
            'nama' => 'Peserta Berfoto', 'alamat' => 'Jl. Uji 1',
            'foto' => UploadedFile::fake()->image('pas-foto.jpg', 100, 100),
        ])->assertRedirect(route('admin.peserta.index'));

        $peserta = Peserta::firstWhere('nama', 'Peserta Berfoto');
        $this->assertNotEmpty($peserta->foto);
        Storage::assertExists('public/'.$peserta->foto);

        $this->actingAs($this->admin)->delete(route('admin.peserta.destroy', $peserta))
            ->assertRedirect(route('admin.peserta.index'));

        $this->assertDatabaseMissing('pesertas', ['id' => $peserta->id]);
        Storage::assertMissing('public/'.$peserta->foto);
    }

    public function test_s14_hapus_peserta_lewat_ajax_juga_menghapus_foto(): void
    {
        $peserta = $this->peserta(['foto' => 'fotos/ajax.jpg']);
        Storage::put('public/fotos/ajax.jpg', 'isi-foto');

        $this->actingAs($this->admin)
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'])
            ->delete(route('admin.peserta.destroy', $peserta))
            ->assertOk();

        Storage::assertMissing('public/fotos/ajax.jpg');
    }

    public function test_s14_hapus_peserta_tanpa_foto_tetap_berhasil(): void
    {
        $peserta = $this->peserta();

        $this->actingAs($this->admin)->delete(route('admin.peserta.destroy', $peserta))
            ->assertRedirect(route('admin.peserta.index'));

        $this->assertDatabaseMissing('pesertas', ['id' => $peserta->id]);
    }

    public function test_s14_hapus_peserta_dengan_file_foto_sudah_hilang_tetap_berhasil(): void
    {
        $peserta = $this->peserta(['foto' => 'fotos/sudah-hilang.jpg']);

        $this->actingAs($this->admin)->delete(route('admin.peserta.destroy', $peserta))
            ->assertRedirect(route('admin.peserta.index'));

        $this->assertDatabaseMissing('pesertas', ['id' => $peserta->id]);
    }

    public function test_s14_path_foto_janggal_tidak_dipakai_menghapus_file_lain(): void
    {
        Storage::put('rahasia.txt', 'jangan dihapus');
        Storage::put('public/lain/dokumen.pdf', 'jangan dihapus juga');

        foreach (['../rahasia.txt', 'fotos/../../rahasia.txt', 'lain/dokumen.pdf', '/rahasia.txt'] as $i => $foto) {
            $peserta = $this->peserta(['email' => "janggal{$i}@example.test", 'foto' => $foto]);

            $this->actingAs($this->admin)->delete(route('admin.peserta.destroy', $peserta))
                ->assertRedirect(route('admin.peserta.index'));

            $this->assertDatabaseMissing('pesertas', ['id' => $peserta->id]);
        }

        Storage::assertExists('rahasia.txt');
        Storage::assertExists('public/lain/dokumen.pdf');
    }
}
