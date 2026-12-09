<?php

use App\Models\PembayaranPesanan;
use App\Models\PesanProgram;
use App\Services\Payment\MidtransPaymentService;
use Illuminate\Support\Carbon;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\PembayaranFixtures as F;

/**
 * Isian bawaan dialog "Catat Pembayaran" di halaman detail pesanan (spesifikasi 4.4): pesanan bertipe DP membuka dialog
 * dengan jenis DP dan nominal DP, pesanan penuh tetap penuh, dan pesanan yang sudah membayar DP menjadi pelunasan sebesar
 * sisa. Tanpa ini admin yang langsung menekan Simpan mencatat DP sebagai "Pembayaran Penuh" (status benar karena
 * diturunkan dari nominal, tetapi buku besar dan ekspor memakai label jenis yang salah).
 */
beforeEach(function () {
    F::siapkanPeran();
    Carbon::setTestNow(Carbon::parse('2026-12-08 10:00:00', config('app.timezone')));
    Activity::query()->delete();

    $this->admin = F::admin();

    // Halaman detail menyinkronkan pesanan yang masih menunggu ke Midtrans; di tes tidak ada jaringan.
    $this->partialMock(MidtransPaymentService::class, fn ($mock) => $mock->shouldReceive('fetchStatus')->andReturn(null));
});

afterEach(function () {
    Carbon::setTestNow();
});

function dialogHtml(PesanProgram $pesanan): string
{
    return test()->actingAs(test()->admin)->get(route('admin.pesan-program.show', $pesanan))->assertOk()->getContent();
}

/** Isian bawaan yang akan dikirim browser bila admin tidak menyentuh apa pun selain metode: jenis terpilih dan nominal. */
function dialogBawaan(string $html): array
{
    preg_match('/<form[^>]*data-cegah-ganda[^>]*pembayaran"[^>]*>.*?<\/form>/s', $html, $form);
    $modal = $form[0] ?? '';

    $jenis = null;
    foreach (['dp', 'penuh'] as $kandidat) {
        if (preg_match('/<input[^>]*id="jenis-'.$kandidat.'"[^>]*>/', $modal, $m) === 1 && str_contains($m[0], ' checked')) {
            $jenis = $kandidat;
        }
    }
    if ($jenis === null && preg_match('/<input type="hidden" name="jenis" value="([a-z]+)"/', $modal, $m) === 1) {
        $jenis = $m[1];
    }

    preg_match('/<input[^>]*id="catat-nominal"[^>]*value="([^"]*)"/', $modal, $nominal);

    return ['jenis' => $jenis, 'nominal' => $nominal[1] ?? null, 'modal' => $modal];
}

it('pesanan bertipe DP membuka dialog dengan jenis DP dan nominal DP', function () {
    $pesanan = F::pesanan('DP'); // process_dp, harga (nominal DP) 500.000, tagihan 1.500.000

    $bawaan = dialogBawaan(dialogHtml($pesanan));

    expect($bawaan['jenis'])->toBe('dp')
        ->and($bawaan['nominal'])->toBe('500000')
        // Pilihan penuh tetap ada dengan nominalnya sendiri (admin bisa pindah ke penuh)
        ->and($bawaan['modal'])->toContain('data-nominal="500000"')
        ->and($bawaan['modal'])->toContain('data-nominal="1500000"');
});

it('pesanan penuh tetap membuka dialog dengan pembayaran penuh sebesar tagihan', function () {
    $pesanan = F::pesanan('FULL');

    $bawaan = dialogBawaan(dialogHtml($pesanan));

    expect($bawaan['jenis'])->toBe('penuh')->and($bawaan['nominal'])->toBe('1500000');
});

it('pesanan yang sudah membayar DP membuka dialog pelunasan sebesar sisa', function () {
    $pesanan = F::pesanan('DP');
    F::layanan()->catat($pesanan, F::data(['dibayar_at' => '2026-11-20']), $this->admin);

    $bawaan = dialogBawaan(dialogHtml($pesanan->fresh()));

    expect($bawaan['jenis'])->toBe('pelunasan')->and($bawaan['nominal'])->toBe('1000000');
});

it('pesanan DP yang seluruh pembayarannya di-void kembali berjenis DP (status kembali process_dp)', function () {
    $pesanan = F::pesanan('DP');
    $dp = F::layanan()->catat($pesanan, F::data(['dibayar_at' => '2026-11-20']), $this->admin);
    F::layanan()->batalkan($dp, 'Salah catat', F::superAdmin());
    expect($pesanan->fresh()->status)->toBe('process_dp');

    $bawaan = dialogBawaan(dialogHtml($pesanan->fresh()));

    expect($bawaan['jenis'])->toBe('dp')->and($bawaan['nominal'])->toBe('500000');
});

it('langsung menyimpan dialog pesanan DP mencatat baris berjenis DP, bukan pembayaran penuh', function () {
    $pesanan = F::pesanan('DP');
    $bawaan = dialogBawaan(dialogHtml($pesanan));

    // Admin hanya memilih metode lalu Simpan (isian lain apa adanya dari dialog)
    $this->post(route('admin.pesan-program.pembayaran.store', $pesanan), [
        'jenis' => $bawaan['jenis'], 'nominal' => $bawaan['nominal'], 'metode' => 'tunai', 'dibayar_at' => '2026-12-08',
    ])->assertSessionHasNoErrors();

    $baris = PembayaranPesanan::query()->where('pesan_program_id', $pesanan->id)->firstOrFail();
    expect($baris->jenis)->toBe('dp')
        ->and((int) $baris->nominal)->toBe(500000)
        ->and($pesanan->fresh()->status)->toBe('paid_dp')
        ->and(session('success'))->toContain('Pembayaran DP Rp 500.000 berhasil dicatat');
});

it('pilihan admin dipertahankan ketika validasi gagal: jenis penuh pada pesanan DP tidak dipaksa kembali ke DP', function () {
    $pesanan = F::pesanan('DP');

    $this->actingAs($this->admin)->from(route('admin.pesan-program.show', $pesanan))
        ->post(route('admin.pesan-program.pembayaran.store', $pesanan), [
            '_form' => 'catat', 'jenis' => 'penuh', 'nominal' => '1500000', 'metode' => '', 'dibayar_at' => '2026-12-08',
        ])
        ->assertSessionHasErrors('metode');

    $bawaan = dialogBawaan(dialogHtml($pesanan));

    expect($bawaan['jenis'])->toBe('penuh')->and($bawaan['nominal'])->toBe('1500000');
});
