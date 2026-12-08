<?php

use App\Models\DataSertifikasi;
use App\Models\Schema as SkemaSertifikasi;
use App\Models\User;
use Spatie\Permission\Models\Role;

/**
 * R7: lencana "Anda sudah diterima oleh admin" (flash `check`) muncul untuk status
 * apa pun karena `$data->status ?? '' == 'diterima'` salah prioritas operator.
 */
beforeEach(function () {
    foreach (['super-admin', 'admin', 'guest', 'alumni'] as $nama) {
        Role::findOrCreate($nama);
    }
});

function r7PemohonDenganStatus(?string $status): User
{
    $user = User::factory()->create();
    $user->assignRole('guest');

    if ($status !== null) {
        $skema = SkemaSertifikasi::create([
            'jenis' => 'okupasi', 'nomor' => 'SKM-'.uniqid(), 'judul' => 'Skema Uji',
            'deskripsi' => 'Deskripsi uji', 'status' => 'active',
        ]);
        $data = new DataSertifikasi(['schema_id' => $skema->id, 'tujuan' => 'sertifikasi']);
        $data->forceFill(['user_id' => $user->id, 'status' => $status])->save();
    }

    return $user;
}

test('R7: status diterima menampilkan lencana diterima', function () {
    $user = r7PemohonDenganStatus('diterima');

    $this->actingAs($user)->get(route('dashboard'))
        ->assertOk()
        ->assertSessionHas('check', 'Anda sudah diterima oleh admin');
});

test('R7: status daftar tidak menampilkan lencana diterima', function () {
    $user = r7PemohonDenganStatus('daftar');

    $this->actingAs($user)->get(route('dashboard'))
        ->assertOk()
        ->assertSessionMissing('check');
});

test('R7: status tidak diterima tidak menampilkan lencana diterima', function () {
    $user = r7PemohonDenganStatus('tidak diterima');

    $this->actingAs($user)->get(route('dashboard'))
        ->assertOk()
        ->assertSessionMissing('check');
});

test('R7: tanpa data sertifikasi tidak ada lencana dan tidak error', function () {
    $user = r7PemohonDenganStatus(null);

    $this->actingAs($user)->get(route('dashboard'))
        ->assertOk()
        ->assertSessionMissing('check');
});
