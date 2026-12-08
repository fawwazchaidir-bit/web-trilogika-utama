<?php

use App\Models\Surat;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

/**
 * S4: surat yang sudah terbit (published) sudah dikirim ke mitra dan QR-nya dipakai verifikasi publik,
 * jadi hanya super-admin yang boleh menghapusnya. Draft tetap boleh dihapus admin biasa.
 * Pola sama dengan HapusSertifikatTerbitTest.
 */
function hsuBuatSurat(string $status, int $pembuatId): Surat
{
    $atribut = [
        'tipe' => 'external', 'perihal' => 'Penawaran Kerja Sama', 'tanggal_surat' => '2026-12-01',
        'tujuan_nama' => 'Bapak Uji', 'isi_surat' => '<p>Isi surat</p>',
        'penandatangan_nama' => 'CEO', 'penandatangan_jabatan' => 'Direktur',
        'status' => $status, 'created_by' => $pembuatId,
    ];

    if ($status === 'published') {
        $uuid = (string) Str::uuid();
        $atribut += [
            'nomor_surat' => '001/TE-EKS/XII/2026', 'uuid' => $uuid, 'qr_code_path' => "qrcodes/surat_{$uuid}.png",
        ];
    }

    return Surat::create($atribut);
}

beforeEach(function () {
    foreach (['super-admin', 'admin'] as $role) {
        Role::findOrCreate($role);
    }
    $this->superAdmin = User::factory()->create();
    $this->superAdmin->assignRole('super-admin');
    $this->adminBiasa = User::factory()->create();
    $this->adminBiasa->assignRole('admin');
});

test('S4: admin biasa menghapus surat terbit ditolak 403 dan surat serta QR-nya tetap ada', function () {
    Storage::fake('public');
    $surat = hsuBuatSurat('published', $this->adminBiasa->id);
    Storage::disk('public')->put($surat->qr_code_path, 'png');

    $this->actingAs($this->adminBiasa)
        ->delete(route('admin.surat.destroy', $surat->id))
        ->assertForbidden();

    expect(Surat::find($surat->id))->not->toBeNull();
    Storage::disk('public')->assertExists($surat->qr_code_path);
});

test('S4: super-admin boleh menghapus surat terbit', function () {
    Storage::fake('public');
    $surat = hsuBuatSurat('published', $this->adminBiasa->id);
    Storage::disk('public')->put($surat->qr_code_path, 'png');

    $this->actingAs($this->superAdmin)
        ->delete(route('admin.surat.destroy', $surat->id))
        ->assertRedirect(route('admin.surat.index'));

    expect(Surat::find($surat->id))->toBeNull();
    Storage::disk('public')->assertMissing($surat->qr_code_path);
});

test('S4: admin biasa tetap boleh menghapus surat draft', function () {
    $surat = hsuBuatSurat('draft', $this->adminBiasa->id);

    $this->actingAs($this->adminBiasa)
        ->delete(route('admin.surat.destroy', $surat->id))
        ->assertRedirect(route('admin.surat.index'));

    expect(Surat::find($surat->id))->toBeNull();
});

test('S4: tombol hapus surat terbit disembunyikan untuk admin biasa, tampil untuk super-admin dan untuk draft', function () {
    $terbit = hsuBuatSurat('published', $this->adminBiasa->id);
    $draft = hsuBuatSurat('draft', $this->adminBiasa->id);

    // Aksi dirender lewat DataTables (halaman daftar surat), bukan partial lepas, supaya terbukti di jalur nyata.
    $aksi = fn (User $user) => collect(
        $this->actingAs($user)->getJson(route('admin.surat.index'), ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()->json('data')
    )->mapWithKeys(fn ($baris) => [$baris['DT_RowIndex'] => $baris['action']]);

    // Urutan baris default DataTables tidak dijamin; cari baris lewat id pada URL aksi.
    $cari = fn ($aksiPerBaris, Surat $surat) => $aksiPerBaris->first(fn ($html) => str_contains($html, route('admin.surat.show', $surat->id)))
        ?? throw new RuntimeException("Baris aksi surat {$surat->id} tidak ditemukan di DataTables");

    $untukAdmin = $aksi($this->adminBiasa);
    expect($cari($untukAdmin, $terbit))->not->toContain('bi-trash')
        ->and($cari($untukAdmin, $draft))->toContain('bi-trash');

    $untukSuperAdmin = $aksi($this->superAdmin);
    expect($cari($untukSuperAdmin, $terbit))->toContain('bi-trash')
        ->and($cari($untukSuperAdmin, $draft))->toContain('bi-trash');
});

test('S4: kegagalan menghapus surat draft tetap memberi pesan umum, bukan 403', function () {
    $surat = hsuBuatSurat('draft', $this->adminBiasa->id);
    Surat::deleting(function () {
        throw new RuntimeException('SQLSTATE[HY000]: rahasia-internal');
    });

    $this->actingAs($this->adminBiasa)
        ->delete(route('admin.surat.destroy', $surat->id))
        ->assertSessionHas('error', 'Gagal menghapus surat. Silakan coba lagi.');
});
