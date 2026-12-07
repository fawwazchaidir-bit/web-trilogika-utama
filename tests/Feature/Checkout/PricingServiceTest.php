<?php

use App\Models\Program;
use App\Models\PromoCode;
use App\Models\ReferralCode;
use App\Services\Checkout\PriceQuote;
use App\Services\Checkout\PricingService;

/**
 * TUGAS S1-a — PricingService per kombinasi. Nilai harapan dihitung tangan.
 * (Alur lengkap lewat HTTP ada di tests/Feature/Payment/CheckoutPricingTest.php.)
 */
function programHarga(int $harga, int $dp = 0): Program
{
    $program = new Program;
    $program->forceFill(['harga' => $harga, 'harga_dp' => $dp]);

    return $program;
}

function kode(string $kelas, float $nilai, bool $persen): PromoCode|ReferralCode
{
    return (new $kelas)->forceFill(['value' => $nilai, 'is_percentage' => $persen]);
}

beforeEach(function () {
    $this->pricing = new PricingService;
});

test('harga dasar, status, dan biaya admin per kombinasi tipe bayar x metode', function (string $tipe, string $metode, int $harga, int $admin, int $total, string $status) {
    $quote = $this->pricing->quote(programHarga(1000000, 300000), $tipe, $metode);

    expect($quote->harga)->toEqual($harga)
        ->and($quote->adminFee)->toEqual($admin)
        ->and($quote->total())->toEqual($total)
        ->and($quote->status)->toBe($status)
        ->and($quote->discountAmount)->toEqual(0)
        ->and($quote->cashbackAmount)->toEqual(0);
})->with([
    'FULL bank' => ['FULL', 'bank_transfer', 1000000, 4440, 1004440, 'process_full'],
    'FULL qris (0,7% + PPN 11% dari total bayar)' => ['FULL', 'qris', 1000000, 7831, 1007831, 'process_full'],
    'DP bank' => ['DP', 'bank_transfer', 300000, 4440, 304440, 'process_dp'],
    'DP qris (dari nominal DP)' => ['DP', 'qris', 300000, 2350, 302350, 'process_dp'],
]);

test('DP hanya berlaku bila harga_dp lebih dari 100', function (int $dp, string $status, int $harga) {
    $quote = $this->pricing->quote(programHarga(1000000, $dp), 'DP', 'bank_transfer');

    expect($quote->status)->toBe($status)->and($quote->harga)->toEqual($harga);
})->with([
    'nol' => [0, 'process_full', 1000000],
    'tepat 100' => [100, 'process_full', 1000000],
    '101' => [101, 'process_dp', 101],
    'normal' => [300000, 'process_dp', 300000],
]);

test('FULL mengabaikan harga_dp', function () {
    expect($this->pricing->quote(programHarga(1000000, 300000), 'FULL', 'bank_transfer')->harga)->toEqual(1000000);
});

test('biaya admin persen dibulatkan ke atas', function () {
    // r = 0,007 x 1,11 = 0,00777; biaya = ceil(harga x r / (1 - r))
    expect($this->pricing->adminFee(1000001, 'qris'))->toEqual(7831)   // ceil(7830,85)
        ->and($this->pricing->adminFee(100, 'qris'))->toEqual(1)        // ceil(0,78)
        ->and($this->pricing->adminFee(0, 'qris'))->toEqual(0)
        ->and($this->pricing->adminFee(100, 'bank_transfer'))->toEqual(4440); // flat
});

test('kode promo hanya diterima di pembayaran penuh', function () {
    expect($this->pricing->quote(programHarga(1000000, 300000), 'FULL', 'bank_transfer')->acceptsCode())->toBeTrue()
        ->and($this->pricing->quote(programHarga(1000000, 300000), 'DP', 'bank_transfer')->acceptsCode())->toBeFalse()
        // DP yang jatuh ke harga penuh (harga_dp kecil) tetap boleh memakai kode
        ->and($this->pricing->quote(programHarga(1000000, 50), 'DP', 'bank_transfer')->acceptsCode())->toBeTrue();
});

test('diskon promo: persen, nominal, pecahan, dan batas harga', function (float $nilai, bool $persen, int $hargaProgram, int $diskon, int $hargaAkhir) {
    $quote = $this->pricing->quote(programHarga($hargaProgram), 'FULL', 'bank_transfer');

    $hasil = $this->pricing->applyPromo($quote, kode(PromoCode::class, $nilai, $persen));

    // Harga akhir Rp0 tidak dikenai biaya layanan (total Rp0 -> langsung lunas)
    $biaya = $hargaAkhir > 0 ? 4440 : 0;

    expect($hasil->discountAmount)->toEqual($diskon)
        ->and($hasil->harga)->toEqual($hargaAkhir)
        ->and($hasil->adminFee)->toEqual($biaya)
        ->and($hasil->total())->toEqual($hargaAkhir + $biaya)
        ->and($hasil->isFree())->toBe($hargaAkhir === 0)
        ->and($hasil->cashbackAmount)->toEqual(0);
})->with([
    'persen 10' => [10, true, 1000000, 100000, 900000],
    'persen 12,5 dibulatkan ke atas' => [12.5, true, 999999, 125000, 874999],
    'persen 100' => [100, true, 1000000, 1000000, 0],
    'nominal 150rb' => [150000, false, 1000000, 150000, 850000],
    'nominal melebihi harga dibatasi' => [2000000, false, 1000000, 1000000, 0],
]);

test('biaya admin persen dihitung ulang dari harga setelah diskon', function () {
    $quote = $this->pricing->quote(programHarga(1000000), 'FULL', 'qris');
    expect($quote->adminFee)->toEqual(7831);

    $hasil = $this->pricing->applyPromo($quote, kode(PromoCode::class, 10, true));

    // 900.000 x 0,00777 / (1 - 0,00777) = 7.047,7 -> 7.048
    expect($hasil->adminFee)->toEqual(7048)->and($hasil->total())->toEqual(907048);
});

test('biaya admin flat tidak berubah oleh diskon', function () {
    $quote = $this->pricing->quote(programHarga(1000000), 'FULL', 'bank_transfer');
    $hasil = $this->pricing->applyPromo($quote, kode(PromoCode::class, 10, true));

    expect($hasil->adminFee)->toEqual(4440)->and($hasil->total())->toEqual(904440);
});

test('referral memberi cashback tanpa mengubah harga', function (float $nilai, bool $persen, int $cashback) {
    $quote = $this->pricing->quote(programHarga(1000000), 'FULL', 'bank_transfer');

    $hasil = $this->pricing->applyReferral($quote, kode(ReferralCode::class, $nilai, $persen));

    expect($hasil->cashbackAmount)->toEqual($cashback)
        ->and($hasil->harga)->toEqual(1000000)
        ->and($hasil->discountAmount)->toEqual(0)
        ->and($hasil->total())->toEqual(1004440);
})->with([
    'persen 5' => [5, true, 50000],
    'nominal 25rb' => [25000, false, 25000],
    'nominal melebihi harga dibatasi' => [2000000, false, 1000000],
]);

test('PriceQuote tidak bisa diubah: tiap langkah menghasilkan salinan baru', function () {
    $awal = new PriceQuote(1000000, 4440, 'process_full');
    $diskon = $awal->withDiscount(100000, 900000);

    expect($awal->harga)->toBe(1000000)
        ->and($awal->discountAmount)->toBe(0)
        ->and($diskon)->not->toBe($awal)
        ->and($diskon->harga)->toBe(900000)
        ->and($diskon->adminFee)->toBe(4440)
        ->and($diskon->status)->toBe('process_full');
});
