<?php

use App\Models\PembayaranPesanan;
use App\Models\PesanProgram;
use App\Services\Payment\MidtransPaymentService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\PembayaranFixtures as F;

/**
 * Bukti pembayaran: unggah, penyimpanan di disk private, dan unduh oleh admin (spesifikasi 5.1, 5.5).
 *
 * Berkas tes dibuat sebagai UploadedFile NYATA (bukan UploadedFile::fake) supaya pemeriksaan tipe benar-benar membaca ISI
 * berkas; versi fake menebak tipe dari nama berkas dan tidak bisa membuktikan bahwa nama menyesatkan ditolak.
 */
beforeEach(function () {
    F::siapkanPeran();
    $this->travelTo(Carbon::parse('2026-12-08 10:00:00', config('app.timezone')));
    Activity::query()->delete();
    Storage::fake('local');
    Storage::fake('public');
    $this->berkasSementara = [];

    $this->superAdmin = F::superAdmin();
    $this->admin = F::admin();

    $this->partialMock(MidtransPaymentService::class, fn ($mock) => $mock->shouldReceive('fetchStatus')->andReturn(null));
});

afterEach(function () {
    foreach ($this->berkasSementara as $path) {
        @unlink($path);
    }
});

const BUKTI_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

/** UploadedFile nyata dari isi tertentu. $namaKlien = nama yang "dikirim browser", sengaja boleh menyesatkan. */
function buktiBerkas($uji, string $isi, string $namaKlien, string $mimeKlien = 'application/octet-stream'): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'bukti');
    file_put_contents($path, $isi);
    $uji->berkasSementara[] = $path;

    return new UploadedFile($path, $namaKlien, $mimeKlien, null, true);
}

function buktiPng($uji, string $nama = 'transfer.png'): UploadedFile
{
    return buktiBerkas($uji, base64_decode(BUKTI_PNG), $nama, 'image/png');
}

function buktiPdf($uji, string $nama = 'kwitansi.pdf'): UploadedFile
{
    return buktiBerkas($uji, "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n", $nama, 'application/pdf');
}

function buktiCatat($uji, PesanProgram $pesanan, UploadedFile $berkas, array $o = [])
{
    return $uji->actingAs($uji->admin)->post(route('admin.pesan-program.pembayaran.store', $pesanan), $o + [
        'jenis' => 'dp', 'nominal' => '500000', 'dibayar_at' => '2026-12-02', 'metode' => 'transfer_langsung', 'bukti_bayar' => $berkas,
    ]);
}

// ---------------------------------------------------------------------------------------------------------------------
// Unggah
// ---------------------------------------------------------------------------------------------------------------------

it('PNG valid tersimpan di disk private dengan nama acak, bukan nama dari klien', function () {
    $pesanan = F::pesanan('FULL');

    buktiCatat($this, $pesanan, buktiPng($this, 'transfer-bca-ANDI.png'))->assertSessionHasNoErrors();

    $baris = PembayaranPesanan::query()->sole();
    expect($baris->bukti_bayar)->toMatch('#^bukti-bayar/2026/12/[A-Za-z0-9]{40}\.png$#')
        ->and($baris->bukti_bayar)->not->toContain('ANDI')
        ->and(Storage::disk('local')->exists($baris->bukti_bayar))->toBeTrue()
        ->and(Storage::disk('local')->get($baris->bukti_bayar))->toBe(base64_decode(BUKTI_PNG))
        // Tidak ada salinan di disk publik (yang bisa dibuka lewat /storage/...)
        ->and(Storage::disk('public')->allFiles())->toBe([]);
});

it('PDF valid diterima', function () {
    $pesanan = F::pesanan('FULL');

    buktiCatat($this, $pesanan, buktiPdf($this))->assertSessionHasNoErrors();

    expect(PembayaranPesanan::query()->sole()->bukti_bayar)->toMatch('#^bukti-bayar/2026/12/[A-Za-z0-9]{40}\.pdf$#');
});

it('nama berkas dari klien tidak dipakai walau berisi path traversal atau ekstensi ganda', function () {
    $pesanan = F::pesanan('FULL');

    buktiCatat($this, $pesanan, buktiPng($this, '../../../public/shell.php.png'))->assertSessionHasNoErrors();

    $path = PembayaranPesanan::query()->sole()->bukti_bayar;
    expect($path)->toMatch('#^bukti-bayar/2026/12/[A-Za-z0-9]{40}\.png$#')
        ->and($path)->not->toContain('shell');
});

it('berkas bernama .php atau .phtml ditolak walau isinya PNG yang sah', function (string $nama) {
    $pesanan = F::pesanan('FULL');

    buktiCatat($this, $pesanan, buktiBerkas($this, base64_decode(BUKTI_PNG), $nama, 'image/png'))
        ->assertSessionHasErrors('bukti_bayar');

    expect(PembayaranPesanan::count())->toBe(0)->and(Storage::disk('local')->allFiles())->toBe([]);
})->with(['shell.php', 'shell.phtml', 'shell.PHP', 'shell.php5']);

it('tipe palsu ditolak: skrip PHP bernama .jpg, HTML bernama .png, SVG berskrip, GIF, teks, ZIP', function (string $isi, string $nama, string $mime) {
    $pesanan = F::pesanan('FULL');

    buktiCatat($this, $pesanan, buktiBerkas($this, $isi, $nama, $mime))
        ->assertRedirect(route('admin.pesan-program.show', $pesanan))
        ->assertSessionHasErrors(['bukti_bayar' => 'Bukti pembayaran harus berupa berkas JPG, PNG, atau PDF.']);

    expect(PembayaranPesanan::count())->toBe(0)
        ->and(Storage::disk('local')->allFiles())->toBe([])
        ->and($pesanan->fresh()->status)->toBe('process_full');
})->with([
    'php sebagai jpg' => ['<?php system($_GET["c"]); ?>', 'bukti.jpg', 'image/jpeg'],
    'html sebagai png' => ['<html><script>alert(1)</script></html>', 'bukti.png', 'image/png'],
    'svg berskrip sebagai png' => ['<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', 'bukti.png', 'image/png'],
    'gif' => ["GIF89a\x01\x00\x01\x00\x80\x00\x00\xff\xff\xff\x00\x00\x00!\xf9\x04\x01\x00\x00\x00\x00,\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02D\x01\x00;", 'bukti.gif', 'image/gif'],
    'teks biasa sebagai pdf' => ['ini bukan pdf', 'bukti.pdf', 'application/pdf'],
    'zip sebagai jpg' => ["PK\x03\x04\x14\x00\x00\x00\x08\x00", 'bukti.jpg', 'image/jpeg'],
    'berkas kosong' => ['', 'bukti.png', 'image/png'],
]);

it('bukti lebih dari 2 MB ditolak dengan pesan jelas', function () {
    $pesanan = F::pesanan('FULL');
    $besar = buktiBerkas($this, base64_decode(BUKTI_PNG).str_repeat("\0", 2 * 1024 * 1024 + 10), 'besar.png', 'image/png');

    buktiCatat($this, $pesanan, $besar)->assertSessionHasErrors(['bukti_bayar' => 'Bukti pembayaran maksimal 2 MB.']);

    expect(PembayaranPesanan::count())->toBe(0)->and(Storage::disk('local')->allFiles())->toBe([]);
});

it('bukti tepat di batas 2 MB diterima', function () {
    $pesanan = F::pesanan('FULL');
    $isi = base64_decode(BUKTI_PNG);
    $pas = buktiBerkas($this, $isi.str_repeat("\0", 2 * 1024 * 1024 - strlen($isi)), 'pas.png', 'image/png');

    buktiCatat($this, $pesanan, $pas)->assertSessionHasNoErrors();

    expect(PembayaranPesanan::count())->toBe(1);
});

it('bukti tidak wajib: pembayaran tanpa bukti tercatat dan tidak ada tautan Lihat', function () {
    $pesanan = F::pesanan('FULL');

    $this->actingAs($this->admin)->post(route('admin.pesan-program.pembayaran.store', $pesanan), ['jenis' => 'dp', 'nominal' => '500000', 'dibayar_at' => '2026-12-02', 'metode' => 'tunai'])
        ->assertSessionHasNoErrors();

    expect(PembayaranPesanan::query()->sole()->bukti_bayar)->toBeNull();

    $this->actingAs($this->admin)->get(route('admin.pesan-program.show', $pesanan))->assertOk()->assertDontSee('>Lihat</a>', false);
});

it('berkas dibuang bila pencatatan ditolak setelah validasi (melebihi sisa)', function () {
    $pesanan = F::pesanan('DP');
    F::layanan()->catat($pesanan, F::data(['dibayar_at' => '2026-11-20']), $this->admin);

    buktiCatat($this, $pesanan->fresh(), buktiPng($this), ['jenis' => 'pelunasan', 'nominal' => '1000001'])
        ->assertSessionHasErrors('nominal');

    expect(F::jenis($pesanan, semua: true))->toBe(['dp'])->and(Storage::disk('local')->allFiles())->toBe([]);
});

it('bukti juga bisa dilampirkan lewat tombol status di halaman edit', function () {
    $pesanan = F::pesanan('FULL');

    $this->actingAs($this->admin)->from(route('admin.pesan-program.edit', $pesanan))
        ->patch(route('admin.pesan-program.update', $pesanan), [
            'status' => 'paid_full', 'nominal' => '1500000', 'dibayar_at' => '2026-12-02', 'metode' => 'transfer_langsung', 'bukti_bayar' => buktiPdf($this),
        ])->assertSessionHasNoErrors();

    expect(PembayaranPesanan::query()->sole()->bukti_bayar)->toMatch('#^bukti-bayar/2026/12/[A-Za-z0-9]{40}\.pdf$#');
});

it('bukti refund dapat dilampirkan super-admin', function () {
    $pesanan = F::pesanan('FULL');
    F::layanan()->catat($pesanan, F::data(['jenis' => 'penuh', 'nominal' => 1500000]), $this->admin);

    $this->actingAs($this->superAdmin)->post(route('admin.pesan-program.pembayaran.refund', $pesanan->fresh()), [
        'nominal' => '100000', 'alasan' => 'Kelebihan transfer', 'bukti_bayar' => buktiPng($this),
    ])->assertSessionHasNoErrors();

    $refund = PembayaranPesanan::query()->where('jenis', 'refund')->sole();
    expect($refund->bukti_bayar)->toStartWith('bukti-bayar/2026/12/')
        ->and(Storage::disk('local')->exists($refund->bukti_bayar))->toBeTrue();
});

// ---------------------------------------------------------------------------------------------------------------------
// Unduh
// ---------------------------------------------------------------------------------------------------------------------

/** Pesanan dengan satu pembayaran berbukti. Mengembalikan [pesanan, baris]. */
function buktiSiap($uji, ?UploadedFile $berkas = null): array
{
    $pesanan = F::pesanan('FULL');
    $baris = F::layanan()->catat($pesanan, F::data(['jenis' => 'penuh', 'nominal' => 1500000, 'bukti_bayar' => $berkas ?? buktiPng($uji)]), $uji->admin);

    return [$pesanan->fresh(), $baris];
}

it('admin mengunduh bukti gambar: tipe tetap, nosniff, inline dengan CSP tertutup, tanpa cache bersama, nama aman', function () {
    [$pesanan, $baris] = buktiSiap($this, buktiPng($this, 'rahasia-ANDI.png'));

    $respons = $this->actingAs($this->admin)->get(route('admin.pesan-program.pembayaran.bukti', [$pesanan, $baris]))->assertOk();

    expect($respons->headers->get('Content-Type'))->toStartWith('image/png')
        ->and($respons->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($respons->headers->get('Content-Disposition'))->toContain('inline')
        ->and($respons->headers->get('Content-Disposition'))->toContain('bukti-pembayaran-'.$pesanan->id.'-'.$baris->id.'.png')
        ->and($respons->headers->get('Content-Disposition'))->not->toContain('ANDI')
        ->and($respons->headers->get('Content-Security-Policy'))->toBe("default-src 'none'; sandbox")
        ->and($respons->headers->get('Cache-Control'))->toContain('no-store')
        ->and($respons->headers->get('Cache-Control'))->toContain('private')
        ->and($respons->streamedContent())->toBe(base64_decode(BUKTI_PNG));
});

it('bukti PDF selalu diunduh (attachment), tidak dibuka di peramban', function () {
    [$pesanan, $baris] = buktiSiap($this, buktiPdf($this));

    $respons = $this->actingAs($this->admin)->get(route('admin.pesan-program.pembayaran.bukti', [$pesanan, $baris]))->assertOk();

    expect($respons->headers->get('Content-Type'))->toStartWith('application/pdf')
        ->and($respons->headers->get('Content-Disposition'))->toContain('attachment')
        ->and($respons->headers->get('Content-Disposition'))->toContain('.pdf')
        ->and($respons->headers->get('X-Content-Type-Options'))->toBe('nosniff');
});

it('super-admin juga boleh mengunduh bukti', function () {
    [$pesanan, $baris] = buktiSiap($this);

    $this->actingAs($this->superAdmin)->get(route('admin.pesan-program.pembayaran.bukti', [$pesanan, $baris]))->assertOk();
});

it('tamu diarahkan ke login dan alumni/guest 403: bukti tidak bocor', function () {
    [$pesanan, $baris] = buktiSiap($this);
    $url = route('admin.pesan-program.pembayaran.bukti', [$pesanan, $baris]);
    $alumni = F::superAdmin();
    $alumni->syncRoles(['alumni']);
    $guest = F::superAdmin();
    $guest->syncRoles(['guest']);

    $this->get($url)->assertRedirect(route('login'));
    $this->actingAs($alumni)->get($url)->assertForbidden();
    $this->actingAs($guest)->get($url)->assertForbidden();
});

it('IDOR: bukti pembayaran pesanan lain tidak bisa diambil lewat URL pesanan ini (404)', function () {
    [$pesananA] = buktiSiap($this);
    [, $barisB] = buktiSiap($this);

    $this->actingAs($this->admin)->get(route('admin.pesan-program.pembayaran.bukti', [$pesananA, $barisB]))->assertNotFound();
});

it('id pembayaran atau pesanan yang tidak ada: 404', function () {
    [$pesanan, $baris] = buktiSiap($this);

    $this->actingAs($this->admin)->get('/admin/pesan-program/'.$pesanan->id.'/pembayaran/999999/bukti')->assertNotFound();
    $this->actingAs($this->admin)->get('/admin/pesan-program/999999/pembayaran/'.$baris->id.'/bukti')->assertNotFound();
});

it('pembayaran tanpa bukti atau berkas hilang dari disk: 404 (bukan 500)', function () {
    $pesanan = F::pesanan('FULL');
    $tanpa = F::layanan()->catat($pesanan, F::data(['jenis' => 'penuh', 'nominal' => 1500000]), $this->admin);
    $this->actingAs($this->admin)->get(route('admin.pesan-program.pembayaran.bukti', [$pesanan, $tanpa]))->assertNotFound();

    [$pesananB, $barisB] = buktiSiap($this);
    Storage::disk('local')->delete($barisB->bukti_bayar);
    $this->actingAs($this->admin)->get(route('admin.pesan-program.pembayaran.bukti', [$pesananB, $barisB]))->assertNotFound();
});

it('path bukti di database yang menyimpang (traversal, di luar folder bukti) tidak pernah disajikan', function (string $path) {
    [$pesanan, $baris] = buktiSiap($this);
    Storage::disk('local')->put('rahasia.txt', 'JANGAN BOCOR');
    Storage::disk('local')->put('bukti-bayar-lain/rahasia.txt', 'JANGAN BOCOR');
    DB::table('pembayaran_pesanan')->where('id', $baris->id)->update(['bukti_bayar' => $path]);

    $respons = $this->actingAs($this->superAdmin)->get(route('admin.pesan-program.pembayaran.bukti', [$pesanan, $baris]));

    $respons->assertNotFound();
    expect($respons->getContent())->not->toContain('JANGAN BOCOR');
})->with([
    'di luar folder' => ['rahasia.txt'],
    'folder mirip' => ['bukti-bayar-lain/rahasia.txt'],
    'traversal' => ['bukti-bayar/../rahasia.txt'],
    'traversal dalam' => ['bukti-bayar/2026/12/../../../rahasia.txt'],
    'path absolut' => ['/etc/passwd'],
    'kosong' => [''],
    // Folder, bukan berkas: exists() Flysystem juga benar untuk direktori, lalu pengambilan metadata melempar dan jadi 500
    'folder bukti itu sendiri' => ['bukti-bayar/'],
    'subfolder bukti' => ['bukti-bayar/2026'],
    'folder bulan yang berisi berkas' => ['bukti-bayar/2026/12'],
]);

it('bukti tetap tersimpan dan bisa diunduh setelah pembayarannya dibatalkan (jejak audit)', function () {
    [$pesanan, $baris] = buktiSiap($this);
    F::layanan()->batalkan($baris, 'Salah input', $this->superAdmin);

    $this->actingAs($this->admin)->get(route('admin.pesan-program.pembayaran.bukti', [$pesanan, $baris->fresh()]))->assertOk();
    expect(Storage::disk('local')->exists($baris->bukti_bayar))->toBeTrue();
});

it('halaman detail menautkan bukti lewat route ber-autentikasi, bukan URL berkas publik', function () {
    [$pesanan, $baris] = buktiSiap($this);

    $html = $this->actingAs($this->admin)->get(route('admin.pesan-program.show', $pesanan))->assertOk()->getContent();

    expect($html)->toContain(route('admin.pesan-program.pembayaran.bukti', [$pesanan, $baris]))
        ->and($html)->not->toContain('/storage/')
        ->and($html)->not->toContain($baris->bukti_bayar);
});

it('disk bukti tidak berada di bawah folder publik (konfigurasi sebenarnya, bukan disk palsu tes)', function () {
    $konfigurasi = require base_path('config/filesystems.php');
    $akar = $konfigurasi['disks']['local']['root'];

    expect($akar)->toBe(storage_path('app'))
        ->and(str_starts_with($akar, public_path()))->toBeFalse()
        ->and($konfigurasi['disks']['local'])->not->toHaveKey('url')
        ->and(($konfigurasi['disks']['local']['visibility'] ?? 'private'))->toBe('private');
});
