<?php

namespace Tests\Feature\Security;

use App\Models\BuktiPersyaratan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * TUGAS 2.5 — W5: upload berkas persyaratan (type whitelist, nama acak,
 * firstOrNew per type, file lama terhapus benar).
 */
class BuktiPersyaratanUploadTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('private');
        $this->user = User::factory()->create();
    }

    private function payload(array $berkas): array
    {
        // $berkas: type => UploadedFile|null ; urutan array = urutan input di form
        return [
            'type' => array_keys($berkas),
            'file' => array_values($berkas),
        ];
    }

    private function semuaType(array $berisi = []): array
    {
        $hasil = [];
        foreach (['ijazah', 'sk_kerja', 'ktp', 'foto', 'cv'] as $type) {
            $hasil[$type] = $berisi[$type] ?? null;
        }

        return $hasil;
    }

    private function pdf(string $nama = 'berkas-asli.pdf'): UploadedFile
    {
        return UploadedFile::fake()->create($nama, 100, 'application/pdf');
    }

    public function test_type_di_luar_whitelist_ditolak_422(): void
    {
        $response = $this->actingAs($this->user)->postJson(
            route('bukti.persyaratan.store'),
            ['type' => ['paspor'], 'file' => [$this->pdf()]]
        );

        $response->assertStatus(422)->assertJsonValidationErrors('type.0');
        $this->assertSame(0, BuktiPersyaratan::count());
        $this->assertSame([], Storage::disk('private')->allFiles());
    }

    public function test_type_path_traversal_ditolak_tidak_jadi_nama_folder(): void
    {
        $response = $this->actingAs($this->user)->postJson(
            route('bukti.persyaratan.store'),
            ['type' => ['../../public'], 'file' => [$this->pdf()]]
        );

        $response->assertStatus(422)->assertJsonValidationErrors('type.0');
        $this->assertSame([], Storage::disk('private')->allFiles());
    }

    public function test_type_di_luar_whitelist_ditolak_pada_update(): void
    {
        $response = $this->actingAs($this->user)->patchJson(
            route('bukti.persyaratan.update'),
            ['type' => ['ktp', 'bukan_type'], 'file' => [$this->pdf(), $this->pdf()]]
        );

        $response->assertStatus(422)->assertJsonValidationErrors('type.1');
        $this->assertSame(0, BuktiPersyaratan::count());
        $this->assertSame([], Storage::disk('private')->allFiles());
    }

    public function test_type_duplikat_ditolak(): void
    {
        $response = $this->actingAs($this->user)->postJson(
            route('bukti.persyaratan.store'),
            ['type' => ['ktp', 'ktp'], 'file' => [$this->pdf(), $this->pdf()]]
        );

        $response->assertStatus(422);
        $this->assertSame(0, BuktiPersyaratan::count());
    }

    public function test_store_menyimpan_file_dengan_nama_acak_di_disk_private(): void
    {
        $response = $this->actingAs($this->user)->post(
            route('bukti.persyaratan.store'),
            $this->payload($this->semuaType([
                'ktp' => $this->pdf('ktp-saya-asli.pdf'),
                'cv' => $this->pdf('cv-saya-asli.pdf'),
            ]))
        );

        $response->assertRedirect('dashboard');

        // Perilaku lama dipertahankan: satu record per type, path null bila tidak diunggah
        $this->assertSame(5, BuktiPersyaratan::where('user_id', $this->user->id)->count());
        $this->assertNull(BuktiPersyaratan::where('type', 'ijazah')->first()->path);

        $ktp = BuktiPersyaratan::where('type', 'ktp')->first();
        $this->assertStringStartsWith('bukti_persyaratan/ktp/', $ktp->path);
        $this->assertStringNotContainsString('ktp-saya-asli', $ktp->path);
        Storage::disk('private')->assertExists($ktp->path);

        $cv = BuktiPersyaratan::where('type', 'cv')->first();
        $this->assertStringStartsWith('bukti_persyaratan/cv/', $cv->path);
        Storage::disk('private')->assertExists($cv->path);

        $this->assertCount(2, Storage::disk('private')->allFiles());
    }

    public function test_store_dua_kali_tidak_membuat_record_ganda(): void
    {
        $this->actingAs($this->user)->post(route('bukti.persyaratan.store'), $this->payload($this->semuaType([
            'ktp' => $this->pdf(),
        ])));
        $this->actingAs($this->user)->post(route('bukti.persyaratan.store'), $this->payload($this->semuaType([
            'ktp' => $this->pdf(),
        ])));

        $this->assertSame(5, BuktiPersyaratan::where('user_id', $this->user->id)->count());
        // file lama dari submit pertama tidak tertinggal sebagai yatim
        $this->assertCount(1, Storage::disk('private')->allFiles());
    }

    public function test_update_mengganti_file_dan_menghapus_file_lama(): void
    {
        $this->actingAs($this->user)->post(route('bukti.persyaratan.store'), $this->payload($this->semuaType([
            'ktp' => $this->pdf(),
            'cv' => $this->pdf(),
        ])));
        $ktpLama = BuktiPersyaratan::where('type', 'ktp')->first()->path;
        $cvLama = BuktiPersyaratan::where('type', 'cv')->first()->path;

        $response = $this->actingAs($this->user)->patch(
            route('bukti.persyaratan.update'),
            $this->payload($this->semuaType(['ktp' => $this->pdf('ktp-baru.pdf')]))
        );

        $response->assertRedirect('dashboard');

        $ktpBaru = BuktiPersyaratan::where('type', 'ktp')->first()->path;
        $this->assertNotSame($ktpLama, $ktpBaru);
        Storage::disk('private')->assertMissing($ktpLama);
        Storage::disk('private')->assertExists($ktpBaru);

        // type lain yang tidak diunggah ulang tidak tersentuh
        $this->assertSame($cvLama, BuktiPersyaratan::where('type', 'cv')->first()->path);
        Storage::disk('private')->assertExists($cvLama);

        $this->assertSame(5, BuktiPersyaratan::where('user_id', $this->user->id)->count());
        $this->assertCount(2, Storage::disk('private')->allFiles());
    }

    public function test_update_tidak_bergantung_pada_urutan_record_di_database(): void
    {
        // Record sengaja dibuat dengan urutan terbalik dari urutan input di form,
        // dan salah satu type belum punya record sama sekali (data lama).
        Storage::disk('private')->put('bukti_persyaratan/cv/lama_cv.pdf', 'cv');
        Storage::disk('private')->put('bukti_persyaratan/ktp/lama_ktp.pdf', 'ktp');
        BuktiPersyaratan::create(['user_id' => $this->user->id, 'type' => 'cv', 'path' => 'bukti_persyaratan/cv/lama_cv.pdf']);
        BuktiPersyaratan::create(['user_id' => $this->user->id, 'type' => 'ktp', 'path' => 'bukti_persyaratan/ktp/lama_ktp.pdf']);

        $response = $this->actingAs($this->user)->patch(
            route('bukti.persyaratan.update'),
            $this->payload($this->semuaType(['ktp' => $this->pdf(), 'ijazah' => $this->pdf()]))
        );

        $response->assertRedirect('dashboard');

        // hanya file ktp lama yang dihapus; cv lama (indeks 0 di DB) harus tetap ada
        Storage::disk('private')->assertMissing('bukti_persyaratan/ktp/lama_ktp.pdf');
        Storage::disk('private')->assertExists('bukti_persyaratan/cv/lama_cv.pdf');

        $this->assertSame('bukti_persyaratan/cv/lama_cv.pdf', BuktiPersyaratan::where('type', 'cv')->first()->path);
        $this->assertStringStartsWith('bukti_persyaratan/ktp/', BuktiPersyaratan::where('type', 'ktp')->first()->path);
        $this->assertNotSame('bukti_persyaratan/ktp/lama_ktp.pdf', BuktiPersyaratan::where('type', 'ktp')->first()->path);
        // type yang belum punya record dibuat (tidak error 500)
        $this->assertStringStartsWith('bukti_persyaratan/ijazah/', BuktiPersyaratan::where('type', 'ijazah')->first()->path);
        $this->assertSame(1, BuktiPersyaratan::where('user_id', $this->user->id)->where('type', 'ktp')->count());
    }

    public function test_file_lama_format_legacy_ikut_terhapus_saat_diganti(): void
    {
        // Format path lama: bukti_persyaratan/<type>/<timestamp>_<hash>
        $pathLama = 'bukti_persyaratan/foto/20240101120000_abcdef123456.png';
        Storage::disk('private')->put($pathLama, 'lama');
        BuktiPersyaratan::create(['user_id' => $this->user->id, 'type' => 'foto', 'path' => $pathLama]);

        $this->actingAs($this->user)->patch(
            route('bukti.persyaratan.update'),
            $this->payload(['foto' => UploadedFile::fake()->image('foto.png', 100, 100)])
        )->assertRedirect('dashboard');

        Storage::disk('private')->assertMissing($pathLama);
        $this->assertCount(1, Storage::disk('private')->allFiles());
    }

    public function test_update_tidak_menyentuh_berkas_user_lain(): void
    {
        $lain = User::factory()->create();
        $pathLain = 'bukti_persyaratan/ktp/milik_lain.pdf';
        Storage::disk('private')->put($pathLain, 'lain');
        $recordLain = BuktiPersyaratan::create(['user_id' => $lain->id, 'type' => 'ktp', 'path' => $pathLain]);

        $this->actingAs($this->user)->patch(
            route('bukti.persyaratan.update'),
            $this->payload(['ktp' => $this->pdf()])
        )->assertRedirect('dashboard');

        Storage::disk('private')->assertExists($pathLain);
        $this->assertSame($pathLain, $recordLain->fresh()->path);
    }

    public function test_file_terlalu_besar_atau_mime_salah_ditolak_422(): void
    {
        $besar = UploadedFile::fake()->create('besar.pdf', 2048, 'application/pdf');
        $this->actingAs($this->user)
            ->postJson(route('bukti.persyaratan.store'), ['type' => ['ktp'], 'file' => [$besar]])
            ->assertStatus(422)->assertJsonValidationErrors('file.0');

        $php = UploadedFile::fake()->create('shell.php', 1, 'application/x-php');
        $this->actingAs($this->user)
            ->postJson(route('bukti.persyaratan.store'), ['type' => ['ktp'], 'file' => [$php]])
            ->assertStatus(422)->assertJsonValidationErrors('file.0');

        $this->assertSame(0, BuktiPersyaratan::count());
        $this->assertSame([], Storage::disk('private')->allFiles());
    }

    public function test_halaman_edit_tampil_walau_record_lebih_sedikit_dari_jenis_berkas(): void
    {
        BuktiPersyaratan::create(['user_id' => $this->user->id, 'type' => 'cv', 'path' => 'bukti_persyaratan/cv/x.pdf']);

        $this->actingAs($this->user)
            ->get(route('bukti.persyaratan'))
            ->assertOk();
    }

    public function test_tamu_tidak_bisa_mengunggah(): void
    {
        $this->post(route('bukti.persyaratan.store'), $this->payload(['ktp' => $this->pdf()]))
            ->assertRedirect(route('login'));

        $this->assertSame(0, BuktiPersyaratan::count());
    }
}
