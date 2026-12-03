<?php

namespace Tests\Feature\Security;

use App\Models\ESertif;
use App\Models\Peserta;
use App\Services\SertifikatService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * TUGAS 2.4 — W4: pencarian sertifikat publik tidak boleh membuka data draft
 * maupun memungkinkan scraping nama peserta.
 */
class SertifikatPublicSearchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // FK program/schema tidak relevan untuk pengujian pencarian.
        Schema::disableForeignKeyConstraints();
    }

    private function buatSertifikat(string $nama, string $nik, string $noSertifikat, string $status): ESertif
    {
        $peserta = Peserta::create([
            'nama' => $nama,
            'nik' => $nik,
            'alamat' => 'Jl. Uji No. 1',
        ]);

        return ESertif::create([
            'peserta_id' => $peserta->id,
            'program_id' => 1,
            'schema_id' => 1,
            'no_sertifikat' => $noSertifikat,
            'tanggal_terbit' => '2026-01-15',
            'uuid' => (string) Str::uuid(),
            'status' => $status,
        ]);
    }

    public function test_search_tanpa_parameter_tidak_menampilkan_apa_pun(): void
    {
        $this->buatSertifikat('Budi Terbit', '3471000000000001', 'No. 001/TE/I/2026', 'published');
        $this->buatSertifikat('Dewi Draft', '3471000000000002', 'No. 002/TE/I/2026', 'draft');

        $response = $this->get(route('sertifikat.search', ['search' => 1]));

        $response->assertOk();
        $response->assertDontSee('Budi Terbit');
        $response->assertDontSee('Dewi Draft');
        $response->assertDontSee('No. 001/TE/I/2026', false);
        $response->assertSee('Masukkan nomor sertifikat atau NIK');
    }

    public function test_service_tanpa_kriteria_mengembalikan_hasil_kosong(): void
    {
        $this->buatSertifikat('Budi Terbit', '3471000000000001', 'No. 001/TE/I/2026', 'published');

        $service = app(SertifikatService::class);

        $this->assertSame(0, $service->searchSertifikat([])->total());
        $this->assertSame(0, $service->searchSertifikat(['no_sertifikat' => '', 'nik' => '  '])->total());
        // nama_peserta saja tidak lagi dianggap kriteria
        $this->assertSame(0, $service->searchSertifikat(['nama_peserta' => 'Budi'])->total());
    }

    public function test_sertifikat_draft_tidak_pernah_muncul(): void
    {
        $this->buatSertifikat('Dewi Draft', '3471000000000002', 'No. 002/TE/I/2026', 'draft');

        $byNomor = $this->get(route('sertifikat.search', [
            'search' => 1,
            'no_sertifikat' => 'No. 002/TE/I/2026',
        ]));
        $byNomor->assertOk();
        $byNomor->assertDontSee('Dewi Draft');
        $byNomor->assertSee('Tidak ada sertifikat yang ditemukan');

        $byNik = $this->get(route('sertifikat.search', [
            'search' => 1,
            'nik' => '3471000000000002',
        ]));
        $byNik->assertOk();
        $byNik->assertDontSee('Dewi Draft');
        $byNik->assertSee('Tidak ada sertifikat yang ditemukan');
    }

    public function test_sertifikat_published_ditemukan_dengan_nomor_exact(): void
    {
        $this->buatSertifikat('Budi Terbit', '3471000000000001', 'No. 001/TE/I/2026', 'published');
        $this->buatSertifikat('Citra Lain', '3471000000000003', 'No. 003/TE/I/2026', 'published');

        $response = $this->get(route('sertifikat.search', [
            'search' => 1,
            'no_sertifikat' => 'No. 001/TE/I/2026',
        ]));

        $response->assertOk();
        $response->assertSee('Budi Terbit');
        $response->assertDontSee('Citra Lain');
    }

    public function test_sertifikat_published_ditemukan_dengan_nik_exact(): void
    {
        $this->buatSertifikat('Budi Terbit', '3471000000000001', 'No. 001/TE/I/2026', 'published');
        $this->buatSertifikat('Citra Lain', '3471000000000003', 'No. 003/TE/I/2026', 'published');

        // NIK dikirim lewat query, jadi ikut muncul di value input form; cek hanya isi tabel hasil.
        $response = $this->get(route('sertifikat.search', [
            'search' => 1,
            'nik' => '3471000000000003',
        ]));

        $response->assertOk();
        $response->assertSee('Citra Lain');
        $response->assertDontSee('Budi Terbit');
        $response->assertDontSee('3471000000000001', false);
    }

    public function test_nomor_dan_nik_parsial_tidak_cocok(): void
    {
        $this->buatSertifikat('Budi Terbit', '3471000000000001', 'No. 001/TE/I/2026', 'published');

        foreach (['no_sertifikat' => 'No. 001', 'nik' => '347100000'] as $kolom => $nilai) {
            $response = $this->get(route('sertifikat.search', ['search' => 1, $kolom => $nilai]));

            $response->assertOk();
            $response->assertDontSee('Budi Terbit');
        }

        // wildcard LIKE tidak boleh berlaku
        $response = $this->get(route('sertifikat.search', ['search' => 1, 'no_sertifikat' => '%']));
        $response->assertDontSee('Budi Terbit');
    }

    public function test_pencarian_nama_tidak_lagi_didukung(): void
    {
        $this->buatSertifikat('Budi Terbit', '3471000000000001', 'No. 001/TE/I/2026', 'published');

        $response = $this->get(route('sertifikat.search', ['search' => 1, 'nama_peserta' => 'Budi']));

        $response->assertOk();
        $response->assertDontSee('Budi Terbit');
        $response->assertSee('Masukkan nomor sertifikat atau NIK');
    }

    public function test_nama_tidak_dipakai_sebagai_filter_tambahan(): void
    {
        $this->buatSertifikat('Budi Terbit', '3471000000000001', 'No. 001/TE/I/2026', 'published');

        // kriteria exact valid + nama ngawur: nama diabaikan, tidak jadi LIKE
        $response = $this->get(route('sertifikat.search', [
            'search' => 1,
            'no_sertifikat' => 'No. 001/TE/I/2026',
            'nama_peserta' => 'zzz',
        ]));

        $response->assertOk();
        $response->assertSee('Budi Terbit');
    }

    public function test_parameter_berbentuk_array_tidak_menyebabkan_error(): void
    {
        $this->buatSertifikat('Budi Terbit', '3471000000000001', 'No. 001/TE/I/2026', 'published');

        $response = $this->get('/sertifikat/search?search=1&no_sertifikat[]=a&nik[x]=b');

        $response->assertOk();
        $response->assertDontSee('Budi Terbit');
    }

    public function test_halaman_tanpa_search_tetap_tampil_normal(): void
    {
        $response = $this->get(route('sertifikat.search'));

        $response->assertOk();
        $response->assertDontSee('Hasil Pencarian');
        $response->assertDontSee('name="nama_peserta"', false);
    }
}
