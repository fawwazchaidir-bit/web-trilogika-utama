<?php

use App\Models\Peserta;
use App\Models\Program;
use App\Models\ProgramSchedule;
use App\Models\Schema as SchemaModel;
use App\Models\SertifikatKompetensi;
use App\Models\User;
use App\Services\SertifikatService;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Grammars\MySqlGrammar;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;

/**
 * S6: sertifikat kompetensi mencetak durasi dari batch PERTAMA program untuk semua peserta, dan error 500
 * (preview dan unduh PDF) bila program tanpa jadwal sedangkan skemanya memakai JPL. Sekarang batch dipilih
 * saat pengajuan (kolom program_schedule_id, seperti e_sertifs), fallback ke batch pertama, dan view
 * tahan terhadap jadwal kosong.
 */
function bskProgram(string $slug = 'program-batch'): Program
{
    return Program::create([
        'title' => 'Program Batch', 'slug' => $slug, 'link' => $slug, 'harga' => 1000000, 'harga_dp' => 0,
        'content' => 'isi', 'image' => 'i.jpg', 'rundown' => 'r.jpg', 'status' => 'active',
    ]);
}

function bskJadwal(Program $program, string $mulai, string $selesai): ProgramSchedule
{
    return ProgramSchedule::create([
        'program_id' => $program->id, 'start_time' => $mulai, 'end_time' => $selesai, 'quota' => 10, 'status' => 'open',
    ]);
}

function bskSertifikat(Program $program, ?ProgramSchedule $jadwal = null, bool $useJpl = true): SertifikatKompetensi
{
    $skema = SchemaModel::create(['jenis' => 'KKNI', 'nomor' => 'SKM-'.uniqid(), 'judul' => 'Skema Batch', 'status' => 'active', 'use_jpl' => $useJpl]);
    $peserta = Peserta::unguarded(fn () => Peserta::create(['nama' => 'Peserta Batch', 'email' => uniqid().'@example.test', 'alamat' => 'Jl. Uji 1']));

    return SertifikatKompetensi::create([
        'peserta_id' => $peserta->id, 'program_id' => $program->id, 'program_schedule_id' => $jadwal?->id,
        'schema_id' => $skema->id, 'status' => 'draft', 'predikat' => 'KOMPETEN', 'predikat_en' => 'COMPETENT',
    ]);
}

/** Teks durasi seperti yang dicetak view (helper yang sama), supaya test tidak bergantung pada locale. */
function bskDurasi(ProgramSchedule $jadwal): string
{
    return format_duration($jadwal->start_time, $jadwal->end_time);
}

beforeEach(function () {
    foreach (['super-admin', 'admin'] as $role) {
        Role::findOrCreate($role);
    }
    $this->admin = User::factory()->create();
    $this->admin->assignRole('admin');

    // Dua batch beda bulan: batch 1 dibuat lebih dulu (id lebih kecil), batch 2 dipilih peserta.
    $this->program = bskProgram();
    $this->batch1 = bskJadwal($this->program, '2026-01-05 08:00:00', '2026-01-09 17:00:00');
    $this->batch2 = bskJadwal($this->program, '2026-03-02 08:00:00', '2026-03-06 17:00:00');
});

test('S6: preview dan PDF memakai tanggal batch yang dipilih, bukan batch pertama program', function () {
    $sertifikat = bskSertifikat($this->program, $this->batch2);

    $this->actingAs($this->admin)
        ->get(route('admin.sertifikat-kompetensi.preview', $sertifikat->id))
        ->assertOk()
        ->assertSee(bskDurasi($this->batch2), false)
        ->assertDontSee(bskDurasi($this->batch1), false);

    $data = app(SertifikatService::class)->getSertifikatKompetensiData($sertifikat->id) + ['is_pdf' => true];
    $html = view('certificates.sertif-kompetensi-pdf', $data)->render();
    expect($html)->toContain(bskDurasi($this->batch2))->not->toContain(bskDurasi($this->batch1));

    $this->actingAs($this->admin)
        ->get(route('admin.sertifikat-kompetensi.download', $sertifikat->id))
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf');
});

test('S6: tanpa pilihan batch memakai batch pertama program (perilaku lama)', function () {
    $sertifikat = bskSertifikat($this->program, null);

    $this->actingAs($this->admin)
        ->get(route('admin.sertifikat-kompetensi.preview', $sertifikat->id))
        ->assertOk()
        ->assertSee(bskDurasi($this->batch1), false)
        ->assertDontSee(bskDurasi($this->batch2), false);
});

test('S6: program tanpa jadwal dengan skema use_jpl tidak lagi error 500 di preview, detail, dan unduh PDF', function () {
    $tanpaJadwal = bskProgram('program-tanpa-jadwal');
    $sertifikat = bskSertifikat($tanpaJadwal, null, true);

    $this->actingAs($this->admin)
        ->get(route('admin.sertifikat-kompetensi.preview', $sertifikat->id))
        ->assertOk()
        ->assertSee('Durasi', false);

    $this->actingAs($this->admin)
        ->get(route('admin.sertifikat-kompetensi.show', $sertifikat->id))
        ->assertOk();

    $this->actingAs($this->admin)
        ->get(route('admin.sertifikat-kompetensi.download', $sertifikat->id))
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf');
});

test('S6: batch terpilih yang kemudian dihapus (soft delete) tetap tercetak', function () {
    $sertifikat = bskSertifikat($this->program, $this->batch2);
    $this->batch2->delete();

    $this->actingAs($this->admin)
        ->get(route('admin.sertifikat-kompetensi.preview', $sertifikat->id))
        ->assertOk()
        ->assertSee(bskDurasi($this->batch2), false);
});

test('S6: batch milik program lain (program diubah setelah pengajuan) diabaikan, fallback ke batch pertama program', function () {
    $programLain = bskProgram('program-lain');
    $batchLain = bskJadwal($programLain, '2026-06-01 08:00:00', '2026-06-05 17:00:00');
    $sertifikat = bskSertifikat($this->program, $batchLain);

    $this->actingAs($this->admin)
        ->get(route('admin.sertifikat-kompetensi.preview', $sertifikat->id))
        ->assertOk()
        ->assertSee(bskDurasi($this->batch1), false)
        ->assertDontSee(bskDurasi($batchLain), false);
});

test('S6: pengajuan menyimpan batch yang dipilih, dan tetap bisa tanpa batch', function () {
    $skema = SchemaModel::create(['jenis' => 'KKNI', 'nomor' => 'SKM-P', 'judul' => 'Skema Pengajuan', 'status' => 'active']);
    $peserta = Peserta::unguarded(fn () => Peserta::create(['nama' => 'Peserta Ajuan', 'email' => 'ajuan@example.test', 'alamat' => 'Jl. Uji 2']));
    $dasar = ['peserta_id' => $peserta->id, 'program_id' => $this->program->id, 'schema_id' => $skema->id, 'predikat' => 'KOMPETEN', 'predikat_en' => 'COMPETENT'];

    $this->actingAs($this->admin)
        ->postJson(route('admin.sertifikat-kompetensi.store'), $dasar + ['program_schedule_id' => $this->batch2->id])
        ->assertOk()->assertJson(['success' => true]);
    expect(SertifikatKompetensi::latest('id')->first()->program_schedule_id)->toBe($this->batch2->id);

    $this->actingAs($this->admin)
        ->postJson(route('admin.sertifikat-kompetensi.store'), $dasar + ['program_schedule_id' => ''])
        ->assertOk();
    expect(SertifikatKompetensi::latest('id')->first()->program_schedule_id)->toBeNull();
});

test('S6: pengajuan dengan batch milik program lain ditolak 422 dan tidak menyimpan apa pun', function () {
    $programLain = bskProgram('program-lain-2');
    $batchLain = bskJadwal($programLain, '2026-06-01 08:00:00', '2026-06-05 17:00:00');
    $skema = SchemaModel::create(['jenis' => 'KKNI', 'nomor' => 'SKM-Q', 'judul' => 'Skema Tolak', 'status' => 'active']);
    $peserta = Peserta::unguarded(fn () => Peserta::create(['nama' => 'Peserta Tolak', 'email' => 'tolak@example.test', 'alamat' => 'Jl. Uji 3']));

    $this->actingAs($this->admin)
        ->postJson(route('admin.sertifikat-kompetensi.store'), [
            'peserta_id' => $peserta->id, 'program_id' => $this->program->id, 'schema_id' => $skema->id,
            'predikat' => 'KOMPETEN', 'predikat_en' => 'COMPETENT', 'program_schedule_id' => $batchLain->id,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('program_schedule_id');

    expect(SertifikatKompetensi::count())->toBe(0);
});

test('S6: modal pengajuan sertifikat kompetensi menyediakan pilihan batch', function () {
    $html = $this->actingAs($this->admin)->get(route('admin.peserta.index'))->assertOk()->getContent();

    expect($html)
        ->toContain('id="sertif_kompetensi_program_schedule_id"')
        ->and(substr_count($html, 'name="program_schedule_id"'))->toBe(2); // e-sertifikat dan kompetensi
});

test('S6: migrasi menambah kolom program_schedule_id nullable dan idempoten', function () {
    $migrasi = require base_path('database/migrations/2026_12_08_140000_add_program_schedule_id_to_sertifikat_kompetensis_table.php');

    expect(Schema::hasColumn('sertifikat_kompetensis', 'program_schedule_id'))->toBeTrue();

    $migrasi->down();
    expect(Schema::hasColumn('sertifikat_kompetensis', 'program_schedule_id'))->toBeFalse();

    $migrasi->up();
    $migrasi->up(); // kedua kali: dilewati, tanpa error
    expect(Schema::hasColumn('sertifikat_kompetensis', 'program_schedule_id'))->toBeTrue();
});

test('S6: SQL MySQL migrasi menambah kolom nullable dengan FK on delete set null', function () {
    $migrasi = require base_path('database/migrations/2026_12_08_140000_add_program_schedule_id_to_sertifikat_kompetensis_table.php');
    $blueprint = new Blueprint('sertifikat_kompetensis');
    $migrasi->definisikan($blueprint);

    $sql = implode("\n", $blueprint->toSql(new MySqlConnection(fn () => null), new MySqlGrammar));

    expect($sql)
        ->toContain('alter table `sertifikat_kompetensis` add `program_schedule_id` bigint unsigned null after `program_id`')
        ->toContain('add constraint `sertifikat_kompetensis_program_schedule_id_foreign` foreign key (`program_schedule_id`) references `program_schedules` (`id`) on delete set null');
});
