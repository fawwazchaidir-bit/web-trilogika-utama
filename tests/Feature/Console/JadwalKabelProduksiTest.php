<?php

use App\Support\JadwalCron;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Schedule;
use Tests\Support\JadwalSubproses;

/**
 * F-1: KABEL PRODUKSI deteksi proc_open. Tes lain mengunci hasil deteksi lewat subclass (JadwalUji) dan karena itu tidak pernah
 * menjalankan Kernel::procOpenTersedia, JadwalCron::procOpenTersedia, dan CekJadwal::procOpenTersedia yang sebenarnya. Kesalahan
 * di kabel itu (mis. deteksi selalu "tersedia") membuat cron produksi cPanel kembali gagal diam-diam seperti pada 15 Des 2026,
 * padahal semua tes lain tetap hijau. Tes di sini memakai kode asli: di proses tes (mesin dengan proc_open) dan di proses PHP
 * terpisah dengan disable_functions=proc_open, persis kondisi PHP CLI di server.
 */

/** Sembilan entri jadwal: nama (= teks command lengkap) => [ekspresi cron, withoutOverlapping, kedaluwarsa kunci (menit) atau null]. */
function jkpEkspektasi(): array
{
    return [
        'payments:sync-pending' => ['*/10 * * * *', true, 30],
        'audit:prune-auth --days=180' => ['10 2 * * *', false, null],
        'activitylog:clean --days=365 --force' => ['20 2 * * *', false, null],
        'auth:clear-resets invites' => ['30 2 * * *', false, null],
        'fms:kirim-outbox' => ['* * * * *', true, 10],
        'fms:kirim-email' => ['* * * * *', true, 10],
        'fms:periksa-status' => ['0,30 * * * *', true, 30],
        'fms:cocokkan-outbox' => ['0 * * * *', true, 30],
        'fms:prune' => ['40 2 * * *', false, null],
    ];
}

/** Ringkas hasil jadwal-dump ke bentuk jkpEkspektasi(). */
function jkpRingkas(array $entri): array
{
    $peta = [];

    foreach ($entri as $e) {
        $peta[$e['nama']] = [$e['cron'], $e['tanpa_tumpang_tindih'], $e['kedaluwarsa_kunci']];
    }

    return $peta;
}

it('Schedule asli aplikasi di mesin dengan proc_open berisi command biasa (Symfony Process), bukan CallbackEvent', function () {
    if (! JadwalCron::procOpenTersedia()) {
        $this->markTestSkipped('Mesin ini tidak punya proc_open; kabel mode proses tidak bisa diuji di proses tes.');
    }

    $events = app(Schedule::class)->events();

    expect($events)->toHaveCount(9);

    foreach ($events as $event) {
        expect($event)->not->toBeInstanceOf(CallbackEvent::class)
            ->and($event->command)->toEndWith(' '.$event->description);
    }

    expect(collect($events)->map->description->all())->toBe(array_keys(jkpEkspektasi()));
});

describe('proses PHP terpisah', function () {
    beforeEach(function () {
        if (! JadwalCron::procOpenTersedia()) {
            $this->markTestSkipped('Proses tes butuh proc_open untuk memulai subproses PHP.');
        }
    });

    it('tanpa proc_open (disable_functions=proc_open): Kernel asli mendaftarkan sembilan CallbackEvent bernama sama dengan command, jadwal identik', function () {
        $jadwal = JadwalSubproses::jadwal(true);

        expect($jadwal['proc_open_ada'])->toBeFalse()
            ->and($jadwal['entri'])->toHaveCount(9);

        foreach ($jadwal['entri'] as $e) {
            expect($e['kelas'])->toBe(CallbackEvent::class, 'jenis event '.$e['nama'])
                ->and($e['perintah_proses'])->toBeNull('entri '.$e['nama'].' tidak boleh berupa command proses');
        }

        expect(jkpRingkas($jadwal['entri']))->toBe(jkpEkspektasi());
    });

    it('dengan proc_open: Kernel asli mendaftarkan sembilan command biasa, jadwal identik dengan mode dalam-proses', function () {
        $jadwal = JadwalSubproses::jadwal(false);

        expect($jadwal['proc_open_ada'])->toBeTrue()
            ->and($jadwal['entri'])->toHaveCount(9);

        foreach ($jadwal['entri'] as $e) {
            expect($e['kelas'])->not->toBe(CallbackEvent::class, 'jenis event '.$e['nama'])
                ->and($e['perintah_proses'])->toEndWith(' '.$e['nama']);
        }

        expect(jkpRingkas($jadwal['entri']))->toBe(jkpEkspektasi());
    });

    it('app:cek-jadwal asli tanpa proc_open mencetak "proc_open tersedia: tidak" dan "mode jadwal: in-process"', function () {
        [$kode, $keluaran] = JadwalSubproses::artisan(['app:cek-jadwal'], true);

        expect($kode)->toBe(0, $keluaran)
            ->and($keluaran)->toContain('proc_open tersedia: tidak')
            ->and($keluaran)->toContain('mode jadwal: in-process')
            ->and($keluaran)->not->toContain('proc_open tersedia: ya')
            ->and($keluaran)->not->toContain('mode jadwal: process')
            ->and($keluaran)->toContain('payments:sync-pending');
    });

    it('app:cek-jadwal asli dengan proc_open mencetak "proc_open tersedia: ya" dan "mode jadwal: process"', function () {
        [$kode, $keluaran] = JadwalSubproses::artisan(['app:cek-jadwal'], false);

        expect($kode)->toBe(0, $keluaran)
            ->and($keluaran)->toContain('proc_open tersedia: ya')
            ->and($keluaran)->toContain('mode jadwal: process')
            ->and($keluaran)->not->toContain('proc_open tersedia: tidak')
            ->and($keluaran)->not->toContain('in-process');
    });

    it('schedule:list asli menampilkan kesembilan entri di kedua mode', function (bool $tanpaProcOpen) {
        [$kode, $keluaran] = JadwalSubproses::artisan(['schedule:list'], $tanpaProcOpen);

        expect($kode)->toBe(0, $keluaran);

        foreach (jkpEkspektasi() as $nama => [$cron]) {
            expect($keluaran)->toContain($nama);
        }
    })->with([
        'tanpa proc_open' => [true],
        'dengan proc_open' => [false],
    ]);
});
