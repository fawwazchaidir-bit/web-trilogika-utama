<?php

use App\Models\PembayaranPesanan;
use App\Services\Payment\MidtransPaymentService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\PembayaranFixtures as F;

/**
 * Kalimat pesan sukses admin tidak boleh mengulang kata ("Pembayaran Pembayaran Penuh ...") dan ringkasan pesanan
 * canceled yang berduit tidak boleh menampilkan sisa tagihan merah seolah-olah masih ditagih (scope Piutang DP dan filter
 * "Ada sisa tagihan" memang mengecualikan canceled).
 */
beforeEach(function () {
    F::siapkanPeran();
    Carbon::setTestNow(Carbon::parse('2026-12-08 10:00:00', config('app.timezone')));
    Activity::query()->delete();
    Storage::fake('local');

    $this->superAdmin = F::superAdmin();
    $this->admin = F::admin();

    $this->partialMock(MidtransPaymentService::class, fn ($mock) => $mock->shouldReceive('fetchStatus')->andReturn(null));
});

afterEach(function () {
    Carbon::setTestNow();
});

function pesanTidakMengulang(string $pesan): void
{
    expect($pesan)->not->toContain('Pembayaran Pembayaran');
}

it('pesan sukses Catat Pembayaran jenis penuh tidak mengulang kata Pembayaran, jenis lain tetap diawali Pembayaran', function (string $jenis, int $nominal, string $awal) {
    $pesanan = F::pesanan('FULL');
    $this->actingAs($this->admin)->post(route('admin.pesan-program.pembayaran.store', $pesanan), [
        'jenis' => $jenis, 'nominal' => $nominal, 'metode' => 'tunai', 'dibayar_at' => '2026-12-08',
    ])->assertSessionHasNoErrors();

    $pesan = session('success');
    pesanTidakMengulang($pesan);
    expect($pesan)->toStartWith($awal);
})->with([
    'penuh' => ['penuh', 1500000, 'Pembayaran Penuh Rp 1.500.000 berhasil dicatat.'],
    'dp' => ['dp', 500000, 'Pembayaran DP Rp 500.000 berhasil dicatat.'],
]);

it('pesan sukses tombol status Paid Full penuh tidak mengulang kata Pembayaran', function () {
    $pesanan = F::pesanan('FULL');

    $this->actingAs($this->admin)->from(route('admin.pesan-program.edit', $pesanan))
        ->patch(route('admin.pesan-program.update', $pesanan), [
            'status' => 'paid_full', 'nominal' => '1500000', 'dibayar_at' => '2026-12-08', 'metode' => 'tunai',
        ])->assertSessionHasNoErrors();

    pesanTidakMengulang(session('success'));
    expect(session('success'))->toContain('Pembayaran Penuh Rp 1.500.000 berhasil dicatat');
});

it('pesan sukses void pembayaran penuh tidak mengulang kata Pembayaran', function () {
    $pesanan = F::pesanan('FULL');
    $baris = F::layanan()->catat($pesanan, F::data(['jenis' => 'penuh', 'nominal' => 1500000]), $this->admin);

    $this->actingAs($this->superAdmin)
        ->post(route('admin.pesan-program.pembayaran.batalkan', [$pesanan, $baris]), ['alasan' => 'Salah catat'])
        ->assertSessionHasNoErrors();

    pesanTidakMengulang(session('success'));
    expect(session('success'))->toContain('Pembayaran Penuh Rp 1.500.000 dibatalkan');
});

it('pesan sukses rekonsiliasi pada baris penuh tidak mengulang kata Pembayaran', function () {
    $pesanan = F::pesanan('FULL', ['order_id' => 'ORD-PENUH-1']);
    $baris = PembayaranPesanan::factory()->perluRekonsiliasi()->penuh(1500000)->create(['pesan_program_id' => $pesanan->id, 'dibayar_at' => '2026-11-10 10:00:00']);
    F::layanan()->hitungUlang($pesanan);
    $this->actingAs($this->superAdmin);

    $this->post(route('admin.pembayaran.rekonsiliasi.konfirmasi', $baris))->assertSessionHasNoErrors();
    pesanTidakMengulang(session('success'));
    expect(session('success'))->toContain('Pembayaran Penuh pesanan ORD-PENUH-1');

    $lain = F::pesanan('FULL', ['order_id' => 'ORD-PENUH-2', 'email' => 'lain@example.test']);
    $barisLain = PembayaranPesanan::factory()->perluRekonsiliasi()->penuh(1500000)->create(['pesan_program_id' => $lain->id, 'dibayar_at' => '2026-11-10 10:00:00']);
    F::layanan()->hitungUlang($lain);

    $this->post(route('admin.pembayaran.rekonsiliasi.koreksi', $barisLain), [
        '_baris' => $barisLain->id, 'nominal' => 1500000, 'dibayar_at' => '2026-11-12', 'alasan' => 'Sesuai kwitansi',
    ])->assertSessionHasNoErrors();
    pesanTidakMengulang(session('success'));
    expect(session('success'))->toContain('Pembayaran Penuh pesanan ORD-PENUH-2');
});

// ---------------------------------------------------------------------------------------------------------------------
// Sisa tagihan pesanan canceled
// ---------------------------------------------------------------------------------------------------------------------

function ringkasanSisa(string $html): array
{
    preg_match('/<div[^>]*class="([^"]*)"[^>]*data-sisa-tagihan[^>]*>/', $html, $kelas);
    preg_match('/<div class="text-muted small">([^<]*)<\/div>\s*<div[^>]*data-sisa-tagihan/', $html, $label);

    return ['kelas' => $kelas[1] ?? '', 'label' => trim($label[1] ?? '')];
}

it('pesanan canceled yang berduit menampilkan sisa tagihan netral dan berlabel tidak ditagih, bukan merah', function () {
    $pesanan = F::pesanan('DP');
    F::layanan()->catat($pesanan, F::data(['dibayar_at' => '2026-11-20']), $this->admin);
    F::layanan()->tandaiBatal($pesanan->fresh(), $this->admin);

    $show = $this->actingAs($this->admin)->get(route('admin.pesan-program.show', $pesanan))->assertOk()->getContent();
    $edit = $this->actingAs($this->admin)->get(route('admin.pesan-program.edit', $pesanan))->assertOk()->getContent();

    foreach ([$show, $edit] as $html) {
        $sisa = ringkasanSisa($html);
        expect($sisa['kelas'])->toContain('text-muted')->not->toContain('text-danger')
            ->and($sisa['label'])->toContain('tidak ditagih');
        // Angka tetap tampil (uangnya memang belum kembali)
        expect($html)->toMatch('/data-sisa-tagihan[^>]*>\s*Rp 1\.000\.000\s*</');
    }
});

it('pesanan aktif yang masih punya sisa tetap menampilkan sisa merah berlabel Sisa tagihan', function () {
    $pesanan = F::pesanan('DP');
    F::layanan()->catat($pesanan, F::data(['dibayar_at' => '2026-11-20']), $this->admin);

    $html = $this->actingAs($this->admin)->get(route('admin.pesan-program.show', $pesanan))->assertOk()->getContent();

    $sisa = ringkasanSisa($html);
    expect($sisa['kelas'])->toContain('text-danger')->and($sisa['label'])->toBe('Sisa tagihan');
});

it('pesanan lunas menampilkan sisa nol berwarna hijau', function () {
    $pesanan = F::pesanan('FULL');
    F::layanan()->catat($pesanan, F::data(['jenis' => 'penuh', 'nominal' => 1500000]), $this->admin);

    $html = $this->actingAs($this->admin)->get(route('admin.pesan-program.show', $pesanan))->assertOk()->getContent();

    expect(ringkasanSisa($html)['kelas'])->toContain('text-success');
});
