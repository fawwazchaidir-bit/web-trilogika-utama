<?php

use App\Models\PembayaranPesanan;
use App\Models\PesanProgram;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ManualFixtures as M;
use Tests\Support\PembayaranFixtures as F;

/**
 * Butir 10 spesifikasi: bukti bayar pendaftar manual disimpan di disk PRIVATE (bukti-bayar/Y/m, nama acak), tidak bisa
 * diakses lewat URL publik, rute unduh menolak tamu dan non-admin, dan berkas .php/.svg ditolak. Berkas tes adalah
 * UploadedFile nyata (isi sungguhan) supaya pemeriksaan tipe dari ISI berkas benar-benar diuji.
 */
const PNG_BUKTI_MANUAL = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

beforeEach(function () {
    F::siapkanPeran();
    $this->travelTo(Carbon::parse('2026-12-14 10:00:00', config('app.timezone')));
    Cache::flush();
    Storage::fake('local');
    Storage::fake('public');
    $this->berkasSementara = [];

    $this->admin = F::admin();
    $this->superAdmin = F::superAdmin();
    $this->program = M::program();
    $this->jadwal = M::jadwal($this->program);
});

afterEach(function () {
    foreach ($this->berkasSementara as $path) {
        @unlink($path);
    }
});

function berkasManual($uji, string $isi, string $namaKlien, string $mimeKlien = 'application/octet-stream'): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'bm');
    file_put_contents($path, $isi);
    $uji->berkasSementara[] = $path;

    return new UploadedFile($path, $namaKlien, $mimeKlien, null, true);
}

function pngManual($uji, string $nama = 'transfer-asli.png'): UploadedFile
{
    return berkasManual($uji, base64_decode(PNG_BUKTI_MANUAL), $nama, 'image/png');
}

function pdfManual($uji, string $nama = 'kwitansi.pdf'): UploadedFile
{
    return berkasManual($uji, "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n", $nama, 'application/pdf');
}

function simpanDenganBukti($uji, UploadedFile $berkas, array $o = [])
{
    return $uji->actingAs($uji->admin)->post(route('admin.pesan-program.store'), M::data($uji->program, $uji->jadwal, $o + ['bukti_bayar' => $berkas]));
}

it('butir 10: bukti tersimpan di disk private dengan nama acak dan tidak di disk public', function () {
    simpanDenganBukti($this, pngManual($this))->assertSessionHasNoErrors();

    $baris = PembayaranPesanan::query()->sole();

    expect($baris->bukti_bayar)->toStartWith('bukti-bayar/2026/12/')
        ->and($baris->bukti_bayar)->toEndWith('.png')
        ->and($baris->bukti_bayar)->not->toContain('transfer-asli')
        ->and(Storage::disk('local')->exists($baris->bukti_bayar))->toBeTrue()
        ->and(Storage::disk('public')->allFiles())->toBe([])
        ->and(PesanProgram::query()->sole()->total_dibayar)->toBe(1500000);
});

it('butir 10: bukti tidak bisa diakses lewat URL publik', function () {
    simpanDenganBukti($this, pngManual($this))->assertSessionHasNoErrors();
    $path = PembayaranPesanan::query()->sole()->bukti_bayar;

    foreach (['/storage/'.$path, '/'.$path, '/storage/app/'.$path, '/storage/bukti-bayar/'.basename($path)] as $url) {
        $this->get($url)->assertNotFound();
    }

    expect(file_exists(public_path($path)))->toBeFalse()
        ->and(file_exists(public_path('storage/'.$path)))->toBeFalse();
});

it('butir 10: rute unduh menolak tamu dan user non-admin, dan memberi admin berkas dengan header aman', function () {
    simpanDenganBukti($this, pngManual($this))->assertSessionHasNoErrors();
    $pesanan = PesanProgram::query()->sole();
    $baris = PembayaranPesanan::query()->sole();
    $url = route('admin.pesan-program.pembayaran.bukti', [$pesanan, $baris]);

    auth()->logout();
    $this->get($url)->assertRedirect(route('login'));

    $alumni = User::factory()->create();
    $alumni->assignRole('alumni');
    $this->actingAs($alumni)->get($url)->assertForbidden();

    foreach ([$this->admin, $this->superAdmin] as $pengguna) {
        $this->actingAs($pengguna)->get($url)
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
    }
});

it('butir 10: PDF diunduh sebagai lampiran, dan bukti pesanan lain tidak bisa diambil lewat pesanan ini (IDOR)', function () {
    simpanDenganBukti($this, pdfManual($this))->assertSessionHasNoErrors();
    $pesanan = PesanProgram::query()->sole();
    $baris = PembayaranPesanan::query()->sole();

    $this->actingAs($this->admin)->get(route('admin.pesan-program.pembayaran.bukti', [$pesanan, $baris]))
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertHeader('Content-Disposition', 'attachment; filename=bukti-pembayaran-'.$pesanan->id.'-'.$baris->id.'.pdf');

    $lain = F::pesanan();
    $this->actingAs($this->admin)->get(route('admin.pesan-program.pembayaran.bukti', [$lain, $baris]))->assertNotFound();
});

it('butir 10: halaman detail pesanan manual menautkan unduh bukti', function () {
    simpanDenganBukti($this, pngManual($this))->assertSessionHasNoErrors();
    $pesanan = PesanProgram::query()->sole();
    $baris = PembayaranPesanan::query()->sole();

    $this->actingAs($this->admin)->get(route('admin.pesan-program.show', $pesanan))
        ->assertOk()
        ->assertSee(route('admin.pesan-program.pembayaran.bukti', [$pesanan, $baris]), false);
});

it('butir 10: berkas .php dan .svg ditolak, juga yang menyamar dengan nama atau tipe gambar', function (string $isi, string $nama, string $mime) {
    simpanDenganBukti($this, berkasManual($this, $isi, $nama, $mime))
        ->assertSessionHasErrors(['bukti_bayar' => 'Bukti pembayaran harus berupa berkas JPG, PNG, atau PDF.']);

    expect(PesanProgram::query()->count())->toBe(0)
        ->and(PembayaranPesanan::query()->count())->toBe(0)
        ->and(Storage::disk('local')->allFiles())->toBe([])
        ->and(Storage::disk('public')->allFiles())->toBe([]);
})->with([
    'php' => ['<?php echo "x"; ?>', 'shell.php', 'application/x-httpd-php'],
    'php menyamar png' => ['<?php system($_GET["c"]); ?>', 'bukti.png', 'image/png'],
    'svg' => ['<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', 'gambar.svg', 'image/svg+xml'],
    'svg menyamar jpg' => ['<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', 'gambar.jpg', 'image/jpeg'],
    'html menyamar pdf' => ['<html><script>alert(1)</script></html>', 'kwitansi.pdf', 'application/pdf'],
]);

it('butir 10: bukti lebih dari 2 MB ditolak', function () {
    $besar = base64_decode(PNG_BUKTI_MANUAL).str_repeat("\0", 2 * 1024 * 1024 + 10);

    simpanDenganBukti($this, berkasManual($this, $besar, 'besar.png', 'image/png'))
        ->assertSessionHasErrors(['bukti_bayar' => 'Bukti pembayaran maksimal 2 MB.']);

    expect(PesanProgram::query()->count())->toBe(0);
});

it('bukti pada pendaftar belum bayar diabaikan dan tidak disimpan', function () {
    simpanDenganBukti($this, pngManual($this), ['status_bayar' => 'belum', 'metode_bayar_manual' => null, 'tanggal_bayar' => null])
        ->assertSessionHasNoErrors();

    expect(PesanProgram::query()->count())->toBe(1)
        ->and(PembayaranPesanan::query()->count())->toBe(0)
        ->and(Storage::disk('local')->allFiles())->toBe([]);
});

it('bukti dibuang bila pencatatan pembayaran ditolak sehingga tidak ada berkas yatim', function () {
    // Tanggal bayar sebelum 1 Januari 2000 lolos aturan form bila after: diabaikan; di sini kita paksa ditolak service
    // lewat tanggal di masa depan yang dilewatkan langsung ke action (melewati Form Request).
    $data = M::data($this->program, $this->jadwal, ['tanggal_bayar' => now()->addDays(3)->toDateString(), 'bukti_bayar' => pngManual($this)]);

    expect(fn () => app(\App\Actions\Checkout\CreateManualRegistration::class)->handle($data, null, $this->admin))
        ->toThrow(\App\Exceptions\PembayaranDitolak::class);

    expect(PesanProgram::query()->count())->toBe(0)
        ->and(PembayaranPesanan::query()->count())->toBe(0)
        ->and(Storage::disk('local')->allFiles())->toBe([]);
});
