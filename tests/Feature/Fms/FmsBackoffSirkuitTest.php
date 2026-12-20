<?php

use App\Services\Fms\FmsBackoff;
use App\Services\Fms\FmsSirkuit;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Unit jadwal backoff (1m/5m/15m/1j lalu 6j, jitter +-10%, Retry-After) dan sakelar sirkuit (15 menit, tiga gagal koneksi
 * beruntun, tidak pernah memendek). Waktu diatur dengan travelTo; tidak ada jaringan.
 */
beforeEach(function () {
    Cache::flush();
    $this->travelTo(Carbon::parse('2026-12-08 10:00:00', 'Asia/Jakarta'));
});

it('jeda dasar: 1 menit, 5 menit, 15 menit, 1 jam, lalu 6 jam berulang', function (int $gagalKe, int $detik) {
    expect(FmsBackoff::dasar($gagalKe))->toBe($detik);
})->with([[1, 60], [2, 300], [3, 900], [4, 3600], [5, 21600], [6, 21600], [50, 21600], [0, 60], [-3, 60]]);

it('jitter tidak pernah keluar dari +-10% dasar', function (int $gagalKe) {
    $dasar = FmsBackoff::dasar($gagalKe);
    $terendah = (new FmsBackoff(fn () => 0.0))->jeda($gagalKe);
    $tertinggi = (new FmsBackoff(fn () => 0.999999))->jeda($gagalKe);
    $tengah = (new FmsBackoff(fn () => 0.5))->jeda($gagalKe);

    expect($terendah)->toBe((int) round($dasar * 0.9))
        ->and($tertinggi)->toBeLessThanOrEqual((int) ceil($dasar * 1.1))
        ->and($tertinggi)->toBeGreaterThanOrEqual($dasar)
        ->and($tengah)->toBe($dasar);

    // Sumber acak liar (di luar [0,1)) tidak merusak batas.
    expect((new FmsBackoff(fn () => 7.0))->jeda($gagalKe))->toBeLessThanOrEqual((int) ceil($dasar * 1.1))
        ->and((new FmsBackoff(fn () => -3.0))->jeda($gagalKe))->toBeGreaterThanOrEqual((int) floor($dasar * 0.9));
})->with([1, 2, 3, 4, 5, 9]);

it('acak sungguhan (bawaan) tetap dalam batas jitter', function () {
    $backoff = new FmsBackoff;

    for ($i = 0; $i < 200; $i++) {
        expect($backoff->jeda(2))->toBeBetween(270, 330);
    }
});

it('Retry-After yang lebih besar menang; yang lebih kecil diabaikan', function () {
    $backoff = new FmsBackoff(fn () => 0.5);

    expect($backoff->jeda(1, 600))->toBe(600)
        ->and($backoff->jeda(2, 100))->toBe(300)
        ->and($backoff->jeda(1, null))->toBe(60)
        ->and($backoff->jeda(1, 0))->toBe(60);
});

it('jitter jeda tetap +-10% dan minimal 1 detik', function () {
    expect((new FmsBackoff(fn () => 0.5))->jitterTetap(15))->toBe(15)
        ->and((new FmsBackoff(fn () => 0.0))->jitterTetap(15))->toBe(14)
        ->and((new FmsBackoff(fn () => 0.0))->jitterTetap(0))->toBe(1);
});

it('sirkuit: tertutup bawaan; buka selama 15 menit lalu menutup sendiri', function () {
    $sirkuit = new FmsSirkuit;

    expect($sirkuit->terbuka())->toBeFalse()->and($sirkuit->sampai())->toBeNull()->and($sirkuit->sebab())->toBeNull();

    $sampai = $sirkuit->buka('AUTH_FAILED');

    expect($sampai->equalTo(now()->addMinutes(15)))->toBeTrue()
        ->and($sirkuit->terbuka())->toBeTrue()
        ->and($sirkuit->sebab())->toBe('AUTH_FAILED')
        ->and($sirkuit->sampai()->equalTo($sampai))->toBeTrue();

    $this->travelTo(now()->addMinutes(14)->addSeconds(59));
    expect($sirkuit->terbuka())->toBeTrue();

    $this->travelTo(now()->addSeconds(2));
    expect($sirkuit->terbuka())->toBeFalse()->and($sirkuit->sebab())->toBeNull();
});

it('Retry-After yang lebih lama memperpanjang sirkuit; membuka lagi tidak pernah memperpendeknya', function () {
    $sirkuit = new FmsSirkuit;

    expect($sirkuit->buka('RATE_LIMITED', 3600)->equalTo(now()->addHour()))->toBeTrue();
    expect($sirkuit->buka('AUTH_FAILED')->equalTo(now()->addHour()))->toBeTrue()
        ->and($sirkuit->sebab())->toBe('RATE_LIMITED');
});

it('tutup() menutup sirkuit', function () {
    $sirkuit = new FmsSirkuit;
    $sirkuit->buka('AUTH_FAILED');

    $sirkuit->tutup();

    expect($sirkuit->terbuka())->toBeFalse();
});

it('tiga kegagalan koneksi beruntun menyatakan sirkuit harus dibuka; jawaban HTTP memutus rangkaian', function () {
    $sirkuit = new FmsSirkuit;

    expect($sirkuit->catatKoneksi(true))->toBeFalse()
        ->and($sirkuit->catatKoneksi(true))->toBeFalse()
        ->and($sirkuit->catatKoneksi(false))->toBeFalse()
        ->and($sirkuit->catatKoneksi(true))->toBeFalse()
        ->and($sirkuit->catatKoneksi(true))->toBeFalse()
        ->and($sirkuit->catatKoneksi(true))->toBeTrue()
        // Rangkaian dimulai dari nol setelah menyatakan buka.
        ->and($sirkuit->catatKoneksi(true))->toBeFalse();
});

it('kegagalan koneksi yang terpisah lebih dari 10 menit tidak dianggap beruntun', function () {
    $sirkuit = new FmsSirkuit;

    $sirkuit->catatKoneksi(true);
    $sirkuit->catatKoneksi(true);
    $this->travelTo(now()->addMinutes(11));

    expect($sirkuit->catatKoneksi(true))->toBeFalse()->and($sirkuit->catatKoneksi(true))->toBeFalse()->and($sirkuit->catatKoneksi(true))->toBeTrue();
});

it('cache yang rusak tidak mematikan pengirim: sirkuit dianggap tertutup dan tidak melempar', function () {
    Cache::shouldReceive('get')->andThrow(new RuntimeException('cache mati'));
    Cache::shouldReceive('put')->andThrow(new RuntimeException('cache mati'));
    Cache::shouldReceive('forget')->andThrow(new RuntimeException('cache mati'));
    $sirkuit = new FmsSirkuit;

    expect($sirkuit->terbuka())->toBeFalse()
        ->and($sirkuit->catatKoneksi(true))->toBeFalse()
        ->and(fn () => $sirkuit->buka('AUTH_FAILED'))->not->toThrow(Throwable::class);
});
