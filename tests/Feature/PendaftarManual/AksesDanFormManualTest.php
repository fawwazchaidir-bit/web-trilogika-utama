<?php

use App\Http\Controllers\PesanProgramController;
use App\Models\PesanProgram;
use App\Models\User;
use App\Services\Payment\MidtransPaymentService;
use Illuminate\Support\Facades\DB;
use Tests\Support\ManualFixtures as M;
use Tests\Support\PembayaranFixtures as F;

/**
 * Butir 11 spesifikasi: tamu dan alumni tidak bisa membuka create/store. Ditambah isi form create menurut peran:
 * admin hanya jadwal terbuka tanpa bagian harga khusus, super-admin semua jadwal (tertutup diberi penanda) dan bagian D,
 * serta ?jenis=webinar yang menyaring ke kategori Webinar.
 */
beforeEach(function () {
    F::siapkanPeran();
    $this->admin = F::admin();
    $this->superAdmin = F::superAdmin();

    // Halaman detail pesanan online menyinkronkan ke Midtrans; di tes jangan sampai menyentuh jaringan.
    $this->partialMock(MidtransPaymentService::class, fn ($mock) => $mock->shouldReceive('fetchStatus')->andReturn(null));
});

function alumniUji(): User
{
    $user = User::factory()->create();
    $user->assignRole('alumni');

    return $user;
}

function siapkanKategoriWebinar(): int
{
    $id = PesanProgramController::WEBINAR_CATEGORY_ID;

    if (DB::table('categories')->where('slug', 'webinar')->exists()) {
        DB::table('categories')->where('slug', 'webinar')->update(['id' => $id]);
    } elseif (! DB::table('categories')->where('id', $id)->exists()) {
        DB::table('categories')->insert(['id' => $id, 'name' => 'Webinar', 'slug' => 'webinar', 'created_at' => now(), 'updated_at' => now()]);
    }

    return $id;
}

it('butir 11: tamu diarahkan ke login untuk create dan store, dan tidak ada pesanan yang dibuat', function () {
    $program = M::program();
    $jadwal = M::jadwal($program);

    $this->get(route('admin.pesan-program.create'))->assertRedirect(route('login'));
    $this->post(route('admin.pesan-program.store'), M::data($program, $jadwal))->assertRedirect(route('login'));

    expect(PesanProgram::query()->count())->toBe(0);
});

it('butir 11: alumni ditolak (403) untuk create dan store, dan tidak ada pesanan yang dibuat', function () {
    $program = M::program();
    $jadwal = M::jadwal($program);
    $alumni = alumniUji();

    $this->actingAs($alumni)->get(route('admin.pesan-program.create'))->assertForbidden();
    $this->actingAs($alumni)->post(route('admin.pesan-program.store'), M::data($program, $jadwal))->assertForbidden();

    expect(PesanProgram::query()->count())->toBe(0);
});

it('admin melihat form create tanpa bagian harga khusus; jadwalnya dimuat dari route json-schedules', function () {
    $program = M::program(['title' => 'Program Dengan Dua Jadwal']);
    M::jadwal($program, 'terbuka');
    M::jadwal($program, 'tutup');
    M::jadwal($program, 'lewat');

    $html = $this->actingAs($this->admin)->get(route('admin.pesan-program.create'))
        ->assertOk()
        ->assertSee('Tambah Pendaftar Manual')
        ->assertSee('Program Dengan Dua Jadwal')
        ->getContent();

    // Jadwal tidak dirender di halaman: browser memuatnya lewat route admin.program.schedules.json setelah program dipilih.
    expect($html)->not->toContain('Tertutup, input susulan</option>')
        ->and($html)->not->toContain('data-bagian-harga-khusus')
        ->and($html)->not->toContain('name="harga_khusus"')
        ->and($html)->toContain('name="id_program"')
        ->and($html)->toContain('name="program_schedule_id"')
        ->and($html)->toContain('name="metode_bayar_manual"')
        ->and($html)->toContain('name="bukti_bayar"')
        ->and($html)->toContain('?untuk=pendaftaran')
        ->and($html)->toContain(str_replace('/', '\\/', route('admin.program.schedules.json', ['program' => '__PROGRAM__'])));
});

it('json-schedules ?untuk=pendaftaran: admin hanya jadwal terbuka, super-admin semuanya dengan penanda tertutup', function () {
    $program = M::program();
    $terbuka = M::jadwal($program, 'terbuka');
    $tutup = M::jadwal($program, 'tutup');
    $lewat = M::jadwal($program, 'lewat');
    $url = route('admin.program.schedules.json', $program);

    $admin = $this->actingAs($this->admin)->getJson($url.'?untuk=pendaftaran')->assertOk()->json('data');
    expect(collect($admin)->pluck('id')->all())->toBe([$terbuka->id])
        ->and($admin[0]['tertutup'])->toBeFalse()
        ->and($admin[0]['label_waktu'])->toContain($terbuka->start_time->copy()->locale('id')->translatedFormat('d M Y H:i'));

    $super = collect($this->actingAs($this->superAdmin)->getJson($url.'?untuk=pendaftaran')->assertOk()->json('data'))->keyBy('id');
    expect($super->keys()->sort()->values()->all())->toBe(collect([$terbuka->id, $tutup->id, $lewat->id])->sort()->values()->all())
        ->and($super[$terbuka->id]['tertutup'])->toBeFalse()
        ->and($super[$tutup->id]['tertutup'])->toBeTrue()
        ->and($super[$lewat->id]['tertutup'])->toBeTrue();
});

it('json-schedules tanpa ?untuk tetap memuat semua jadwal bukan draft (halaman peserta tidak berubah), kini dengan penanda tertutup', function () {
    $program = M::program();
    $terbuka = M::jadwal($program, 'terbuka');
    $tutup = M::jadwal($program, 'tutup');

    $data = collect($this->actingAs($this->admin)->getJson(route('admin.program.schedules.json', $program))->assertOk()->json('data'))->keyBy('id');

    expect($data->keys()->sort()->values()->all())->toBe(collect([$terbuka->id, $tutup->id])->sort()->values()->all())
        ->and($data[$tutup->id])->toHaveKeys(['id', 'label', 'start_date', 'end_date', 'quota', 'tertutup']);
});

it('super-admin melihat bagian harga khusus di form create', function () {
    $program = M::program(['title' => 'Program Dengan Tiga Jadwal']);
    M::jadwal($program, 'terbuka');

    $html = $this->actingAs($this->superAdmin)->get(route('admin.pesan-program.create'))->assertOk()->getContent();

    expect($html)->toContain('data-bagian-harga-khusus')
        ->and($html)->toContain('name="harga_khusus"')
        ->and($html)->toContain('name="alasan_harga_khusus"')
        ->and($html)->toContain('id="pakai_harga_khusus"');
});

it('program nonaktif tidak ditawarkan di form', function () {
    $aktif = M::program(['title' => 'Program Aktif Tampil']);
    $mati = M::program(['title' => 'Program Mati Tersembunyi', 'status' => 'inactive']);
    M::jadwal($aktif);
    M::jadwal($mati);

    $this->actingAs($this->superAdmin)->get(route('admin.pesan-program.create'))
        ->assertSee('Program Aktif Tampil')
        ->assertDontSee('Program Mati Tersembunyi');
});

it('?jenis=webinar hanya menampilkan program kategori Webinar', function () {
    $kategori = siapkanKategoriWebinar();
    $webinar = M::program(['title' => 'Webinar Pajak Terbuka', 'category_id' => $kategori]);
    $pbk = M::program(['title' => 'Pelatihan PBK Reguler']);
    M::jadwal($webinar);
    M::jadwal($pbk);

    $this->actingAs($this->admin)->get(route('admin.pesan-program.create', ['jenis' => 'webinar']))
        ->assertOk()
        ->assertSee('Webinar Pajak Terbuka')
        ->assertDontSee('Pelatihan PBK Reguler');

    $this->actingAs($this->admin)->get(route('admin.pesan-program.create'))
        ->assertSee('Webinar Pajak Terbuka')
        ->assertSee('Pelatihan PBK Reguler');
});

it('route create tidak bentrok dengan show dan export', function () {
    $pesanan = F::pesanan();

    $this->actingAs($this->admin)->get('/admin/pesan-program/create')->assertOk()->assertSee('Tambah Pendaftar Manual');
    $this->actingAs($this->admin)->get('/admin/pesan-program/'.$pesanan->id)->assertOk();
    $this->actingAs($this->admin)->post('/admin/pesan-program/export', ['start_date' => '2026-01-01', 'end_date' => '2026-12-31'])->assertOk();
});

it('isian lama dan pesan galat dipulihkan saat validasi gagal', function () {
    $program = M::program();
    $jadwal = M::jadwal($program);

    $this->actingAs($this->admin)->from(route('admin.pesan-program.create'))
        ->post(route('admin.pesan-program.store'), M::data($program, $jadwal, ['nama' => 'Nama Tetap Muncul', 'email' => 'bukan-email']))
        ->assertRedirect(route('admin.pesan-program.create'))
        ->assertSessionHasErrors('email')
        ->assertSessionHasInput('nama', 'Nama Tetap Muncul');

    $this->actingAs($this->admin)->get(route('admin.pesan-program.create'))
        ->assertSee('Nama Tetap Muncul')
        ->assertSee('Pendaftar belum disimpan.');

    expect(PesanProgram::query()->count())->toBe(0);
});
