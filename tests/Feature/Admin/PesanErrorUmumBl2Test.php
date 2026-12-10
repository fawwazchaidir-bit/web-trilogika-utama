<?php

namespace Tests\Feature\Admin;

use App\Models\Peserta;
use App\Models\Program;
use App\Models\Surat;
use App\Models\User;
use App\Services\LmsService;
use App\Services\SertifikatService;
use App\Services\SuratService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * BL-2: pesan error ke pengguna/klien selalu umum. Detail exception (SQLSTATE, nama tabel/kolom,
 * isi respons LMS) hanya masuk log server. Deadlock saat hapus peserta dijawab 409, bukan 500.
 */
class PesanErrorUmumBl2Test extends TestCase
{
    use RefreshDatabase;

    private const RAHASIA = 'SQLSTATE[HY000] rahasia tabel_internal';

    private User $admin;

    private User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['super-admin', 'admin'] as $nama) {
            Role::findOrCreate($nama);
        }
        $this->admin = User::factory()->create();
        $this->admin->assignRole('admin');
        $this->superAdmin = User::factory()->create();
        $this->superAdmin->assignRole('super-admin');

        config(['services.apl.api_key' => 'kunci-uji', 'services.lms.incoming_api_key' => 'kunci-uji']);
        Log::spy();
    }

    private function assertTanpaRahasia(string $teks): void
    {
        $this->assertStringNotContainsString('rahasia', $teks);
        $this->assertStringNotContainsString('SQLSTATE', $teks);
        $this->assertStringNotContainsString('tabel_internal', $teks);
    }

    private function suratPayload(): array
    {
        return [
            'tipe' => 'internal', 'perihal' => 'Uji', 'tanggal_surat' => '2026-12-01',
            'tujuan_nama' => 'Bapak Uji', 'isi_surat' => '<p>Isi</p>',
            'penandatangan_nama' => 'CEO', 'penandatangan_jabatan' => 'Direktur',
        ];
    }

    private function surat(): Surat
    {
        return Surat::forceCreate([
            'tipe' => 'internal', 'perihal' => 'Uji', 'tanggal_surat' => '2026-12-01',
            'tujuan_nama' => 'Bapak Uji', 'isi_surat' => '<p>Isi</p>',
            'penandatangan_nama' => 'CEO', 'penandatangan_jabatan' => 'Direktur',
            'nomor_surat' => 'UJI/001', 'status' => 'draft', 'created_by' => $this->admin->id, 'uuid' => (string) \Illuminate\Support\Str::uuid(),
        ]);
    }

    // ---- Program ----------------------------------------------------------------

    public function test_hapus_program_gagal_memberi_pesan_umum_dan_detail_ke_log(): void
    {
        $program = Program::create([
            'title' => 'P', 'slug' => 'p', 'link' => 'p', 'harga' => 1, 'harga_dp' => 0,
            'content' => 'c', 'image' => 'i.jpg', 'rundown' => 'r.jpg', 'status' => 'active',
        ]);
        Program::deleting(function () {
            throw new \RuntimeException(self::RAHASIA);
        });

        $res = $this->actingAs($this->admin)->from(route('admin.program.index'))
            ->delete(route('admin.program.destroy', $program->id));

        $res->assertSessionHas('danger', 'Gagal menghapus program. Silakan coba lagi.');
        $this->assertTanpaRahasia((string) session('danger'));
        Log::shouldHaveReceived('error')->once();
    }

    // ---- Surat --------------------------------------------------------------------

    public function test_surat_store_gagal_memberi_pesan_umum(): void
    {
        $this->mock(SuratService::class)->shouldReceive('createSurat')->andThrow(new \Exception(self::RAHASIA));

        $this->actingAs($this->admin)->post(route('admin.surat.store'), $this->suratPayload())
            ->assertSessionHas('error', 'Gagal membuat surat. Silakan coba lagi.');
        $this->assertTanpaRahasia((string) session('error'));
    }

    public function test_surat_update_gagal_memberi_pesan_umum(): void
    {
        $surat = $this->surat();
        Surat::updating(function () {
            throw new \Exception(self::RAHASIA);
        });

        $this->actingAs($this->admin)->put(route('admin.surat.update', $surat->id), array_merge($this->suratPayload(), ['perihal' => 'Perihal diubah']))
            ->assertSessionHas('error', 'Gagal mengupdate surat. Silakan coba lagi.');
        $this->assertTanpaRahasia((string) session('error'));
    }

    public function test_surat_destroy_gagal_memberi_pesan_umum(): void
    {
        $surat = $this->surat();
        Surat::deleting(function () {
            throw new \Exception(self::RAHASIA);
        });

        $this->actingAs($this->admin)->delete(route('admin.surat.destroy', $surat->id))
            ->assertSessionHas('error', 'Gagal menghapus surat. Silakan coba lagi.');
        $this->assertTanpaRahasia((string) session('error'));
    }

    public function test_surat_publish_gagal_memberi_pesan_umum(): void
    {
        $surat = $this->surat();
        $this->mock(SuratService::class)->shouldReceive('publishSurat')->andThrow(new \Exception(self::RAHASIA));

        $this->actingAs($this->superAdmin)->post(route('admin.surat.publish', $surat->id))
            ->assertSessionHas('error', 'Gagal mempublish surat. Silakan coba lagi.');
        $this->assertTanpaRahasia((string) session('error'));
    }

    // ---- API server-to-server ---------------------------------------------------------

    public function test_api_peserta_dari_apl_gagal_memberi_pesan_umum(): void
    {
        Peserta::creating(function () {
            throw new \RuntimeException(self::RAHASIA);
        });

        $res = $this->postJson('/api/peserta/from-apl', [
            'user_id' => 1, 'nama' => 'Uji', 'alamat' => 'Jl. Uji', 'email' => 'uji@example.com',
        ], ['X-API-Key' => 'kunci-uji']);

        $res->assertStatus(500)->assertJson(['success' => false]);
        $this->assertTanpaRahasia($res->getContent());
    }

    public function test_api_sertifikat_lms_gagal_memberi_pesan_umum(): void
    {
        Peserta::creating(function () {
            throw new \RuntimeException(self::RAHASIA);
        });

        $res = $this->postJson('/api/lms/certificates', [
            'nama' => 'Uji', 'email' => 'uji@example.com', 'course_title' => 'Kursus Uji',
        ], ['X-API-Key' => 'kunci-uji']);

        $res->assertStatus(500)->assertJson(['success' => false]);
        $this->assertTanpaRahasia($res->getContent());
    }

    // ---- LmsService (pesan tampil ke admin lewat flash) -----------------------------------

    public function test_lms_service_respons_gagal_tidak_meneruskan_isi_respons(): void
    {
        config(['services.lms.url' => 'https://lms.example.test/api', 'services.lms.api_key' => 'k']);
        Http::fake(['*' => Http::response('error internal rahasia tabel_internal', 500)]);

        $hasil = (new LmsService)->enrollUser(['name' => 'A', 'email' => 'a@example.com', 'lms_course_id' => 1]);
        $reset = (new LmsService)->resetPassword('a@example.com');

        foreach ([$hasil, $reset] as $r) {
            $this->assertFalse($r['success']);
            $this->assertTanpaRahasia($r['message']);
        }
    }

    public function test_lms_service_gagal_koneksi_tidak_meneruskan_pesan_exception(): void
    {
        config(['services.lms.url' => 'https://lms.example.test/api', 'services.lms.api_key' => 'k']);
        Http::fake(function () {
            throw new \Exception(self::RAHASIA);
        });

        $hasil = (new LmsService)->enrollUser(['name' => 'A', 'email' => 'a@example.com', 'lms_course_id' => 1]);
        $reset = (new LmsService)->resetPassword('a@example.com');

        foreach ([$hasil, $reset] as $r) {
            $this->assertFalse($r['success']);
            $this->assertTanpaRahasia($r['message']);
        }
    }

    // ---- SertifikatService bulk ---------------------------------------------------------------

    public function test_bulk_sertifikat_gagal_tidak_membawa_pesan_exception(): void
    {
        $hasil = app(SertifikatService::class)->bulkCreateSertifikat([999991, 999992], 999993, 999994);

        $this->assertSame(2, $hasil['failed']);
        foreach ($hasil['errors'] as $e) {
            $this->assertStringNotContainsString('No query results', $e['error']);
            $this->assertStringNotContainsString('App\\Models', $e['error']);
        }
    }

    // ---- Hapus peserta: deadlock -> 409 ----------------------------------------------------------

    private function peserta(): Peserta
    {
        return Peserta::forceCreate(['nama' => 'Peserta Uji', 'alamat' => 'Jl. Uji', 'status' => 'active']);
    }

    private function queryExceptionKunci(int $kodeDriver, string $sqlState): QueryException
    {
        $pdo = new \PDOException('lock');
        $pdo->errorInfo = [$sqlState, $kodeDriver, 'Deadlock found when trying to get lock; '.self::RAHASIA];

        return new QueryException('mysql', 'delete from pesertas where id = ?', [1], $pdo);
    }

    public function test_hapus_peserta_deadlock_dijawab_409_dengan_pesan_umum(): void
    {
        $peserta = $this->peserta();
        $kunci = $this->queryExceptionKunci(1213, '40001');
        Peserta::deleting(function () use ($kunci) {
            throw $kunci;
        });

        $res = $this->actingAs($this->admin)->deleteJson(route('admin.peserta.destroy', $peserta->id));

        $res->assertStatus(409)->assertJson(['message' => 'Data sedang diproses, silakan coba lagi.', 'error' => 'Data sedang diproses, silakan coba lagi.']);
        $this->assertTanpaRahasia($res->getContent());
        $this->assertNotNull(Peserta::find($peserta->id), 'Tidak ada data yang hilang');
    }

    public function test_hapus_peserta_lock_wait_timeout_juga_409_dan_non_ajax_kembali_dengan_pesan(): void
    {
        $peserta = $this->peserta();
        $kunci = $this->queryExceptionKunci(1205, 'HY000');
        Peserta::deleting(function () use ($kunci) {
            throw $kunci;
        });

        $this->actingAs($this->admin)->from(route('admin.peserta.index'))
            ->delete(route('admin.peserta.destroy', $peserta->id))
            ->assertRedirect(route('admin.peserta.index'))
            ->assertSessionHas('error', 'Data sedang diproses, silakan coba lagi.');
    }

    public function test_hapus_peserta_error_database_lain_tetap_dilempar(): void
    {
        $peserta = $this->peserta();
        $lain = $this->queryExceptionKunci(1451, '23000');
        Peserta::deleting(function () use ($lain) {
            throw $lain;
        });

        $this->withoutExceptionHandling();
        $this->expectException(QueryException::class);

        $this->actingAs($this->admin)->deleteJson(route('admin.peserta.destroy', $peserta->id));
    }
}
