<?php

use App\Models\DataSertifikasi;
use App\Models\FbAds;
use App\Models\FbMessage;
use App\Models\Schema as SkemaSertifikasi;
use App\Models\User;
use Spatie\Permission\Models\Role;

/**
 * R16: FbMessageController::updateStatus dan DataSertifikasiController::updateStatus memakai find()
 * lalu langsung memakai hasilnya, sehingga id yang tidak ada berakhir 500 (null). Harus 404.
 * Status DataSertifikasi juga divalidasi terhadap daftar status yang sah.
 */
beforeEach(function () {
    foreach (['super-admin', 'admin', 'guest', 'alumni'] as $nama) {
        Role::findOrCreate($nama);
    }
    $this->adminR16 = User::factory()->create();
    $this->adminR16->assignRole('admin');
});

function r16Pesan(): FbMessage
{
    $iklan = FbAds::create(['title' => 'Iklan Uji', 'price' => 1000, 'image' => 'x.jpg', 'pixels' => '123', 'link' => 'iklan-r16']);

    return FbMessage::create(['fbads_id' => $iklan->id, 'name' => 'Lead', 'no_tlp' => '0812', 'instansi' => 'PT Uji']);
}

function r16Sertifikasi(string $status = 'daftar'): DataSertifikasi
{
    $skema = SkemaSertifikasi::create([
        'jenis' => 'okupasi', 'nomor' => 'SKM-'.uniqid(), 'judul' => 'Skema Uji',
        'deskripsi' => 'Deskripsi uji', 'status' => 'active',
    ]);
    $data = new DataSertifikasi(['schema_id' => $skema->id, 'tujuan' => 'sertifikasi']);
    $data->forceFill(['user_id' => User::factory()->create()->id, 'status' => $status])->save();

    return $data;
}

// ---- FbMessage ---------------------------------------------------------------

test('R16: update status pesan FB dengan id tidak ada menjawab 404, bukan 500', function () {
    $this->actingAs($this->adminR16)
        ->postJson(route('admin.fbMessage.update-status', 999999))
        ->assertNotFound();
});

test('R16: update status pesan FB yang sudah dihapus (soft delete) menjawab 404', function () {
    $pesan = r16Pesan();
    $pesan->delete();

    $this->actingAs($this->adminR16)
        ->postJson(route('admin.fbMessage.update-status', $pesan->id))
        ->assertNotFound();
});

test('R16: update status pesan FB yang ada tetap membalik check dan uncheck', function () {
    $pesan = r16Pesan();

    $this->actingAs($this->adminR16)
        ->postJson(route('admin.fbMessage.update-status', $pesan->id))
        ->assertOk()->assertJson(['success' => true]);
    expect($pesan->fresh()->status)->toBe('check');

    $this->actingAs($this->adminR16)
        ->postJson(route('admin.fbMessage.update-status', $pesan->id))
        ->assertOk();
    expect($pesan->fresh()->status)->toBe('uncheck');
});

// ---- DataSertifikasi -----------------------------------------------------------

function r16UbahStatusSertifikasi($test, $id, $status)
{
    return $test->actingAs($test->adminR16)
        ->withHeader('X-Requested-With', 'XMLHttpRequest')
        ->patchJson(route('admin.data-sertifikasi.update-status'), ['id' => $id, 'status' => $status]);
}

test('R16: update status sertifikasi dengan id tidak ada menjawab 404, bukan 500', function () {
    r16UbahStatusSertifikasi($this, 999999, 'diterima')->assertNotFound();
});

test('R16: update status sertifikasi menolak status di luar daftar sah', function (string $statusLiar) {
    $data = r16Sertifikasi('daftar');

    r16UbahStatusSertifikasi($this, $data->id, $statusLiar)
        ->assertStatus(422)
        ->assertJsonValidationErrors('status');

    expect($data->fresh()->status)->toBe('daftar');
})->with(['sembarang', 'DITERIMA', '<script>', '']);

test('R16: update status sertifikasi tanpa status ditolak', function () {
    $data = r16Sertifikasi('daftar');

    $this->actingAs($this->adminR16)
        ->withHeader('X-Requested-With', 'XMLHttpRequest')
        ->patchJson(route('admin.data-sertifikasi.update-status'), ['id' => $data->id])
        ->assertStatus(422)->assertJsonValidationErrors('status');
});

test('R16: update status sertifikasi menerima diterima, tidak diterima, dan daftar', function (string $status) {
    $data = r16Sertifikasi('daftar');

    r16UbahStatusSertifikasi($this, $data->id, $status)->assertOk()->assertJson(['success' => true]);

    expect($data->fresh()->status)->toBe($status);
})->with(['diterima', 'tidak diterima', 'daftar']);
