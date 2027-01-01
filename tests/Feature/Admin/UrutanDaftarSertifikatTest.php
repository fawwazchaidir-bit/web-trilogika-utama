<?php

use App\Models\ESertif;
use App\Models\Peserta;
use App\Models\Program;
use App\Models\Schema;
use App\Models\SertifikatKompetensi;
use App\Models\User;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

/**
 * Daftar sertifikat (e-sertifikat dan sertifikat kompetensi): draft pengajuan yang menunggu ACC
 * super-admin harus tampil di halaman PERTAMA, bukan terdorong ke halaman paling belakang.
 *
 * Akar masalah: urutan bawaan tabel adalah "No. Sertifikat" menurun, sedangkan draft belum punya nomor
 * (NULL, nomor baru dibuat saat diterbitkan). NULL dianggap nilai terkecil sehingga pada urutan menurun
 * semua draft jatuh paling akhir.
 */
function urutanBahan(): array
{
    $program = Program::unguarded(fn () => Program::firstOrCreate(['link' => 'program-urutan'], [
        'title' => 'Program Urutan', 'harga' => 1000000, 'content' => 'isi', 'status' => 'active',
    ]));
    $schema = Schema::unguarded(fn () => Schema::firstOrCreate(['nomor' => 'SKM-URUT'], ['jenis' => 'KKNI', 'judul' => 'Skema Urutan']));
    $peserta = Peserta::unguarded(fn () => Peserta::firstOrCreate(['email' => 'urutan@example.test'], ['nama' => 'Peserta Urutan', 'alamat' => 'Jl. Uji 1']));

    return [$peserta, $program, $schema];
}

function urutanBuat(string $kelas, string $status, ?string $nomor = null, string $namaPeserta = 'Peserta Urutan'): ESertif|SertifikatKompetensi
{
    [$peserta, $program, $schema] = urutanBahan();
    if ($namaPeserta !== 'Peserta Urutan') {
        $peserta = Peserta::unguarded(fn () => Peserta::firstOrCreate(['email' => Str::slug($namaPeserta).'@example.test'], ['nama' => $namaPeserta, 'alamat' => 'Jl. Uji 2']));
    }

    $attr = ['peserta_id' => $peserta->id, 'program_id' => $program->id, 'schema_id' => $schema->id, 'status' => $status];
    if ($kelas === ESertif::class) {
        $attr += ['predikat' => 'KOMPETEN', 'predikat_en' => 'COMPETENT'];
    }
    if ($status === 'published') {
        $attr += ['uuid' => (string) Str::uuid(), 'no_sertifikat' => $nomor ?? 'No. 00001', 'tanggal_terbit' => '2026-01-01'];
    }

    return $kelas::unguarded(fn () => $kelas::create($attr));
}

/** Persis parameter yang dikirim DataTables dari halaman (kolom dan urutan bawaan di view). */
function urutanDaftar(string $kelas, array $urut = [['column' => 1, 'dir' => 'desc']], int $mulai = 0, int $panjang = 10, bool $tanpaUrut = false): array
{
    $kolom = [
        ['data' => 'DT_RowIndex', 'name' => 'DT_RowIndex', 'searchable' => 'false', 'orderable' => 'false'],
        ['data' => 'no_sertifikat', 'name' => 'no_sertifikat', 'searchable' => 'true', 'orderable' => 'true'],
        ['data' => 'peserta_nama', 'name' => 'peserta.nama', 'searchable' => 'true', 'orderable' => 'true'],
        ['data' => 'schema_judul', 'name' => 'schema.judul', 'searchable' => 'true', 'orderable' => 'true'],
        ['data' => 'status', 'name' => 'status', 'searchable' => 'true', 'orderable' => 'true'],
        ['data' => 'action', 'name' => 'action', 'searchable' => 'false', 'orderable' => 'false'],
    ];
    $param = ['draw' => 1, 'start' => $mulai, 'length' => $panjang, 'columns' => $kolom, 'search' => ['value' => '', 'regex' => 'false']];
    if (! $tanpaUrut) {
        $param['order'] = $urut;
    }

    $rute = $kelas === ESertif::class ? 'admin.esertif.index' : 'admin.sertifikat-kompetensi.index';

    app()->forgetInstance('datatables.request');
    app()->forgetInstance('datatables');

    $res = test()->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'])
        ->get(route($rute).'?'.http_build_query($param));
    $res->assertOk();

    return $res->json();
}

/** Ringkas satu baris: [no_sertifikat atau 'DRAFT', nama peserta]. */
function urutanBaris(array $json): array
{
    return array_map(fn ($r) => str_contains($r['status'], 'Draft') ? 'DRAFT' : $r['no_sertifikat'], $json['data']);
}

beforeEach(function () {
    foreach (['super-admin', 'admin'] as $role) {
        Role::findOrCreate($role);
    }
    $this->admin = User::factory()->create();
    $this->admin->assignRole('admin');
    $this->actingAs($this->admin);
});

dataset('jenis sertifikat', [
    'e-sertifikat' => [ESertif::class],
    'sertifikat kompetensi' => [SertifikatKompetensi::class],
]);

test('draft pengajuan terbaru tampil di baris pertama halaman pertama pada urutan bawaan, bukan di halaman belakang', function (string $kelas) {
    foreach (range(1, 12) as $i) {
        urutanBuat($kelas, 'published', sprintf('No. %05d', $i));
    }
    $draft = urutanBuat($kelas, 'draft');   // diajukan paling akhir

    $json = urutanDaftar($kelas);

    expect($json['recordsTotal'])->toBe(13)
        ->and(count($json['data']))->toBe(10)
        ->and(urutanBaris($json)[0])->toBe('DRAFT')
        // baris pertama memang draft yang baru diajukan (tombol aksinya menunjuk ke id-nya)
        ->and($json['data'][0]['action'])->toContain('/'.$draft->id);
})->with('jenis sertifikat');

test('beberapa draft: semua di depan, yang paling baru diajukan paling atas; sertifikat terbit menyusul menurut nomor menurun', function (string $kelas) {
    urutanBuat($kelas, 'published', 'No. 00001');
    $draftLama = urutanBuat($kelas, 'draft', null, 'Draft Lama');
    urutanBuat($kelas, 'published', 'No. 00003');
    $draftBaru = urutanBuat($kelas, 'draft', null, 'Draft Baru');
    urutanBuat($kelas, 'published', 'No. 00002');

    $json = urutanDaftar($kelas);

    expect(urutanBaris($json))->toBe(['DRAFT', 'DRAFT', 'No. 00003', 'No. 00002', 'No. 00001'])
        ->and($json['data'][0]['peserta_nama'])->toBe('Draft Baru')
        ->and($json['data'][1]['peserta_nama'])->toBe('Draft Lama');
    // id draft baru memang lebih besar: urutan memakai waktu pengajuan, bukan kebetulan
    expect($draftBaru->id)->toBeGreaterThan($draftLama->id);
})->with('jenis sertifikat');

test('urutan menaik pada kolom nomor juga tidak menyembunyikan draft di halaman belakang', function (string $kelas) {
    foreach (range(1, 12) as $i) {
        urutanBuat($kelas, 'published', sprintf('No. %05d', $i));
    }
    urutanBuat($kelas, 'draft');

    $json = urutanDaftar($kelas, [['column' => 1, 'dir' => 'asc']]);

    expect(urutanBaris($json)[0])->toBe('DRAFT')
        ->and(urutanBaris($json)[1])->toBe('No. 00001');
})->with('jenis sertifikat');

test('tanpa parameter urutan (mis. tabel tanpa order awal) draft tetap di depan', function (string $kelas) {
    foreach (range(1, 12) as $i) {
        urutanBuat($kelas, 'published', sprintf('No. %05d', $i));
    }
    urutanBuat($kelas, 'draft');

    $json = urutanDaftar($kelas, [], 0, 10, true);

    expect(urutanBaris($json)[0])->toBe('DRAFT')
        ->and(urutanBaris($json)[1])->toBe('No. 00012');
})->with('jenis sertifikat');

test('setelah draft di-ACC (terbit, bernomor) ia tidak lagi dipaku di atas dan mengikuti nomornya', function (string $kelas) {
    foreach (range(1, 3) as $i) {
        urutanBuat($kelas, 'published', sprintf('No. %05d', $i));
    }
    $draft = urutanBuat($kelas, 'draft');
    expect(urutanBaris(urutanDaftar($kelas))[0])->toBe('DRAFT');

    $kelas::unguarded(fn () => $draft->update([
        'status' => 'published', 'uuid' => (string) Str::uuid(), 'no_sertifikat' => 'No. 00004', 'tanggal_terbit' => '2026-02-01',
    ]));

    expect(urutanBaris(urutanDaftar($kelas)))->toBe(['No. 00004', 'No. 00003', 'No. 00002', 'No. 00001']);
})->with('jenis sertifikat');

test('mengurutkan kolom lain tetap menurut pilihan admin (draft tidak dipaksa ke atas)', function (string $kelas) {
    urutanBuat($kelas, 'published', 'No. 00001', 'Citra');
    urutanBuat($kelas, 'draft', null, 'Dewi');
    urutanBuat($kelas, 'published', 'No. 00002', 'Andi');

    $json = urutanDaftar($kelas, [['column' => 2, 'dir' => 'asc']]);

    expect(array_column($json['data'], 'peserta_nama'))->toBe(['Andi', 'Citra', 'Dewi']);
})->with('jenis sertifikat');

test('halaman kedua tetap konsisten: draft tidak muncul ganda atau hilang antar halaman', function (string $kelas) {
    foreach (range(1, 12) as $i) {
        urutanBuat($kelas, 'published', sprintf('No. %05d', $i));
    }
    urutanBuat($kelas, 'draft');
    urutanBuat($kelas, 'draft', null, 'Draft Kedua');

    $h1 = urutanBaris(urutanDaftar($kelas, mulai: 0, panjang: 5));
    $h2 = urutanBaris(urutanDaftar($kelas, mulai: 5, panjang: 5));
    $h3 = urutanBaris(urutanDaftar($kelas, mulai: 10, panjang: 5));

    expect(array_merge($h1, $h2, $h3))->toBe(['DRAFT', 'DRAFT', 'No. 00012', 'No. 00011', 'No. 00010', 'No. 00009', 'No. 00008', 'No. 00007', 'No. 00006', 'No. 00005', 'No. 00004', 'No. 00003', 'No. 00002', 'No. 00001']);
})->with('jenis sertifikat');

test('klik header Status mengurutkan: menaik draft dulu, menurun terbit dulu (sebelumnya tidak mengurutkan sama sekali)', function (string $kelas) {
    foreach (range(1, 4) as $i) {
        urutanBuat($kelas, 'published', sprintf('No. %05d', $i));
    }
    urutanBuat($kelas, 'draft', null, 'Draft Satu');
    urutanBuat($kelas, 'draft', null, 'Draft Dua');

    expect(urutanBaris(urutanDaftar($kelas, [['column' => 4, 'dir' => 'asc']])))
        ->toBe(['DRAFT', 'DRAFT', 'No. 00004', 'No. 00003', 'No. 00002', 'No. 00001'])
        ->and(urutanBaris(urutanDaftar($kelas, [['column' => 4, 'dir' => 'desc']])))
        ->toBe(['No. 00004', 'No. 00003', 'No. 00002', 'No. 00001', 'DRAFT', 'DRAFT']);
})->with('jenis sertifikat');

test('urutan majemuk dengan kolom relasi (JOIN) tidak error: kolom status/id/nomor tidak ambigu', function (string $kelas) {
    urutanBuat($kelas, 'published', 'No. 00001', 'Citra');
    urutanBuat($kelas, 'draft', null, 'Dewi');
    urutanBuat($kelas, 'published', 'No. 00002', 'Andi');
    urutanBuat($kelas, 'draft', null, 'Budi');

    // Peserta menaik lalu No. Sertifikat menurun (shift-klik): peserta menjadi urutan utama
    $a = urutanDaftar($kelas, [['column' => 2, 'dir' => 'asc'], ['column' => 1, 'dir' => 'desc']]);
    expect(array_column($a['data'], 'peserta_nama'))->toBe(['Andi', 'Budi', 'Citra', 'Dewi']);

    // Skema menurun lalu No. Sertifikat menaik: skema sama semua, jadi urutan nomor (draft dulu) yang menentukan
    $b = urutanDaftar($kelas, [['column' => 3, 'dir' => 'desc'], ['column' => 1, 'dir' => 'asc']]);
    expect(urutanBaris($b)[0])->toBe('DRAFT')->and(urutanBaris($b)[1])->toBe('DRAFT')
        ->and(array_slice(urutanBaris($b), 2))->toBe(['No. 00001', 'No. 00002']);
})->with('jenis sertifikat');
