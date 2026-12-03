<?php

namespace Tests\Feature\Security;

use App\Models\ESertif;
use App\Models\Peserta;
use App\Models\Program;
use App\Models\Schema;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Sertifikat yang sudah terbit (published) bisa diverifikasi publik lewat QR/nomor,
 * jadi datanya tidak boleh diubah lewat ESertifController::update. Draft tetap bisa.
 */
class ESertifUpdatePublishedTest extends TestCase
{
    use RefreshDatabase;

    private Peserta $pesertaAsal;

    private Program $programAsal;

    private Schema $schemaAsal;

    private function admin(string $role = 'admin'): User
    {
        Role::findOrCreate('admin');
        Role::findOrCreate('super-admin');
        Role::findOrCreate('alumni');
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    private function siapkanData(): void
    {
        $this->pesertaAsal = Peserta::create(['nama' => 'Peserta Asal', 'nik' => '3471000000000001', 'alamat' => 'Jl. Uji']);
        $this->programAsal = Program::create([
            'title' => 'Program Asal', 'content' => 'Isi', 'slug' => 'program-asal', 'status' => 'active',
        ]);
        $this->schemaAsal = Schema::create(['jenis' => 'Klaster', 'nomor' => 'SKM/001', 'judul' => 'Skema Asal', 'status' => 'active']);
    }

    private function sertifikat(array $atribut = []): ESertif
    {
        return ESertif::create(array_merge([
            'peserta_id' => $this->pesertaAsal->id,
            'program_id' => $this->programAsal->id,
            'schema_id' => $this->schemaAsal->id,
            'predikat' => 'Kompeten',
            'predikat_en' => 'Competent',
            'status' => 'draft',
        ], $atribut));
    }

    private function published(): ESertif
    {
        return $this->sertifikat([
            'status' => 'published',
            'no_sertifikat' => 'No. 010/TE/III/2024',
            'tanggal_terbit' => '2024-03-10',
            'uuid' => (string) Str::uuid(),
            'qr_code_path' => 'qrcodes/asli.svg',
        ]);
    }

    /** Payload ubah yang valid, berbeda di semua kolom yang bisa diubah. */
    private function payloadUbah(): array
    {
        $peserta = Peserta::create(['nama' => 'Peserta Baru', 'nik' => '3471000000000002', 'alamat' => 'Jl. Baru']);
        $program = Program::create(['title' => 'Program Baru', 'content' => 'Isi', 'slug' => 'program-baru', 'status' => 'active']);
        $schema = Schema::create(['jenis' => 'Klaster', 'nomor' => 'SKM/002', 'judul' => 'Skema Baru', 'status' => 'active']);

        return [
            'peserta_id' => $peserta->id,
            'program_id' => $program->id,
            'schema_id' => $schema->id,
            'predikat' => 'Sangat Kompeten',
            'predikat_en' => 'Highly Competent',
        ];
    }

    private function jalankanMigrasiLegacy(): void
    {
        $migration = require database_path('migrations/2026_12_03_100000_publish_legacy_issued_e_sertifs.php');
        $migration->up();
    }

    // ------------------------------------------------------------------
    // Karakterisasi: draft tetap bisa diubah persis seperti sebelumnya
    // ------------------------------------------------------------------

    public function test_update_draft_tetap_berhasil(): void
    {
        $this->siapkanData();
        $draft = $this->sertifikat();
        $payload = $this->payloadUbah();

        $this->actingAs($this->admin())
            ->put(route('admin.esertif.update', $draft->id), $payload)
            ->assertRedirect(route('admin.esertif.show', $draft->id))
            ->assertSessionHas('success', 'Sertifikat berhasil diupdate!');

        $draft->refresh();
        $this->assertSame($payload['peserta_id'], $draft->peserta_id);
        $this->assertSame($payload['program_id'], $draft->program_id);
        $this->assertSame($payload['schema_id'], $draft->schema_id);
        $this->assertSame('Sangat Kompeten', $draft->predikat);
        $this->assertSame('Highly Competent', $draft->predikat_en);
        $this->assertSame('draft', $draft->status);
    }

    public function test_validasi_update_draft_tidak_berubah(): void
    {
        $this->siapkanData();
        $draft = $this->sertifikat();

        $this->actingAs($this->admin())
            ->from(route('admin.esertif.edit', $draft->id))
            ->put(route('admin.esertif.update', $draft->id), ['predikat' => ''])
            ->assertSessionHasErrors(['peserta_id', 'program_id', 'schema_id', 'predikat', 'predikat_en']);

        $this->assertSame('Kompeten', $draft->fresh()->predikat);
    }

    // ------------------------------------------------------------------
    // Perbaikan: published ditolak, tidak ada kolom yang berubah
    // ------------------------------------------------------------------

    public function test_update_published_ditolak_dengan_redirect_dan_flash_error(): void
    {
        $this->siapkanData();
        $terbit = $this->published();
        $asli = $terbit->fresh()->getAttributes();

        $this->actingAs($this->admin())
            ->from(route('admin.esertif.edit', $terbit->id))
            ->put(route('admin.esertif.update', $terbit->id), $this->payloadUbah())
            ->assertRedirect(route('admin.esertif.edit', $terbit->id))
            ->assertSessionHas('error', 'Sertifikat yang sudah terbit (published) tidak dapat diubah.');

        $this->assertSame($asli, $terbit->fresh()->getAttributes());
    }

    public function test_update_published_ditolak_403_json_untuk_request_json(): void
    {
        $this->siapkanData();
        $terbit = $this->published();
        $asli = $terbit->fresh()->getAttributes();

        $this->actingAs($this->admin())
            ->putJson(route('admin.esertif.update', $terbit->id), $this->payloadUbah())
            ->assertForbidden()
            ->assertExactJson([
                'success' => false,
                'message' => 'Sertifikat yang sudah terbit (published) tidak dapat diubah.',
            ]);

        $this->assertSame($asli, $terbit->fresh()->getAttributes());
    }

    public function test_super_admin_juga_tidak_bisa_mengubah_published(): void
    {
        $this->siapkanData();
        $terbit = $this->published();
        $asli = $terbit->fresh()->getAttributes();

        $this->actingAs($this->admin('super-admin'))
            ->putJson(route('admin.esertif.update', $terbit->id), $this->payloadUbah())
            ->assertForbidden();

        $this->assertSame($asli, $terbit->fresh()->getAttributes());
    }

    public function test_published_ditolak_walau_payload_tidak_valid(): void
    {
        $this->siapkanData();
        $terbit = $this->published();
        $asli = $terbit->fresh()->getAttributes();

        $this->actingAs($this->admin())
            ->putJson(route('admin.esertif.update', $terbit->id), ['predikat' => ''])
            ->assertForbidden();

        $this->assertSame($asli, $terbit->fresh()->getAttributes());
    }

    public function test_sertifikat_legacy_hasil_migrasi_diperlakukan_sebagai_published(): void
    {
        $this->siapkanData();
        // Terbit sebelum kolom status ada: ikut berstatus 'draft' walau nomor/UUID/tanggal terisi.
        $lama = $this->sertifikat([
            'no_sertifikat' => 'No. 011/TE/III/2024',
            'tanggal_terbit' => '2024-03-10',
            'uuid' => (string) Str::uuid(),
            'status' => 'draft',
        ]);

        $this->jalankanMigrasiLegacy();
        $this->assertSame('published', $lama->fresh()->status);
        $asli = $lama->fresh()->getAttributes();

        $this->actingAs($this->admin())
            ->putJson(route('admin.esertif.update', $lama->id), $this->payloadUbah())
            ->assertForbidden();

        $this->assertSame($asli, $lama->fresh()->getAttributes());
    }

    // ------------------------------------------------------------------
    // Perlindungan route/role tidak berubah
    // ------------------------------------------------------------------

    public function test_tamu_dan_role_tanpa_akses_tetap_ditolak_dan_data_tidak_berubah(): void
    {
        $this->siapkanData();
        $draft = $this->sertifikat();
        $payload = $this->payloadUbah();

        $this->put(route('admin.esertif.update', $draft->id), $payload)->assertRedirect(route('login'));
        $this->actingAs($this->admin('alumni'))
            ->put(route('admin.esertif.update', $draft->id), $payload)
            ->assertForbidden();

        $this->assertSame($this->pesertaAsal->id, $draft->fresh()->peserta_id);
        $this->assertSame('Kompeten', $draft->fresh()->predikat);
    }

    // ------------------------------------------------------------------
    // Tombol edit di daftar admin
    // ------------------------------------------------------------------

    public function test_tombol_edit_hanya_aktif_untuk_draft(): void
    {
        $this->siapkanData();
        $draft = $this->sertifikat();
        $terbit = $this->published();

        $htmlDraft = view('esertif.partials.actions', ['sertifikat' => $draft])->render();
        $htmlTerbit = view('esertif.partials.actions', ['sertifikat' => $terbit])->render();

        $this->assertStringContainsString(route('admin.esertif.edit', $draft->id), $htmlDraft);
        $this->assertStringNotContainsString(route('admin.esertif.edit', $terbit->id), $htmlTerbit);
    }
}
