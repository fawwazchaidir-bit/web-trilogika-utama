<?php

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Tests\Support\FmsFixtures as FX;

/**
 * Semua command FMS terdaftar di Console\Kernel dengan jadwal dan withoutOverlapping yang benar, dan fitur yang mati secara
 * bawaan tidak menjalankan proses PHP tiap menit (filter when). Prune berjalan juga saat fitur mati.
 */
function jadwalFms(string $perintah): Event
{
    $cocok = collect(app(Schedule::class)->events())->filter(fn (Event $e) => str_contains((string) $e->command, ' '.$perintah));

    expect($cocok)->toHaveCount(1);

    return $cocok->first();
}

it('kelima command terdaftar sebagai command Artisan', function (string $nama) {
    expect(array_keys(Artisan::all()))->toContain($nama);
})->with(['fms:kirim-outbox', 'fms:kirim-email', 'fms:periksa-status', 'fms:cocokkan-outbox', 'fms:prune']);

it('jadwal: kirim dan kirim email tiap menit, periksa status tiap 30 menit, pencocokan tiap jam, prune harian pukul 02:40', function (string $perintah, string $ekspresi) {
    expect(jadwalFms($perintah)->expression)->toBe($ekspresi);
})->with([
    ['fms:kirim-outbox', '* * * * *'],
    ['fms:kirim-email', '* * * * *'],
    ['fms:periksa-status', '0,30 * * * *'],
    ['fms:cocokkan-outbox', '0 * * * *'],
    ['fms:prune', '40 2 * * *'],
]);

it('semua tugas pengirim memakai withoutOverlapping dengan kedaluwarsa kunci yang masuk akal; prune tidak perlu', function (string $perintah, int $menit) {
    $event = jadwalFms($perintah);

    expect($event->withoutOverlapping)->toBeTrue()->and($event->expiresAt)->toBe($menit);
})->with([
    ['fms:kirim-outbox', 10],
    ['fms:kirim-email', 10],
    ['fms:periksa-status', 30],
    ['fms:cocokkan-outbox', 30],
]);

it('fitur mati (bawaan): semua tugas pengirim tidak berjalan, prune tetap berjalan', function () {
    expect(config('fms.enabled'))->toBeFalse()->and(config('fms.email_enabled'))->toBeFalse();

    foreach (['fms:kirim-outbox', 'fms:kirim-email', 'fms:periksa-status', 'fms:cocokkan-outbox'] as $perintah) {
        expect(jadwalFms($perintah)->filtersPass(app()))->toBeFalse();
    }

    expect(jadwalFms('fms:prune')->filtersPass(app()))->toBeTrue();
});

it('sakelar FMS_ENABLED menyala: tugas pengirim ikut berjalan, kecuali email yang punya sakelar sendiri', function () {
    FX::aktifkan();

    foreach (['fms:kirim-outbox', 'fms:periksa-status', 'fms:cocokkan-outbox', 'fms:prune'] as $perintah) {
        expect(jadwalFms($perintah)->filtersPass(app()))->toBeTrue();
    }

    expect(jadwalFms('fms:kirim-email')->filtersPass(app()))->toBeFalse();
});

it('email peserta hanya dijadwalkan bila FMS_ENABLED dan FMS_EMAIL_ENABLED sama-sama menyala', function () {
    config(['fms.email_enabled' => true, 'fms.enabled' => false]);
    expect(jadwalFms('fms:kirim-email')->filtersPass(app()))->toBeFalse();

    FX::aktifkan(['email_enabled' => true]);
    expect(jadwalFms('fms:kirim-email')->filtersPass(app()))->toBeTrue();
});

it('jadwal lama tidak berubah (sinkron pembayaran Midtrans, pangkas log)', function () {
    $semua = collect(app(Schedule::class)->events())->map(fn (Event $e) => $e->expression.' '.trim(explode("'artisan'", (string) $e->command)[1] ?? $e->command));

    expect($semua->implode("\n"))->toContain('*/10 * * * * payments:sync-pending')
        ->toContain('10 2 * * * audit:prune-auth')
        ->toContain('20 2 * * * activitylog:clean')
        ->toContain('30 2 * * * auth:clear-resets');
});
