<?php

namespace Tests\Feature\Security;

use App\Models\ESertif;
use App\Models\Peserta;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Review PR #2: sertifikat lama (terbit sebelum kolom status ada) ikut berstatus
 * 'draft' lalu hilang dari pencarian publik. Migrasi memulihkannya, tanpa
 * menerbitkan draft sungguhan.
 */
class LegacySertifikatMigrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // FK program/schema tidak relevan untuk pengujian ini.
        Schema::disableForeignKeyConstraints();
    }

    private function sertifikat(string $nik, array $atribut): ESertif
    {
        $peserta = Peserta::create(['nama' => 'Peserta '.$nik, 'nik' => $nik, 'alamat' => 'Jl. Uji']);

        return ESertif::create(array_merge([
            'peserta_id' => $peserta->id,
            'program_id' => 1,
            'schema_id' => 1,
        ], $atribut));
    }

    private function jalankanMigrasi(): void
    {
        $migration = require database_path('migrations/2026_12_03_100000_publish_legacy_issued_e_sertifs.php');
        $migration->up();
    }

    public function test_sertifikat_lama_berstatus_draft_menjadi_published_dan_bisa_dicari(): void
    {
        $lama = $this->sertifikat('3471000000000001', [
            'no_sertifikat' => 'No. 010/TE/III/2024',
            'tanggal_terbit' => '2024-03-10',
            'uuid' => (string) Str::uuid(),
            'status' => 'draft', // akibat default kolom status saat ditambahkan
        ]);

        // Sebelum migrasi: hilang dari pencarian publik
        $this->get(route('sertifikat.search', ['search' => 1, 'no_sertifikat' => 'No. 010/TE/III/2024']))
            ->assertDontSee('Peserta 3471000000000001');

        $this->jalankanMigrasi();

        $this->assertSame('published', $lama->fresh()->status);
        $this->get(route('sertifikat.search', ['search' => 1, 'no_sertifikat' => 'No. 010/TE/III/2024']))
            ->assertSee('Peserta 3471000000000001');
    }

    public function test_draft_sungguhan_tidak_ikut_diterbitkan(): void
    {
        // Persis seperti SertifikatService::createSertifikat: nomor/uuid/tanggal kosong
        $draft = $this->sertifikat('3471000000000002', ['status' => 'draft']);
        // Setengah terisi (mis. data rusak) juga tidak boleh otomatis terbit
        $tanpaUuid = $this->sertifikat('3471000000000003', [
            'status' => 'draft',
            'no_sertifikat' => 'No. 011/TE/III/2024',
            'tanggal_terbit' => '2024-03-10',
        ]);
        $nomorKosong = $this->sertifikat('3471000000000004', [
            'status' => 'draft',
            'no_sertifikat' => '',
            'tanggal_terbit' => '2024-03-10',
            'uuid' => (string) Str::uuid(),
        ]);

        $this->jalankanMigrasi();

        $this->assertSame('draft', $draft->fresh()->status);
        $this->assertSame('draft', $tanpaUuid->fresh()->status);
        $this->assertSame('draft', $nomorKosong->fresh()->status);
    }

    public function test_sertifikat_published_tidak_berubah_dan_migrasi_idempoten(): void
    {
        $terbit = $this->sertifikat('3471000000000005', [
            'status' => 'published',
            'no_sertifikat' => 'No. 012/TE/I/2026',
            'tanggal_terbit' => '2026-01-15',
            'uuid' => (string) Str::uuid(),
        ]);

        $this->jalankanMigrasi();
        $this->jalankanMigrasi();

        $fresh = $terbit->fresh();
        $this->assertSame('published', $fresh->status);
        $this->assertSame('No. 012/TE/I/2026', $fresh->no_sertifikat);
    }
}
