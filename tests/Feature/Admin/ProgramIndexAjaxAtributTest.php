<?php

namespace Tests\Feature\Admin;

use App\Models\Program;
use App\Models\ProgramSchedule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Respons ajax daftar program admin hanya boleh memuat kunci yang dipakai tabel
 * (resources/views/programs/index.blade.php), bukan seluruh atribut model Program
 * (konten, kurikulum, harga, meta SEO, dsb.).
 */
class ProgramIndexAjaxAtributTest extends TestCase
{
    use RefreshDatabase;

    /** Kunci respons: kolom data di view + DT_RowIndex + action, ditambah id (dipertahankan karena dibaca test lain) */
    private const KUNCI_UI = ['id', 'DT_RowIndex', 'title', 'created_at', 'jadwal_info', 'status', 'image', 'action'];

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['super-admin', 'admin'] as $nama) {
            Role::findOrCreate($nama);
        }
        $this->admin = User::factory()->create();
        $this->admin->assignRole('admin');
    }

    private function program(array $atribut = []): Program
    {
        return Program::create(array_merge([
            'title' => 'Program Uji', 'harga' => 1000000, 'harga_dp' => 250000,
            'content' => '<p>Konten panjang rahasia</p>', 'status' => 'active', 'image' => 'a.jpg',
            'link' => 'program-uji-'.uniqid(), 'harga_diskon' => 900000, 'tipe_pelaksanaan' => 'hybrid',
            'rundown' => 'rd.jpg', 'kurikulum' => ['Bab 1' => ['Materi']], 'content_images' => ['x.jpg'],
            'meta_title' => 'Meta judul', 'meta_description' => 'Meta deskripsi', 'meta_keywords' => 'a,b',
            'meta_pixel_id' => '12345', 'lms_course_id' => 77,
        ], $atribut));
    }

    private function jadwal(Program $program): ProgramSchedule
    {
        return ProgramSchedule::create([
            'program_id' => $program->id, 'start_time' => '2026-04-10 09:00:00',
            'end_time' => '2026-04-11 09:00:00', 'quota' => 5, 'status' => 'open',
        ]);
    }

    private function ajax(array $params = [])
    {
        $this->app->forgetInstance('datatables.request');
        $this->app->forgetInstance('datatables');

        return $this->actingAs($this->admin)
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'])
            ->get(route('admin.program.index', $params));
    }

    public function test_kunci_yang_dipakai_tabel_tetap_ada_dengan_nilai_yang_sama(): void
    {
        $program = $this->program();
        $this->jadwal($program);
        $program->forceFill(['created_at' => '2026-03-05 10:00:00'])->save();

        $baris = $this->ajax()->assertOk()->json('data.0');

        foreach (self::KUNCI_UI as $kunci) {
            $this->assertArrayHasKey($kunci, $baris);
        }
        $this->assertSame(1, $baris['DT_RowIndex']);
        $this->assertSame('Program Uji', $baris['title']);
        $this->assertSame('05-03-2026', $baris['created_at']);
        $this->assertSame('<span class="badge bg-success">Active</span>', $baris['status']);
        $this->assertSame('a.jpg', $baris['image']);
        $this->assertSame('<span class="badge bg-info">1 Jadwal</span><br><small>10 Apr 2026</small>', $baris['jadwal_info']);
        $this->assertStringContainsString('deleteProgram('.$program->id.')', $baris['action']);
        $this->assertStringContainsString(route('admin.program.edit', $program->id), $baris['action']);
    }

    public function test_atribut_model_yang_tidak_dipakai_tabel_tidak_ikut_di_respons(): void
    {
        $this->jadwal($this->program());

        $respons = $this->ajax()->assertOk();
        $baris = $respons->json('data.0');

        $this->assertEqualsCanonicalizing(self::KUNCI_UI, array_keys($baris));

        // Tidak ada nilai sensitif/bernilai besar yang bocor di mana pun dalam respons
        foreach (['Konten panjang rahasia', 'Meta deskripsi', 'Bab 1', '900000', 'rd.jpg', 'program-uji-'] as $rahasia) {
            $this->assertStringNotContainsString($rahasia, $respons->getContent());
        }
    }

    public function test_pencarian_pengurutan_dan_paging_tetap_bekerja_dengan_kolom_terbatas(): void
    {
        foreach (['Beta', 'Alfa', 'Gamma', 'Delta', 'Epsilon'] as $judul) {
            $this->program(['title' => $judul]);
        }

        $kolom = [
            ['data' => 'DT_RowIndex', 'name' => 'DT_RowIndex', 'orderable' => 'false', 'searchable' => 'false'],
            ['data' => 'title', 'name' => 'title', 'orderable' => 'true', 'searchable' => 'true'],
            ['data' => 'created_at', 'name' => 'created_at', 'orderable' => 'true', 'searchable' => 'true'],
            ['data' => 'status', 'name' => 'status', 'orderable' => 'true', 'searchable' => 'true'],
            ['data' => 'action', 'name' => 'action', 'orderable' => 'false', 'searchable' => 'false'],
        ];

        $judul = fn (array $json) => array_column($json['data'], 'title');

        $urut = $this->ajax(['columns' => $kolom, 'order' => [['column' => 1, 'dir' => 'asc']], 'start' => 1, 'length' => 2])->json();
        $this->assertSame(['Beta', 'Delta'], $judul($urut));
        $this->assertSame(5, $urut['recordsTotal']);
        $this->assertSame(5, $urut['recordsFiltered']);

        $cari = $this->ajax(['columns' => $kolom, 'search' => ['value' => 'lta']])->json();
        $this->assertSame(['Delta'], $judul($cari));
        $this->assertSame(1, $cari['recordsFiltered']);

        $cariStatus = $this->ajax(['columns' => $kolom, 'search' => ['value' => 'inactive']])->json();
        $this->assertSame([], $judul($cariStatus));
    }

    public function test_jadwal_dimuat_sekali_untuk_semua_baris(): void
    {
        foreach (range(1, 4) as $i) {
            $this->jadwal($this->program(['title' => "P$i"]));
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->ajax()->assertOk();
        $jadwal = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'program_schedules'));
        DB::disableQueryLog();

        $this->assertCount(1, $jadwal);
    }

    public function test_akses_tanpa_role_admin_tetap_ditolak(): void
    {
        $this->program();

        $this->getJson(route('admin.program.index'))->assertUnauthorized();

        $biasa = User::factory()->create();
        $this->actingAs($biasa)
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'])
            ->get(route('admin.program.index'))
            ->assertForbidden();
    }
}
