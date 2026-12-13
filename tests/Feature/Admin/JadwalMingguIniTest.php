<?php

use App\Actions\Program\CreateDefaultSchedule;
use App\Models\PesanProgram;
use App\Models\Program;
use App\Models\ProgramSchedule;
use App\Models\User;
use App\Support\DashboardMetrics;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Spatie\Permission\Models\Role;

/**
 * Widget "Program Minggu Ini" di dashboard: yang tampil adalah kelas yang sungguh berlangsung pekan ini.
 *
 * Akar masalah: program LMS mendapat jadwal bawaan "Self-Paced" (mulai saat dibuat, berlaku 10 tahun, status open)
 * yang tumpang-tindih dengan SETIAP pekan. Daftar diurutkan menurut waktu mulai dan dibatasi 5 baris, jadi jadwal
 * self-paced lama mengisi semua baris dan kelas yang sungguh berlangsung pekan ini tidak pernah tampil.
 *
 * Waktu dibekukan Selasa 15 Des 2026 10:00 WIB (minggu berjalan: Senin 14 s.d. Minggu 20 Des).
 */
beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-15 10:00:00', 'Asia/Jakarta'));
    Cache::flush();

    foreach (['super-admin', 'admin', 'alumni', 'guest'] as $role) {
        Role::findOrCreate($role);
    }
    $this->admin = User::factory()->create();
    $this->admin->assignRole('admin');
});

afterEach(function () {
    Carbon::setTestNow();
});

function jmProgram(string $judul): Program
{
    static $urut = 0;
    $urut++;

    return Program::unguarded(fn () => Program::create([
        'title' => $judul, 'harga' => 500000, 'content' => 'x', 'status' => 'active', 'link' => 'jm-'.$urut,
    ]));
}

function jmJadwal(Program $program, string $mulai, ?string $selesai, string $status = 'open', ?string $catatan = null): ProgramSchedule
{
    return ProgramSchedule::create([
        'program_id' => $program->id, 'status' => $status, 'quota' => 20,
        'start_time' => $mulai, 'end_time' => $selesai, 'notes' => $catatan,
    ]);
}

/** Jadwal bawaan LMS, persis seperti yang dibuat aplikasi (dibuat "sekarang" pada tanggal tertentu). */
function jmSelfPaced(string $judul, string $dibuat): ProgramSchedule
{
    Carbon::setTestNow(Carbon::parse($dibuat, 'Asia/Jakarta'));
    $program = jmProgram($judul);
    app(CreateDefaultSchedule::class)->handle($program);
    Carbon::setTestNow(Carbon::parse('2026-12-15 10:00:00', 'Asia/Jakarta'));

    return $program->schedules()->firstOrFail();
}

function jmJudul(): array
{
    return DashboardMetrics::jadwalMingguIni()->map(fn ($j) => $j->program->title)->all();
}

test('kelas minggu ini tetap tampil walau banyak program self-paced LMS yang lebih dulu dibuat', function () {
    foreach (range(1, 8) as $i) {
        jmSelfPaced("LMS Mandiri $i", '2026-11-0'.min($i, 9).' 08:00:00');
    }
    $kelas = jmProgram('Kelas Tatap Muka');
    jmJadwal($kelas, '2026-12-16 09:00:00', '2026-12-17 16:00:00');

    expect(jmJudul())->toBe(['Kelas Tatap Muka']);
});

test('jadwal bawaan LMS dikenali sebagai self-paced, dan jadwal kelas biasa tidak', function () {
    $mandiri = jmSelfPaced('LMS Bawaan', '2026-12-01 08:00:00');
    $kelas = jmJadwal(jmProgram('Kelas A'), '2026-12-16 09:00:00', '2026-12-17 16:00:00');

    expect($mandiri->isSelfPaced())->toBeTrue()
        ->and($mandiri->notes)->toBe(ProgramSchedule::CATATAN_SELF_PACED)
        ->and($kelas->isSelfPaced())->toBeFalse();
});

test('self-paced tetap dikenali walau catatan dihapus (rentang panjang) atau tanggal akhir dipersingkat (catatan self-paced)', function () {
    $tanpaCatatan = jmJadwal(jmProgram('Panjang'), '2026-01-01 00:00:00', '2030-01-01 00:00:00');
    $dipersingkat = jmJadwal(jmProgram('Dipersingkat'), '2026-12-01 00:00:00', '2027-02-01 00:00:00', 'open', ProgramSchedule::CATATAN_SELF_PACED);

    expect($tanpaCatatan->isSelfPaced())->toBeTrue()
        ->and($dipersingkat->isSelfPaced())->toBeTrue()
        ->and(jmJudul())->toBe([]);
});

test('batas rentang kelas berjadwal: 366 hari masih kelas, lebih dari itu dianggap mandiri', function () {
    $tepat = jmJadwal(jmProgram('Satu Tahun Penuh'), '2026-06-01 00:00:00', '2027-06-02 00:00:00');   // 366 hari
    $lebih = jmJadwal(jmProgram('Lebih Setahun'), '2026-06-01 00:00:00', '2027-06-03 00:00:00');      // 367 hari
    $enamBulan = jmJadwal(jmProgram('Enam Bulan'), '2026-10-01 00:00:00', '2027-03-31 00:00:00');

    expect($tepat->isSelfPaced())->toBeFalse()
        ->and($lebih->isSelfPaced())->toBeTrue()
        ->and($enamBulan->isSelfPaced())->toBeFalse()
        ->and(jmJudul())->toBe(['Satu Tahun Penuh', 'Enam Bulan']);
});

test('syarat tumpang-tindih dengan minggu berjalan: batas Senin 00:00 sampai Minggu 23:59:59', function () {
    jmJadwal(jmProgram('Selesai Minggu Lalu'), '2026-12-10 09:00:00', '2026-12-13 23:59:59');
    jmJadwal(jmProgram('Mulai Minggu Depan'), '2026-12-21 00:00:00', '2026-12-22 16:00:00');
    jmJadwal(jmProgram('Berakhir Senin Pagi'), '2026-12-10 09:00:00', '2026-12-14 08:00:00');
    jmJadwal(jmProgram('Mulai Minggu Malam'), '2026-12-20 20:00:00', '2026-12-22 16:00:00');
    jmJadwal(jmProgram('Melintasi Seluruh Minggu'), '2026-12-01 09:00:00', '2026-12-31 16:00:00');
    jmJadwal(jmProgram('Tanpa Tanggal Akhir'), '2026-12-17 09:00:00', null);

    expect(jmJudul())->toBe(['Melintasi Seluruh Minggu', 'Berakhir Senin Pagi', 'Tanpa Tanggal Akhir', 'Mulai Minggu Malam']);
});

test('hanya status open dan closed; draft dan done tidak tampil', function () {
    foreach (['draft', 'open', 'closed', 'done'] as $status) {
        jmJadwal(jmProgram("Status $status"), '2026-12-16 09:00:00', '2026-12-17 16:00:00', $status);
    }

    expect(jmJudul())->toBe(['Status open', 'Status closed']);
});

test('jadwal milik program yang sudah dihapus tidak tampil sebagai baris "-"', function () {
    $hidup = jmProgram('Program Hidup');
    $mati = jmProgram('Program Dihapus');
    jmJadwal($hidup, '2026-12-16 09:00:00', '2026-12-17 16:00:00');
    jmJadwal($mati, '2026-12-16 10:00:00', '2026-12-17 16:00:00');
    $mati->delete();

    expect(jmJudul())->toBe(['Program Hidup']);
});

test('jumlah peserta lunas dan gratis per jadwal tetap benar setelah penyaringan', function () {
    $mandiri = jmSelfPaced('LMS Mandiri', '2026-11-01 08:00:00');
    $kelas = jmJadwal(jmProgram('Kelas Berpeserta'), '2026-12-16 09:00:00', '2026-12-17 16:00:00');

    foreach ([['status' => 'paid_full'], ['status' => 'paid_full'], ['status' => 'process_full']] as $i => $atribut) {
        PesanProgram::unguarded(fn () => PesanProgram::create($atribut + [
            'id_program' => $kelas->program_id, 'program_schedule_id' => $kelas->id,
            'nama' => 'Peserta '.$i, 'email' => "jm$i@example.test", 'no_hp' => '0812000'.$i,
            'tempat_lahir' => 'Bandung', 'tgl_lahir' => '1995-03-04', 'jenis_kelamin' => 'Perempuan',
            'alamat_ktp' => 'Jl. KTP 1', 'alamat_domisili' => 'Jl. Domisili 2', 'pendidikan' => 'S1',
            'harga' => 500000, 'admin_fee' => 0, 'paid_at' => $atribut['status'] === 'paid_full' ? now() : null,
        ]));
    }

    $hasil = DashboardMetrics::jadwalMingguIni();

    expect($hasil)->toHaveCount(1)
        ->and($hasil[0]->id)->toBe($kelas->id)
        ->and($hasil[0]->peserta_lunas)->toBe(2)
        ->and($hasil[0]->peserta_gratis)->toBe(0)
        ->and($mandiri->isSelfPaced())->toBeTrue();
});

test('dashboard: lebih dari 5 jadwal diringkas "+N jadwal lainnya", self-paced tidak tampil', function () {
    foreach (range(1, 3) as $i) {
        jmSelfPaced("LMS Mandiri $i", '2026-11-0'.$i.' 08:00:00');
    }
    foreach (range(1, 7) as $i) {
        jmJadwal(jmProgram("Kelas Nyata $i"), '2026-12-1'.(3 + $i % 5).' 09:00:00', '2026-12-18 16:00:00');
    }

    $res = $this->actingAs($this->admin)->get(route('dashboard'))->assertOk();
    $teks = preg_replace('/\s+/', ' ', strip_tags($res->getContent()));

    expect($res->viewData('programsThisWeek'))->toHaveCount(7)
        ->and($teks)->toContain('+2 jadwal lainnya minggu ini')
        ->and($teks)->not->toContain('LMS Mandiri')
        ->and(substr_count($teks, 'Kelas Nyata'))->toBe(5);
});

test('dashboard: tepat 5 jadwal tidak menampilkan petunjuk "lainnya"; tanpa kelas tampil pesan kosong yang menjelaskan', function () {
    $res = $this->actingAs($this->admin)->get(route('dashboard'))->assertOk();
    expect(preg_replace('/\s+/', ' ', strip_tags($res->getContent())))
        ->toContain('Tidak ada kelas berjadwal minggu ini')->toContain('belajar mandiri');

    foreach (range(1, 5) as $i) {
        jmJadwal(jmProgram("Kelas Lima $i"), '2026-12-16 09:00:00', '2026-12-17 16:00:00');
    }
    $res = $this->actingAs($this->admin)->get(route('dashboard'))->assertOk();
    expect(preg_replace('/\s+/', ' ', strip_tags($res->getContent())))->not->toContain('jadwal lainnya minggu ini');
});
