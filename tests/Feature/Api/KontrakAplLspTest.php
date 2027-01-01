<?php

use App\Models\Peserta;
use App\Models\Program;
use App\Models\Schema;
use App\Services\SertifikatService;

/**
 * Kontrak dengan aplikasi LSP: tests/Fixtures/apl-peserta-CONTOH.json adalah bentuk kiriman LSP
 * (file yang sama ada di repo LSP). Seluruh data rekaan.
 */
beforeEach(function () {
    config([
        'services.apl.api_key' => 'kunci-apl-uji',
        'services.lms.incoming_api_key' => 'kunci-lms-uji',
    ]);
});

function kontrakLsp(array $ubah = []): array
{
    return array_merge(json_decode(file_get_contents(base_path('tests/Fixtures/apl-peserta-CONTOH.json')), true), $ubah);
}

function kirimLsp(array $data, string $kunci = 'kunci-apl-uji')
{
    return test()->postJson('/api/peserta/from-apl', $data, ['X-API-Key' => $kunci]);
}

test('kiriman LSP diterima, kode skema tersimpan, dan respons tanpa data pribadi', function () {
    $res = kirimLsp(kontrakLsp());

    $res->assertStatus(201);
    $peserta = Peserta::sole();
    expect($res->json())->toEqual([
        'success' => true, 'message' => 'Peserta berhasil dibuat', 'exists' => true,
        'peserta_id' => $peserta->id, 'status' => 'active',
    ])
        ->and($peserta->kode_skema)->toBe('CONTOH/001/2026')
        ->and($peserta->nama)->toBe('Peserta CONTOH')
        ->and($peserta->jenis_kelamin)->toBe('L')
        ->and($peserta->program_id)->toBeNull();
});

test('kiriman ulang tidak mengubah status dan program, dan isian kosong tidak menghapus data', function () {
    kirimLsp(kontrakLsp())->assertStatus(201);
    $program = Program::create(['title' => 'Program CONTOH', 'content' => 'x', 'link' => 'program-contoh', 'slug' => 'program-contoh']);
    Peserta::sole()->update(['status' => 'completed', 'program_id' => $program->id]);

    kirimLsp(kontrakLsp(['nama' => 'Nama Baru', 'telepon' => null, 'program_id' => 999, 'status' => 'inactive']))
        ->assertStatus(200)->assertJson(['status' => 'completed']);

    $peserta = Peserta::sole();
    expect($peserta->nama)->toBe('Peserta CONTOH')
        ->and($peserta->status)->toBe('completed')
        ->and($peserta->program_id)->toBe($program->id)
        ->and($peserta->telepon)->toBe('080000000000');
});

/** Peserta yang sudah lama ada di web utama, dengan sebagian kolom masih kosong. */
function pesertaLama(array $ubah = []): Peserta
{
    return Peserta::create(array_merge([
        'nama' => 'Peserta CONTOH', 'email' => 'peserta.contoh@example.com', 'nik' => '0000000000000000',
        'telepon' => '081234567890', 'alamat' => '-', 'jenis_kelamin' => 'P', 'status' => 'active',
    ], $ubah));
}

test('kiriman hanya mengisi yang kosong; isian yang sudah ada tidak diganti', function () {
    // Tanpa NIK lama, jadi yang meyakinkan hanya email dan nama (beda huruf besar dan tanda baca).
    $lama = pesertaLama(['nik' => null]);

    kirimLsp(kontrakLsp(['nama' => 'PESERTA  CONTOH.']))->assertStatus(200)->assertJson(['peserta_id' => $lama->id]);

    $baru = $lama->fresh();
    expect(Peserta::count())->toBe(1)
        ->and($baru->only('nama', 'telepon', 'jenis_kelamin'))
        ->toBe(['nama' => 'Peserta CONTOH', 'telepon' => '081234567890', 'jenis_kelamin' => 'P'])
        ->and($baru->alamat)->toBe('Alamat CONTOH')
        ->and($baru->kode_pos)->toBe('00000')
        ->and($baru->kode_skema)->toBe('CONTOH/001/2026');
});

test('kiriman yang tampaknya milik orang lain ditolak tanpa mengubah apa pun', function (array $diWebUtama, array $kiriman, string $isian) {
    $lama = pesertaLama($diWebUtama);
    $sebelum = $lama->fresh()->getAttributes();

    kirimLsp(kontrakLsp($kiriman))->assertStatus(422)->assertJsonValidationErrors($isian);

    expect(Peserta::count())->toBe(1)->and($lama->fresh()->getAttributes())->toBe($sebelum);
})->with([
    'email sama, NIK berbeda' => [[], ['nik' => '1111111111111111'], 'nik'],
    'email sama, NIK lama kosong, nama berbeda' => [['nik' => null], ['nama' => 'Orang Lain'], 'nama'],
    'NIK sama, email dan nama berbeda' => [[], ['email' => 'lain@example.com', 'nama' => 'Orang Lain'], 'nama'],
    'NIK asal "-" dan email sama, nama berbeda' => [['nik' => '-'], ['nik' => '-', 'nama' => 'Orang Lain'], 'nama'],
]);

test('NIK yang sama dengan penulisan berbeda tidak dianggap berbeda', function () {
    $lama = pesertaLama(['nik' => '0000 0000.0000-0000']);

    kirimLsp(kontrakLsp())->assertStatus(200)->assertJson(['peserta_id' => $lama->id]);

    expect($lama->fresh()->nik)->toBe('0000 0000.0000-0000');
});

test('NIK sama dengan nama sama tetapi email lain tetap dikenali, dan email lama dipertahankan', function () {
    $lama = pesertaLama();

    kirimLsp(kontrakLsp(['email' => 'baru@example.com']))->assertStatus(200)->assertJson(['peserta_id' => $lama->id]);

    expect($lama->fresh()->email)->toBe('peserta.contoh@example.com')->and(Peserta::count())->toBe(1);
});

test('batas panjang dan jenis kelamin mengikuti LSP', function () {
    kirimLsp(kontrakLsp([
        'nik' => str_repeat('1', 255), 'telepon' => str_repeat('2', 255),
        'kode_pos' => str_repeat('3', 255), 'alamat' => str_repeat('a', 255),
    ]))->assertStatus(201);

    kirimLsp(kontrakLsp(['alamat' => str_repeat('a', 256)]))->assertStatus(422)->assertJsonValidationErrors('alamat');
    kirimLsp(kontrakLsp(['jenis_kelamin' => 'Laki-laki']))->assertStatus(422)->assertJsonValidationErrors('jenis_kelamin');
});

test('cek email dan NIK hanya mengembalikan identitas dan status', function () {
    kirimLsp(kontrakLsp());
    $id = Peserta::sole()->id;

    foreach (['/api/peserta/check-email?email=peserta.contoh@example.com', '/api/peserta/check-nik?nik=0000000000000000'] as $url) {
        $res = $this->getJson($url, ['X-API-Key' => 'kunci-apl-uji'])->assertOk();
        expect(array_keys($res->json()))->toEqualCanonicalizing(['success', 'message', 'exists', 'peserta_id', 'status'])
            ->and($res->json('peserta_id'))->toBe($id);
    }
});

test('kunci LSP tidak membuka endpoint LMS, dan sebaliknya', function () {
    kirimLsp(kontrakLsp(), 'kunci-lms-uji')->assertStatus(401);

    $this->getJson('/api/lms/certificates/by-email?email=a@example.test', ['X-API-Key' => 'kunci-apl-uji'])->assertStatus(401);
    $this->postJson('/api/lms/certificates', [], ['X-API-Key' => 'kunci-apl-uji'])->assertStatus(401);
    $this->postJson('/api/lms/certificates', [], ['X-API-Key' => 'kunci-lms-uji'])->assertStatus(422);
});

test('kunci kosong menolak semua permintaan klien itu', function () {
    config(['services.apl.api_key' => '', 'services.lms.incoming_api_key' => '']);

    kirimLsp(kontrakLsp(), '')->assertStatus(401);
    $this->postJson('/api/lms/certificates', [], ['X-API-Key' => ''])->assertStatus(401);
});

test('sertifikat LMS bisa merujuk skema lewat kode skema', function () {
    Schema::create(['jenis' => 'kkni', 'nomor' => 'LAIN/001', 'judul' => 'Skema Lain', 'status' => 'active']);
    $skema = Schema::create(['jenis' => 'kkni', 'nomor' => 'CONTOH/001/2026', 'judul' => 'Skema CONTOH', 'status' => 'active']);

    // Berhenti tepat sebelum membuat berkas sertifikat (butuh imagick); yang diuji hanya pemilihan skema.
    $dipakai = null;
    $this->partialMock(SertifikatService::class, function ($mock) use (&$dipakai) {
        $mock->shouldReceive('createSertifikat')->andReturnUsing(function (array $data) use (&$dipakai) {
            $dipakai = $data['schema_id'];

            throw new RuntimeException('berhenti di sini (CONTOH)');
        });
    });
    $isian = [
        'nama' => 'Peserta CONTOH', 'email' => 'lms.contoh@example.com',
        'course_title' => 'Kursus CONTOH', 'course_id' => 5,
    ];

    $this->postJson('/api/lms/certificates', $isian + ['kode_skema' => 'TIDAK/ADA'], ['X-API-Key' => 'kunci-lms-uji'])
        ->assertStatus(422)->assertJsonValidationErrors('kode_skema');
    expect($dipakai)->toBeNull();

    $this->postJson('/api/lms/certificates', $isian + ['kode_skema' => 'CONTOH/001/2026'], ['X-API-Key' => 'kunci-lms-uji']);

    expect($dipakai)->toBe($skema->id);
});
