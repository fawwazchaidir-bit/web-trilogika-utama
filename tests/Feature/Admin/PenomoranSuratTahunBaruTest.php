<?php

use App\Models\Surat;
use App\Models\User;
use App\Services\SuratService;
use Carbon\Carbon;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

/**
 * S5: penomoran surat otomatis menghitung nomor terakhir dari tahun created_at, padahal tahun pada
 * nomor berasal dari tanggal_surat. Di pergantian tahun, draf yang dibuat Desember tetapi bertanggal
 * Januari membuat surat Januari berikutnya ikut bernomor 001 dan bentrok di unique nomor_surat.
 * Sekarang nomor terakhir dihitung per tipe dan per tahun tanggal_surat (juga nomor berakhiran /tahun).
 */
function psPayload(array $lain = []): array
{
    return array_merge([
        'tipe' => 'external', 'perihal' => 'Penawaran Kerja Sama', 'tanggal_surat' => '2027-01-02',
        'tujuan_nama' => 'Bapak Uji', 'isi_surat' => '<p>Isi surat</p>',
        'penandatangan_nama' => 'CEO', 'penandatangan_jabatan' => 'Direktur',
    ], $lain);
}

/** Surat yang sudah terbit (nomor sudah ada), dengan tanggal surat dan waktu dibuat yang bisa diatur. */
function psSuratTerbit(string $nomor, string $tanggalSurat, string $dibuat, string $tipe = 'external'): Surat
{
    return Surat::forceCreate(array_merge(psPayload(['tipe' => $tipe, 'tanggal_surat' => $tanggalSurat]), [
        'nomor_surat' => $nomor, 'uuid' => (string) Str::uuid(), 'status' => 'published',
        'created_by' => User::factory()->create()->id, 'created_at' => $dibuat, 'updated_at' => $dibuat,
    ]));
}

beforeEach(function () {
    Storage::fake('public');
    // Ekstensi imagick (pembuat PNG QR) tidak terpasang di lingkungan test: hanya QR yang ditiru,
    // seluruh penomoran dan alur publish memakai kode asli.
    $this->partialMock(SuratService::class, function ($mock) {
        $mock->shouldReceive('generateQRCode')->andReturnUsing(function (string $uuid) {
            Storage::disk('public')->put($path = "qrcodes/surat_{$uuid}.png", 'png-uji');

            return $path;
        });
    });
    foreach (['super-admin', 'admin'] as $role) {
        Role::findOrCreate($role);
    }
    $this->superAdmin = User::factory()->create();
    $this->superAdmin->assignRole('super-admin');
    $this->adminBiasa = User::factory()->create();
    $this->adminBiasa->assignRole('admin');

    // Buat draf lewat form admin, lalu terbitkan lewat tombol Publish super-admin: jalur nyata.
    $this->buatDraf = function (array $lain = []): Surat {
        $this->actingAs($this->adminBiasa)->post(route('admin.surat.store'), psPayload($lain))->assertSessionHasNoErrors();

        return Surat::latest('id')->firstOrFail();
    };
    $this->terbitkan = fn (Surat $surat) => $this->actingAs($this->superAdmin)->post(route('admin.surat.publish', $surat->id));
});

afterEach(fn () => $this->travelBack());

test('S5: surat A dibuat 28 Des 2026 bertanggal 2 Jan 2027, surat B dibuat 5 Jan 2027 mendapat nomor 002', function () {
    $this->travelTo(Carbon::parse('2026-12-28 09:00:00'));
    $a = ($this->buatDraf)(['tanggal_surat' => '2027-01-02']);
    ($this->terbitkan)($a)->assertSessionHas('success');
    expect($a->fresh()->nomor_surat)->toBe('001/TE-EKS/I/2027');

    $this->travelTo(Carbon::parse('2027-01-05 09:00:00'));
    $b = ($this->buatDraf)(['tanggal_surat' => '2027-01-05']);
    ($this->terbitkan)($b)->assertSessionHas('success')->assertSessionMissing('error');

    expect($b->fresh())
        ->nomor_surat->toBe('002/TE-EKS/I/2027')
        ->status->toBe('published');
});

test('S5: surat pertama tahun baru mulai dari 001 dan tidak menghitung surat tahun lama', function () {
    psSuratTerbit('007/TE-EKS/XII/2026', '2026-12-20', '2026-12-20 10:00:00');

    $this->travelTo(Carbon::parse('2027-01-04 09:00:00'));
    $baru = ($this->buatDraf)(['tanggal_surat' => '2027-01-04']);
    ($this->terbitkan)($baru)->assertSessionMissing('error');

    expect($baru->fresh()->nomor_surat)->toBe('001/TE-EKS/I/2027');
});

test('S5: draf dibuat Januari tetapi bertanggal Desember melanjutkan urutan tahun lama tanpa bentrok', function () {
    // 004 dibuat pada Januari 2027 tetapi bertanggal Desember 2026: dulu tidak terhitung di tahun 2026.
    psSuratTerbit('003/TE-EKS/XII/2026', '2026-12-20', '2026-12-20 10:00:00');
    psSuratTerbit('004/TE-EKS/XII/2026', '2026-12-30', '2027-01-02 10:00:00');

    $this->travelTo(Carbon::parse('2027-01-03 09:00:00'));
    $draf = ($this->buatDraf)(['tanggal_surat' => '2026-12-31']);
    ($this->terbitkan)($draf)->assertSessionHas('success')->assertSessionMissing('error');

    expect($draf->fresh()->nomor_surat)->toBe('005/TE-EKS/XII/2026');
});

test('S5: tipe internal dan external dinomori terpisah', function () {
    psSuratTerbit('004/TE-EKS/I/2027', '2027-01-03', '2027-01-03 10:00:00', 'external');

    $this->travelTo(Carbon::parse('2027-01-05 09:00:00'));
    $internal = ($this->buatDraf)(['tipe' => 'internal', 'tanggal_surat' => '2027-01-05']);
    ($this->terbitkan)($internal)->assertSessionMissing('error');

    expect($internal->fresh()->nomor_surat)->toBe('001/TE-INT/I/2027');
});

test('S5: nomor berakhiran tahun yang sama ikut dihitung walau tanggal_surat-nya tahun lain', function () {
    // Pengaman: data lama yang tanggalnya tidak sejalan dengan nomornya tidak boleh diulang.
    psSuratTerbit('009/TE-EKS/I/2027', '2026-12-31', '2026-12-31 10:00:00');

    $draf = ($this->buatDraf)(['tanggal_surat' => '2027-01-05']);
    ($this->terbitkan)($draf)->assertSessionMissing('error');

    expect($draf->fresh()->nomor_surat)->toBe('010/TE-EKS/I/2027');
});

test('S5: nomor berformat lain tetapi bertanggal tahun yang sama tetap dihitung', function () {
    // Nomor lama tanpa akhiran /tahun: hanya tanggal_surat yang menunjukkan tahunnya (dibuat Desember, bertanggal Januari).
    psSuratTerbit('015/MANUAL', '2027-01-03', '2026-12-30 10:00:00');

    $draf = ($this->buatDraf)(['tanggal_surat' => '2027-01-05']);
    ($this->terbitkan)($draf)->assertSessionMissing('error');

    expect($draf->fresh()->nomor_surat)->toBe('016/TE-EKS/I/2027');
});

test('S5: pratinjau nomor (check-nomor) memakai hitungan yang sama dengan publish', function () {
    $this->travelTo(Carbon::parse('2026-12-28 09:00:00'));
    ($this->terbitkan)(($this->buatDraf)(['tanggal_surat' => '2027-01-02']));

    $this->travelTo(Carbon::parse('2027-01-05 09:00:00'));
    $this->actingAs($this->adminBiasa)
        ->postJson(route('admin.surat.check-nomor'), ['tipe' => 'external', 'tanggal_surat' => '2027-01-05'])
        ->assertOk()
        ->assertJson(['nomor' => '002/TE-EKS/I/2027', 'available' => true, 'is_auto' => true]);
});

test('S5: nomor manual yang sudah terpakai gagal dengan pesan jelas, draf tetap draft, tanpa QR yatim', function () {
    psSuratTerbit('005/TE-EKS/I/2027', '2027-01-03', '2027-01-03 10:00:00');
    $draf = ($this->buatDraf)(['tanggal_surat' => '2027-01-10', 'custom_number' => '5']);

    ($this->terbitkan)($draf)
        ->assertSessionHas('error', fn ($pesan) => str_contains($pesan, '005/TE-EKS/I/2027') && str_contains($pesan, 'sudah dipakai'))
        ->assertSessionMissing('success');

    expect($draf->fresh())
        ->status->toBe('draft')
        ->nomor_surat->toBeNull()
        ->uuid->toBeNull();
    expect(Storage::disk('public')->allFiles('qrcodes'))->toBe([]);
});

test('S5: nomor otomatis yang bentrok karena dua publish bersamaan memberi pesan jelas dan QR dibersihkan', function () {
    $draf = ($this->buatDraf)(['tanggal_surat' => '2027-01-05']);

    // Surat lain mengambil nomor yang sama tepat sebelum draf ini menyimpan nomornya.
    Surat::updating(function (Surat $surat) {
        if ($surat->isDirty('nomor_surat')) {
            DB::table('surats')->insert(array_merge(
                Arr::only(psPayload(['tanggal_surat' => '2027-01-05']), ['tipe', 'perihal', 'tanggal_surat', 'tujuan_nama', 'isi_surat', 'penandatangan_nama', 'penandatangan_jabatan']),
                ['nomor_surat' => $surat->nomor_surat, 'created_by' => $surat->created_by, 'status' => 'published']
            ));
        }
    });

    ($this->terbitkan)($draf)
        ->assertSessionHas('error', fn ($pesan) => str_contains($pesan, '001/TE-EKS/I/2027') && str_contains($pesan, 'bentrok'))
        ->assertSessionMissing('success');

    expect($draf->fresh())->status->toBe('draft')->nomor_surat->toBeNull();
    expect(Storage::disk('public')->allFiles('qrcodes'))->toBe([]);
});

test('S5: menerbitkan surat yang sudah terbit memberi pesan jelas', function () {
    $draf = ($this->buatDraf)(['tanggal_surat' => '2027-01-05']);
    ($this->terbitkan)($draf)->assertSessionHas('success');
    $nomor = $draf->fresh()->nomor_surat;

    ($this->terbitkan)($draf)->assertSessionHas('error', 'Surat sudah dipublish sebelumnya.');

    expect($draf->fresh()->nomor_surat)->toBe($nomor);
});
