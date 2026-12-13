<?php

use App\Models\Surat;
use App\Models\User;
use Spatie\Permission\Models\Role;

/**
 * Daftar Surat: draft yang menunggu publish super-admin harus tampil di halaman PERTAMA, bukan di halaman belakang.
 *
 * Akar masalah: urutan bawaan tabel "No. Surat" menurun, sedangkan draft belum punya nomor (NULL; nomor baru dibuat
 * saat dipublish) dan NULL dianggap nilai terkecil sehingga pada urutan menurun semua draft jatuh paling akhir.
 */
function suratBuat(string $status, ?string $nomor = null, string $tujuan = 'Bapak Uji'): Surat
{
    static $urut = 0;
    $urut++;

    return Surat::unguarded(fn () => Surat::create([
        'nomor_surat' => $status === 'published' ? ($nomor ?? sprintf('%03d/SRT/XII/2026', $urut)) : null,
        'tipe' => 'external', 'perihal' => 'Perihal Uji', 'tanggal_surat' => '2026-12-01',
        'tujuan_nama' => $tujuan, 'tujuan_perusahaan' => 'PT Uji', 'isi_surat' => '<p>Isi</p>',
        'penandatangan_nama' => 'Direktur', 'penandatangan_jabatan' => 'Direktur', 'status' => $status,
    ]));
}

/** Persis parameter yang dikirim DataTables dari halaman (kolom dan urutan bawaan di view). */
function suratDaftar(array $urut = [['column' => 1, 'dir' => 'desc']], int $mulai = 0, int $panjang = 10, bool $tanpaUrut = false): array
{
    $kolom = [
        ['data' => 'DT_RowIndex', 'name' => 'DT_RowIndex', 'searchable' => 'false', 'orderable' => 'false'],
        ['data' => 'nomor_surat', 'name' => 'nomor_surat', 'searchable' => 'true', 'orderable' => 'true'],
        ['data' => 'tipe', 'name' => 'tipe', 'searchable' => 'true', 'orderable' => 'true'],
        ['data' => 'perihal', 'name' => 'perihal', 'searchable' => 'true', 'orderable' => 'true'],
        ['data' => 'tujuan', 'name' => 'tujuan_nama', 'searchable' => 'true', 'orderable' => 'true'],
        ['data' => 'status', 'name' => 'status', 'searchable' => 'true', 'orderable' => 'true'],
        ['data' => 'action', 'name' => 'action', 'searchable' => 'false', 'orderable' => 'false'],
    ];
    $param = ['draw' => 1, 'start' => $mulai, 'length' => $panjang, 'columns' => $kolom, 'search' => ['value' => '', 'regex' => 'false']];
    if (! $tanpaUrut) {
        $param['order'] = $urut;
    }

    app()->forgetInstance('datatables.request');
    app()->forgetInstance('datatables');

    $res = test()->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'])
        ->get(route('admin.surat.index').'?'.http_build_query($param));
    $res->assertOk();

    return $res->json();
}

/** Ringkas satu baris: nomor surat atau 'DRAFT'. */
function suratBaris(array $json): array
{
    return array_map(fn ($r) => str_contains($r['status'], 'Draft') ? 'DRAFT' : $r['nomor_surat'], $json['data']);
}

beforeEach(function () {
    foreach (['super-admin', 'admin'] as $role) {
        Role::findOrCreate($role);
    }
    $this->admin = User::factory()->create();
    $this->admin->assignRole('admin');
    $this->actingAs($this->admin);
});

test('draft surat terbaru tampil di baris pertama halaman pertama pada urutan bawaan, bukan di halaman belakang', function () {
    foreach (range(1, 12) as $i) {
        suratBuat('published', sprintf('%03d/SRT/XII/2026', $i));
    }
    $draft = suratBuat('draft');   // dibuat paling akhir

    $json = suratDaftar();

    expect($json['recordsTotal'])->toBe(13)
        ->and(count($json['data']))->toBe(10)
        ->and(suratBaris($json)[0])->toBe('DRAFT')
        // baris pertama memang draft yang baru dibuat (tombol aksinya menunjuk ke id-nya)
        ->and($json['data'][0]['action'])->toContain('/'.$draft->id);
});

test('beberapa draft: semua di depan, yang paling baru paling atas; surat terbit menyusul menurut nomor menurun', function () {
    suratBuat('published', '001/SRT/XII/2026');
    $lama = suratBuat('draft', null, 'Draft Lama');
    suratBuat('published', '003/SRT/XII/2026');
    $baru = suratBuat('draft', null, 'Draft Baru');
    suratBuat('published', '002/SRT/XII/2026');

    $json = suratDaftar();

    expect(suratBaris($json))->toBe(['DRAFT', 'DRAFT', '003/SRT/XII/2026', '002/SRT/XII/2026', '001/SRT/XII/2026'])
        ->and($json['data'][0]['action'])->toContain('/'.$baru->id)
        ->and($json['data'][1]['action'])->toContain('/'.$lama->id)
        ->and($baru->id)->toBeGreaterThan($lama->id);
});

test('urutan menaik pada kolom nomor juga tidak menyembunyikan draft di halaman belakang', function () {
    foreach (range(1, 12) as $i) {
        suratBuat('published', sprintf('%03d/SRT/XII/2026', $i));
    }
    suratBuat('draft');

    $json = suratDaftar([['column' => 1, 'dir' => 'asc']]);

    expect(suratBaris($json)[0])->toBe('DRAFT')->and(suratBaris($json)[1])->toBe('001/SRT/XII/2026');
});

test('tanpa parameter urutan draft tetap di depan', function () {
    foreach (range(1, 12) as $i) {
        suratBuat('published', sprintf('%03d/SRT/XII/2026', $i));
    }
    suratBuat('draft');

    $json = suratDaftar([], 0, 10, true);

    expect(suratBaris($json)[0])->toBe('DRAFT')->and(suratBaris($json)[1])->toBe('012/SRT/XII/2026');
});

test('setelah draft dipublish (bernomor) ia tidak lagi dipaku di atas dan mengikuti nomornya', function () {
    foreach (range(1, 3) as $i) {
        suratBuat('published', sprintf('%03d/SRT/XII/2026', $i));
    }
    $draft = suratBuat('draft');
    expect(suratBaris(suratDaftar())[0])->toBe('DRAFT');

    Surat::unguarded(fn () => $draft->update(['status' => 'published', 'nomor_surat' => '004/SRT/XII/2026']));

    expect(suratBaris(suratDaftar()))->toBe(['004/SRT/XII/2026', '003/SRT/XII/2026', '002/SRT/XII/2026', '001/SRT/XII/2026']);
});

test('mengurutkan kolom lain (Tujuan) tetap menurut pilihan admin: draft tidak dipaksa ke atas', function () {
    suratBuat('published', '001/SRT/XII/2026', 'Citra');
    suratBuat('draft', null, 'Dewi');
    suratBuat('published', '002/SRT/XII/2026', 'Andi');

    $json = suratDaftar([['column' => 4, 'dir' => 'asc']]);

    expect(array_map(fn ($r) => str_starts_with(strip_tags($r['tujuan']), 'Andi') ? 'Andi' : (str_starts_with(strip_tags($r['tujuan']), 'Citra') ? 'Citra' : 'Dewi'), $json['data']))
        ->toBe(['Andi', 'Citra', 'Dewi']);
});

test('halaman berikutnya konsisten: draft tidak muncul ganda atau hilang antar halaman', function () {
    foreach (range(1, 12) as $i) {
        suratBuat('published', sprintf('%03d/SRT/XII/2026', $i));
    }
    suratBuat('draft');
    suratBuat('draft');

    $h1 = suratBaris(suratDaftar(mulai: 0, panjang: 5));
    $h2 = suratBaris(suratDaftar(mulai: 5, panjang: 5));
    $h3 = suratBaris(suratDaftar(mulai: 10, panjang: 5));

    expect(array_merge($h1, $h2, $h3))->toBe([
        'DRAFT', 'DRAFT', '012/SRT/XII/2026', '011/SRT/XII/2026', '010/SRT/XII/2026', '009/SRT/XII/2026', '008/SRT/XII/2026',
        '007/SRT/XII/2026', '006/SRT/XII/2026', '005/SRT/XII/2026', '004/SRT/XII/2026', '003/SRT/XII/2026', '002/SRT/XII/2026', '001/SRT/XII/2026',
    ]);
});

test('klik header Status mengurutkan: menaik draft dulu, menurun terbit dulu (sebelumnya tidak mengurutkan sama sekali)', function () {
    foreach (range(1, 4) as $i) {
        suratBuat('published', sprintf('%03d/SRT/XII/2026', $i));
    }
    suratBuat('draft');
    suratBuat('draft');

    expect(suratBaris(suratDaftar([['column' => 5, 'dir' => 'asc']])))
        ->toBe(['DRAFT', 'DRAFT', '004/SRT/XII/2026', '003/SRT/XII/2026', '002/SRT/XII/2026', '001/SRT/XII/2026'])
        ->and(suratBaris(suratDaftar([['column' => 5, 'dir' => 'desc']])))
        ->toBe(['004/SRT/XII/2026', '003/SRT/XII/2026', '002/SRT/XII/2026', '001/SRT/XII/2026', 'DRAFT', 'DRAFT']);
});
