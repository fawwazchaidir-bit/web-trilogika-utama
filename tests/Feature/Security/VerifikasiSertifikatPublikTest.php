<?php

use App\Models\ESertif;
use App\Models\Peserta;
use App\Models\Program;
use App\Models\Schema as SkemaModel;
use App\Models\SertifikatKompetensi;
use App\Support\NikSamar;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * T4: halaman verifikasi sertifikat publik (dibuka lewat QR, siapa saja) tidak boleh menampilkan NIK utuh
 * (UU PDP), halaman scanner tidak boleh menyisipkan isi QR/respons ke HTML (XSS), dan API scanner harus
 * memakai kolom yang benar (program.title, schema.judul), bukan program.nama/schema.nama yang tidak ada.
 */
beforeEach(function () {
    Schema::disableForeignKeyConstraints();
});

const T4_NIK = '3471000000000001';

function t4Sertifikat(?string $nik = T4_NIK, string $jenis = 'esertif'): ESertif|SertifikatKompetensi
{
    $program = Program::create(['title' => 'Pelatihan Web Developer', 'slug' => 'pelatihan-web-developer', 'link' => 'pelatihan-web-developer',
        'harga' => 1000000, 'content' => 'c', 'image' => 'i.jpg', 'status' => 'active']);
    $skema = SkemaModel::create(['jenis' => 'x', 'nomor' => '1', 'judul' => 'Junior Web Developer', 'status' => 'active']);
    $peserta = Peserta::create(['nama' => 'Budi Santoso', 'nik' => $nik, 'alamat' => 'Jl. Uji']);

    $atribut = [
        'peserta_id' => $peserta->id, 'program_id' => $program->id, 'schema_id' => $skema->id,
        'no_sertifikat' => 'No. 001/TE/I/2026', 'tanggal_terbit' => '2026-01-15',
        'uuid' => (string) Str::uuid(), 'status' => 'published',
    ];

    return $jenis === 'kompetensi' ? SertifikatKompetensi::create($atribut) : ESertif::create($atribut);
}

// ---- NIK disamarkan ---------------------------------------------------------------------------------

dataset('nik yang disamarkan', [
    '16 digit' => ['3404010101010001', '3404********0001'],
    'null' => [null, '-'],
    'kosong' => ['', '-'],
    'spasi saja' => ['   ', '-'],
    '4 digit atau kurang' => ['1234', '****'],
    '5 digit' => ['12345', '1***5'],
    '10 digit' => ['1234567890', '12******90'],
    '15 digit' => ['340401010101000', '340*********000'],
    '17 digit' => ['34040101010100019', '3404*********0019'],
]);

test('T4: NikSamar menyamarkan NIK dan menangani NIK pendek atau kosong', function (?string $nik, string $hasil) {
    expect(NikSamar::samarkan($nik))->toBe($hasil);
})->with('nik yang disamarkan');

test('T4: halaman validasi publik tidak memuat NIK utuh, hanya yang disamarkan', function () {
    $sertifikat = t4Sertifikat();

    $res = $this->get(route('sertifikat.validasi', $sertifikat->uuid))->assertOk();

    $res->assertSee('Budi Santoso')
        ->assertSee('3471********0001')
        ->assertDontSee(T4_NIK);
});

test('T4: halaman validasi sertifikat kompetensi juga tidak memuat NIK utuh', function () {
    $sertifikat = t4Sertifikat(jenis: 'kompetensi');

    $this->get(route('sertifikat.validasi', $sertifikat->uuid))
        ->assertOk()
        ->assertSee('3471********0001')
        ->assertDontSee(T4_NIK);
});

test('T4: halaman validasi dengan NIK kosong tidak error dan tidak menampilkan NIK', function () {
    $sertifikat = t4Sertifikat(nik: null);

    $this->get(route('sertifikat.validasi', $sertifikat->uuid))
        ->assertOk()
        ->assertSee('Budi Santoso')
        ->assertSee('<td>: -</td>', false);
});

// ---- API scanner ------------------------------------------------------------------------------------

test('T4: API scanner berisi judul program dan skema yang benar, bukan null', function () {
    $sertifikat = t4Sertifikat();

    $this->getJson(route('sertifikat.validate.api', $sertifikat->uuid))
        ->assertOk()
        ->assertJson([
            'valid' => true,
            'data' => [
                'no_sertifikat' => 'No. 001/TE/I/2026',
                'nama_peserta' => 'Budi Santoso',
                'program' => 'Pelatihan Web Developer',
                'schema' => 'Junior Web Developer',
            ],
        ])
        ->assertJsonMissingPath('data.nik');
});

test('T4: API scanner untuk sertifikat kompetensi juga berisi judul program dan skema', function () {
    $sertifikat = t4Sertifikat(jenis: 'kompetensi');

    $this->getJson(route('sertifikat.validate.api', $sertifikat->uuid))
        ->assertOk()
        ->assertJsonPath('data.program', 'Pelatihan Web Developer')
        ->assertJsonPath('data.schema', 'Junior Web Developer');
});

test('T4: API scanner untuk uuid tak dikenal tetap 404', function () {
    $this->getJson(route('sertifikat.validate.api', (string) Str::uuid()))
        ->assertNotFound()
        ->assertJson(['valid' => false]);
});

// ---- skrip scanner ----------------------------------------------------------------------------------

test('T4: skrip scanner tidak memakai innerHTML dan tidak menyisipkan data ke string HTML', function () {
    $html = $this->get(route('sertifikat.scanner'))->assertOk()->getContent();

    // Tidak ada penulisan markup dari data (QR atau respons API).
    expect($html)->not->toContain('innerHTML')
        ->and($html)->not->toContain('insertAdjacentHTML')
        ->and($html)->not->toContain('document.write')
        // Tidak ada interpolasi template literal ke dalam markup (pola lama: `<td>: ${data.data.nama_peserta}</td>`).
        ->and($html)->not->toMatch('/\$\{[^}]*(data|uuid|decodedText)[^}]*\}/');

    // Hasil dirakit sebagai teks.
    expect($html)->toContain('textContent')
        ->and($html)->toContain('createElement');
});

test('T4: skrip scanner hanya menerima UUID valid dan meng-encode uuid di URL', function () {
    $html = $this->get(route('sertifikat.scanner'))->assertOk()->getContent();

    // Pola UUID 8-4-4-4-12 menjadi syarat sebelum permintaan dikirim.
    expect($html)->toContain('[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}')
        ->and($html)->toContain('FORMAT_UUID.test(')
        // Dua tempat uuid masuk ke URL: API validasi dan tautan "Lihat Detail Lengkap".
        ->and(substr_count($html, 'encodeURIComponent(uuid)'))->toBeGreaterThanOrEqual(2)
        ->and($html)->not->toContain('validate/${uuid}')
        ->and($html)->not->toContain('validasi/${uuid}');
});
