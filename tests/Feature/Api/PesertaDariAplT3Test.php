<?php

use App\Models\Peserta;

/**
 * T3: push data peserta dari APL (POST /api/peserta/from-apl) tidak boleh menimpa peserta lain.
 * Pencarian hanya memakai kunci yang terisi (email, NIK); kiriman ulang NIK yang sama diterima
 * (bukan 422) dan hanya melengkapi isian yang masih kosong.
 */
beforeEach(function () {
    config(['services.apl.api_key' => 'kunci-apl-uji']);
});

function t3Push(array $data)
{
    return test()->postJson('/api/peserta/from-apl', array_merge([
        'user_id' => 7,
        'nama' => 'Peserta Kiriman',
        'alamat' => 'Jl. Kiriman 1',
    ], $data), ['X-API-Key' => 'kunci-apl-uji']);
}

function t3Peserta(array $atribut = []): Peserta
{
    return Peserta::create(array_merge([
        'nama' => 'Peserta A',
        'nik' => null,
        'email' => 'a@example.test',
        'telepon' => '081111111111',
        'alamat' => 'Jl. A 1',
        'status' => 'active',
    ], $atribut));
}

test('T3: push email tanpa NIK membuat peserta baru dan tidak menimpa peserta lain yang NIK-nya kosong', function () {
    $a = t3Peserta();

    $res = t3Push(['nama' => 'Peserta B', 'email' => 'b@example.test', 'nik' => null, 'alamat' => 'Jl. B 2']);

    $res->assertStatus(201)->assertJson(['success' => true]);
    expect($res->json('peserta_id'))->not->toBe($a->id);
    expect(Peserta::count())->toBe(2);

    $a->refresh();
    expect($a->nama)->toBe('Peserta A')
        ->and($a->email)->toBe('a@example.test')
        ->and($a->alamat)->toBe('Jl. A 1')
        ->and($a->telepon)->toBe('081111111111');

    $b = Peserta::find($res->json('peserta_id'));
    expect($b->nama)->toBe('Peserta B')->and($b->email)->toBe('b@example.test');
});

test('T3: push dengan NIK saja tidak menimpa peserta yang email dan NIK-nya kosong', function () {
    $kosong = t3Peserta(['nama' => 'Peserta Tanpa Kunci', 'email' => null]);

    $res = t3Push(['nama' => 'Peserta Ber-NIK', 'nik' => '3404010101900001']);

    $res->assertStatus(201);
    expect($res->json('peserta_id'))->not->toBe($kosong->id);
    expect($kosong->fresh()->nama)->toBe('Peserta Tanpa Kunci');
    expect(Peserta::count())->toBe(2);
});

test('T3: push ulang dengan NIK dan email yang sama diterima, bukan 422, tanpa mengganti data', function () {
    $pertama = t3Push(['nama' => 'Peserta B', 'email' => 'b@example.test', 'nik' => '3404010101900001']);
    $pertama->assertStatus(201);

    $ulang = t3Push(['nama' => 'Peserta B Revisi', 'email' => 'b@example.test', 'nik' => '3404010101900001', 'alamat' => 'Jl. Baru 9']);

    $ulang->assertStatus(200)->assertJson(['success' => true, 'peserta_id' => $pertama->json('peserta_id')]);
    expect(Peserta::count())->toBe(1);
    // Sejak keputusan 11 Des 2026: data yang sudah ada tidak diganti oleh kiriman LSP.
    expect(Peserta::first()->nama)->toBe('Peserta B')
        ->and(Peserta::first()->alamat)->toBe('Jl. Kiriman 1');
});

test('T3: push ulang dengan NIK dan nama yang sama tanpa email mengenai peserta yang sama', function () {
    $b = t3Peserta(['nama' => 'Peserta B', 'email' => 'b@example.test', 'nik' => '3404010101900001']);
    $tanpaKunci = t3Peserta(['nama' => 'Peserta Tanpa Kunci', 'email' => null]);

    $res = t3Push(['nama' => 'Peserta B', 'nik' => '3404010101900001']);

    $res->assertStatus(200)->assertJson(['peserta_id' => $b->id]);
    expect($b->fresh()->email)->toBe('b@example.test')
        ->and(Peserta::count())->toBe(2);
    expect($tanpaKunci->fresh()->nama)->toBe('Peserta Tanpa Kunci');
});

test('T3: email dan nama cocok dengan NIK baru melengkapi NIK peserta lama', function () {
    $a = t3Peserta();

    $res = t3Push(['nama' => 'Peserta A', 'email' => 'a@example.test', 'nik' => '3404010101900002']);

    $res->assertStatus(200)->assertJson(['peserta_id' => $a->id]);
    expect($a->fresh()->nik)->toBe('3404010101900002')->and(Peserta::count())->toBe(1);
});

test('T3: email dan NIK sama-sama kosong ditolak 422 dan tidak mengubah data peserta mana pun', function () {
    $a = t3Peserta();
    $kosong = t3Peserta(['nama' => 'Peserta Tanpa Kunci', 'email' => null]);

    $res = t3Push(['nama' => 'Penimpa', 'alamat' => 'Jl. Penimpa', 'email' => null, 'nik' => null]);

    $res->assertStatus(422)->assertJson(['success' => false])->assertJsonValidationErrors('email');
    expect(Peserta::count())->toBe(2);
    expect($a->fresh()->nama)->toBe('Peserta A')
        ->and($kosong->fresh()->nama)->toBe('Peserta Tanpa Kunci')
        ->and($kosong->fresh()->alamat)->toBe('Jl. A 1');
});

test('T3: email milik satu peserta dan NIK milik peserta lain ditolak 422 tanpa mengubah keduanya', function () {
    $x = t3Peserta(['nama' => 'Peserta X', 'email' => 'x@example.test']);
    $y = t3Peserta(['nama' => 'Peserta Y', 'email' => 'y@example.test', 'nik' => '3404010101900003']);

    $res = t3Push(['nama' => 'Penimpa', 'email' => 'x@example.test', 'nik' => '3404010101900003']);

    $res->assertStatus(422)->assertJson(['success' => false]);
    expect($res->json('errors.nik'))->not->toBeNull();
    expect($x->fresh()->nama)->toBe('Peserta X')->and($x->fresh()->nik)->toBeNull();
    expect($y->fresh()->nama)->toBe('Peserta Y');
});
