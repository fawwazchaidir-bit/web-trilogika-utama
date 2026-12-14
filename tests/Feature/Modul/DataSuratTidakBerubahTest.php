<?php

use App\Models\Surat;
use App\Support\FiturModul;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ModulFixtures as F;

/**
 * Butir 5 (data tidak berubah) dan butir 10 (menyalakan lagi: penomoran melanjutkan aturan S5, tidak reset, tidak
 * bentrok). Aturan penomoran ada di SuratService::nomorUrutTerakhir: nomor terbesar per tipe dan per tahun tanggal_surat
 * ditambah satu, dihitung saat PUBLISH; mematikan fitur tidak menyimpan hitungan apa pun sehingga tidak ada yang
 * perlu dipulihkan.
 */
beforeEach(function () {
    F::tiruQr();
    $this->superAdmin = F::superAdmin();
    $this->admin = F::admin();
});

/** Seluruh isi tabel surats (semua kolom, termasuk updated_at), urut id. */
function fmSnapshotSurat(): array
{
    return DB::table('surats')->orderBy('id')->get()->map(fn ($baris) => (array) $baris)->all();
}

function fmDaftarQr(): array
{
    return collect(Storage::disk('public')->allFiles('qrcodes'))->sort()->values()->all();
}

test('butir 5: snapshot tabel surats dan berkas QR sebelum = sesudah mematikan, upaya ubah yang ditolak, dan menyalakan lagi', function () {
    F::surat('draft', ['perihal' => 'Draft A']);
    F::surat('draft', ['perihal' => 'Draft B']);
    F::surat('published', ['nomor_surat' => '001/TE-EKS/XII/2026']);
    F::surat('published', ['nomor_surat' => '002/TE-EKS/XII/2026']);
    $sebelum = fmSnapshotSurat();
    $qrSebelum = fmDaftarQr();
    expect($sebelum)->toHaveCount(4)->and($qrSebelum)->toHaveCount(2);

    // Mematikan lewat halaman Modul (jalur nyata), bukan lewat FiturModul langsung.
    $this->actingAs($this->superAdmin)
        ->post(route('admin.modul.update', 'surat'), ['aktif' => '0', 'alasan' => 'Surat dipindah ke Portal'])
        ->assertRedirect(route('admin.modul.index'));
    expect(FiturModul::aktif('surat'))->toBeFalse();

    // Selama nonaktif: semua upaya ubah oleh admin dan super-admin ditolak, dan membuka arsip tidak mengubah apa pun.
    $draft = Surat::where('perihal', 'Draft A')->firstOrFail();
    $terbit = Surat::where('nomor_surat', '001/TE-EKS/XII/2026')->firstOrFail();
    foreach ([$this->admin, $this->superAdmin] as $pengguna) {
        $this->actingAs($pengguna);
        $this->post(route('admin.surat.store'), F::payload())->assertRedirect(route('dashboard'));
        $this->put(route('admin.surat.update', $draft->id), F::payload(['perihal' => 'Diubah']))->assertRedirect(route('dashboard'));
        $this->delete(route('admin.surat.destroy', $draft->id))->assertRedirect(route('dashboard'));
        $this->delete(route('admin.surat.destroy', $terbit->id))->assertRedirect(route('dashboard'));
        $this->post(route('admin.surat.publish', $draft->id))->assertRedirect(route('dashboard'));
    }
    $this->actingAs($this->superAdmin)->get(route('admin.surat.show', $terbit->id))->assertOk();
    expect(fmSnapshotSurat())->toBe($sebelum)->and(fmDaftarQr())->toBe($qrSebelum);

    $this->actingAs($this->superAdmin)
        ->post(route('admin.modul.update', 'surat'), ['aktif' => '1'])
        ->assertRedirect(route('admin.modul.index'));
    expect(FiturModul::aktif('surat'))->toBeTrue();

    expect(fmSnapshotSurat())->toBe($sebelum)->and(fmDaftarQr())->toBe($qrSebelum);
});

test('butir 10: setelah menyala lagi admin bisa membuat dan super-admin menerbitkan; nomor melanjutkan, tidak reset, tidak bentrok', function () {
    F::surat('published', ['nomor_surat' => '003/TE-EKS/XII/2026', 'tanggal_surat' => '2026-12-05']);
    F::surat('published', ['nomor_surat' => '004/TE-EKS/XII/2026', 'tanggal_surat' => '2026-12-10']);
    $draft = F::surat('draft', ['tanggal_surat' => '2026-12-12']);

    FiturModul::atur('surat', false, $this->superAdmin, 'Uji');

    // Saat mati: draft yang sudah ada TIDAK bisa diterbitkan, dan tidak ada nomor yang terpakai.
    $this->actingAs($this->superAdmin)->post(route('admin.surat.publish', $draft->id))->assertRedirect(route('dashboard'));
    expect($draft->fresh())->nomor_surat->toBeNull()->status->toBe('draft');

    FiturModul::atur('surat', true, $this->superAdmin);

    // Pratinjau nomor (check-nomor) memakai hitungan yang sama dengan publish.
    $this->actingAs($this->admin)
        ->postJson(route('admin.surat.check-nomor'), ['tipe' => 'external', 'tanggal_surat' => '2026-12-14'])
        ->assertOk()
        ->assertJson(['nomor' => '005/TE-EKS/XII/2026', 'available' => true, 'is_auto' => true]);

    // Draft lama diterbitkan: nomor berikutnya, bukan 001.
    $this->actingAs($this->superAdmin)->post(route('admin.surat.publish', $draft->id))->assertSessionHas('success');
    expect($draft->fresh())->nomor_surat->toBe('005/TE-EKS/XII/2026')->status->toBe('published');

    // Draft baru lewat form admin, diterbitkan: nomor sesudahnya, tanpa bentrok.
    $this->actingAs($this->admin)->post(route('admin.surat.store'), F::payload(['tanggal_surat' => '2026-12-14']))
        ->assertSessionHasNoErrors();
    $baru = Surat::latest('id')->firstOrFail();
    $this->actingAs($this->superAdmin)->post(route('admin.surat.publish', $baru->id))->assertSessionHas('success')->assertSessionMissing('error');
    expect($baru->fresh())->nomor_surat->toBe('006/TE-EKS/XII/2026');

    // Tipe lain dinomori terpisah, seperti sebelum fitur ini ada.
    $this->actingAs($this->admin)->post(route('admin.surat.store'), F::payload(['tipe' => 'internal', 'tanggal_surat' => '2026-12-14']));
    $internal = Surat::latest('id')->firstOrFail();
    $this->actingAs($this->superAdmin)->post(route('admin.surat.publish', $internal->id));
    expect($internal->fresh()->nomor_surat)->toBe('001/TE-INT/XII/2026');

    // Semua nomor unik.
    $nomor = Surat::whereNotNull('nomor_surat')->pluck('nomor_surat');
    expect($nomor->unique())->toHaveCount($nomor->count());
});

test('butir 10: bolak-balik mati-nyala berkali-kali tidak menggeser penomoran', function () {
    F::surat('published', ['nomor_surat' => '009/TE-EKS/XII/2026']);

    foreach (range(1, 3) as $putaran) {
        FiturModul::atur('surat', false, $this->superAdmin, "Putaran {$putaran}");
        FiturModul::atur('surat', true, $this->superAdmin);
    }

    $this->actingAs($this->admin)->post(route('admin.surat.store'), F::payload());
    $baru = Surat::latest('id')->firstOrFail();
    $this->actingAs($this->superAdmin)->post(route('admin.surat.publish', $baru->id))->assertSessionHas('success');

    expect($baru->fresh()->nomor_surat)->toBe('010/TE-EKS/XII/2026');
});
