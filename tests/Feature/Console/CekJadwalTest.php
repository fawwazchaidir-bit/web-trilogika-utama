<?php

use App\Console\Commands\CekJadwal;
use App\Support\JadwalCron;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Support\FmsFixtures as FX;
use Tests\Support\JadwalUji;

/**
 * F-1: app:cek-jadwal mencetak proc_open tersedia ya/tidak, mode jadwal, dan waktu terakhir tiap command berhasil (WIB),
 * serta ringkasan payments:sync-pending yang menjadi dasar checklist deploy. Hanya membaca.
 */

/** Siapkan jadwal di salah satu mode dan command dengan deteksi proc_open yang dikunci, lalu jalankan; mengembalikan [exit code, keluaran]. */
function jdwcJalankan(bool $procOpenTersedia, array $opsi = []): array
{
    JadwalUji::bangun($procOpenTersedia);

    $command = new class extends CekJadwal
    {
        public bool $procOpen = true;

        protected function procOpenTersedia(): bool
        {
            return $this->procOpen;
        }
    };
    $command->procOpen = $procOpenTersedia;
    Artisan::registerCommand($command);

    $kode = Artisan::call('app:cek-jadwal', $opsi, $keluaran = new BufferedOutput);

    return [$kode, $keluaran->fetch()];
}

/** Baris tabel keluaran yang memuat $perintah, kolom-kolomnya dipecah. */
function jdwcBaris(string $keluaran, string $perintah): array
{
    foreach (explode("\n", $keluaran) as $baris) {
        if (preg_match('/^\| '.preg_quote($perintah, '/').'\s+\|/', $baris)) {
            return array_map('trim', explode('|', trim($baris, '| ')));
        }
    }

    return [];
}

beforeEach(function () {
    // Supaya Artisan::call() menangkap keluaran asli (bukan mock bekas migrate RefreshDatabase).
    $this->withoutMockingConsoleOutput();
    Cache::flush();
});

it('mode proses: mencetak proc_open ya, mode process, dan sembilan entri dengan ekspresi cron', function () {
    [$kode, $keluaran] = jdwcJalankan(true);

    expect($kode)->toBe(0)
        ->and($keluaran)->toContain('proc_open tersedia: ya')
        ->and($keluaran)->toContain('mode jadwal: process')
        ->and($keluaran)->not->toContain('in-process');

    expect(jdwcBaris($keluaran, 'payments:sync-pending'))->toBe(['payments:sync-pending', '*/10 * * * *', 'ya', 'belum pernah'])
        ->and(jdwcBaris($keluaran, 'audit:prune-auth --days=180'))->toBe(['audit:prune-auth --days=180', '10 2 * * *', 'ya', 'belum pernah'])
        ->and(jdwcBaris($keluaran, 'activitylog:clean --days=365 --force'))->toBe(['activitylog:clean --days=365 --force', '20 2 * * *', 'ya', 'belum pernah'])
        ->and(jdwcBaris($keluaran, 'auth:clear-resets invites'))->toBe(['auth:clear-resets invites', '30 2 * * *', 'ya', 'belum pernah'])
        ->and(jdwcBaris($keluaran, 'fms:kirim-outbox'))->toBe(['fms:kirim-outbox', '* * * * *', 'tidak', 'belum pernah'])
        ->and(jdwcBaris($keluaran, 'fms:kirim-email'))->toBe(['fms:kirim-email', '* * * * *', 'tidak', 'belum pernah'])
        ->and(jdwcBaris($keluaran, 'fms:periksa-status'))->toBe(['fms:periksa-status', '0,30 * * * *', 'tidak', 'belum pernah'])
        ->and(jdwcBaris($keluaran, 'fms:cocokkan-outbox'))->toBe(['fms:cocokkan-outbox', '0 * * * *', 'tidak', 'belum pernah'])
        ->and(jdwcBaris($keluaran, 'fms:prune'))->toBe(['fms:prune', '40 2 * * *', 'ya', 'belum pernah']);
});

it('mode dalam-proses: mencetak proc_open tidak dan mode in-process', function () {
    [$kode, $keluaran] = jdwcJalankan(false);

    expect($kode)->toBe(0)
        ->and($keluaran)->toContain('proc_open tersedia: tidak')
        ->and($keluaran)->toContain('mode jadwal: in-process')
        ->and(jdwcBaris($keluaran, 'payments:sync-pending'))->toBe(['payments:sync-pending', '*/10 * * * *', 'ya', 'belum pernah'])
        ->and(jdwcBaris($keluaran, 'fms:prune'))->toBe(['fms:prune', '40 2 * * *', 'ya', 'belum pernah']);
});

it('setelah schedule:run dalam-proses pukul 02:40 WIB: waktu terakhir tampil dalam WIB, dan ringkasan payments:sync-pending berjalan 0 menit lalu', function () {
    $this->travelTo(Carbon::create(2026, 12, 22, 2, 40, 5, 'Asia/Jakarta'));
    jdwcJalankan(false);
    Artisan::call('schedule:run');

    [$kode, $keluaran] = jdwcJalankan(false);

    expect($kode)->toBe(0)
        ->and(jdwcBaris($keluaran, 'payments:sync-pending')[3])->toBe('2026-12-22 02:40:05 WIB')
        ->and(jdwcBaris($keluaran, 'fms:prune')[3])->toBe('2026-12-22 02:40:05 WIB')
        ->and(jdwcBaris($keluaran, 'audit:prune-auth --days=180')[3])->toBe('belum pernah')
        ->and($keluaran)->toContain('payments:sync-pending berjalan 0 menit lalu.')
        ->and($keluaran)->not->toContain('PERINGATAN: payments:sync-pending');
});

it('payments:sync-pending belum pernah tercatat: peringatan dengan petunjuk crontab, exit code 0 tanpa --periksa dan 1 dengan --periksa', function () {
    [$kode, $keluaran] = jdwcJalankan(false);

    expect($kode)->toBe(0)
        ->and($keluaran)->toContain('PERINGATAN: payments:sync-pending belum pernah tercatat berjalan.')
        ->and($keluaran)->toContain('* * * * * cd ~/public_html && php artisan schedule:run >> /dev/null 2>&1');

    [$kode] = jdwcJalankan(false, ['--periksa' => true]);

    expect($kode)->toBe(1);
});

it('ambang basi payments:sync-pending: 15 menit masih sehat, 16 menit basi (peringatan, --periksa gagal)', function (int $menitLalu, bool $basi) {
    $sekarang = Carbon::create(2026, 12, 22, 9, 0, 0, 'Asia/Jakarta');
    $this->travelTo($sekarang->copy()->subMinutes($menitLalu));
    JadwalCron::catatBerhasil('payments:sync-pending');
    $this->travelTo($sekarang);

    [$kode, $keluaran] = jdwcJalankan(false, ['--periksa' => true]);

    expect($kode)->toBe($basi ? 1 : 0);
    $basi
        ? expect($keluaran)->toContain("PERINGATAN: payments:sync-pending terakhir berjalan {$menitLalu} menit lalu (batas 15 menit).")
        : expect($keluaran)->toContain("payments:sync-pending berjalan {$menitLalu} menit lalu.")->not->toContain('PERINGATAN: payments:sync-pending');

    // Tanpa --periksa, command tidak pernah gagal.
    [$kode] = jdwcJalankan(false);
    expect($kode)->toBe(0);
})->with([
    'baru saja' => [0, false],
    '9 menit' => [9, false],
    '15 menit' => [15, false],
    '16 menit' => [16, true],
    '3 jam' => [180, true],
]);

it('hanya membaca: tidak menjalankan command terjadwal, tidak menulis cache waktu terakhir, tidak menampilkan konfigurasi rahasia', function () {
    FX::aktifkan(['email_enabled' => true]);

    [$kode, $keluaran] = jdwcJalankan(false);

    expect($kode)->toBe(0)
        ->and(Cache::has('jadwal:terakhir:payments:sync-pending'))->toBeFalse()
        ->and(Cache::has('jadwal:terakhir:fms:kirim-outbox'))->toBeFalse()
        ->and($keluaran)->not->toContain(FX::RAHASIA)
        ->and($keluaran)->not->toContain(FX::KEY_ID)
        ->and($keluaran)->not->toContain(FX::BASE_URL)
        // FMS dan email menyala: kolom "Lolos filter" ikut berubah, tetap tanpa menjalankan apa pun
        ->and(jdwcBaris($keluaran, 'fms:kirim-outbox')[2])->toBe('ya')
        ->and(jdwcBaris($keluaran, 'fms:kirim-email')[2])->toBe('ya');
});

it('driver cache array diperingatkan karena waktu terakhir tidak tersimpan antar proses', function () {
    config(['cache.default' => 'array']);

    [, $keluaran] = jdwcJalankan(false);

    expect($keluaran)->toContain('driver cache "array" tidak menyimpan data antar proses');

    config(['cache.default' => 'file']);
    [, $keluaran] = jdwcJalankan(false);

    expect($keluaran)->not->toContain('driver cache "array"');
});

it('command terdaftar dan memakai deteksi proc_open sungguhan secara bawaan (tanpa subclass)', function () {
    expect(array_keys(Artisan::all()))->toContain('app:cek-jadwal');

    $kode = Artisan::call('app:cek-jadwal', [], $keluaran = new BufferedOutput);

    expect($kode)->toBe(0)
        ->and($keluaran->fetch())->toContain('proc_open tersedia: '.(JadwalCron::procOpenTersedia() ? 'ya' : 'tidak'));
});

// ---------------------------------------------------------------------------------------------------------------------
// Cabang mode jadwal yang tidak terjangkau jadwal asli (jadwal asli selalu seragam) dan schedule:list di kedua mode
// ---------------------------------------------------------------------------------------------------------------------

/** Jalankan app:cek-jadwal terhadap Schedule buatan sendiri (deteksi proc_open dikunci "tidak"); mengembalikan keluarannya. */
function jdwcKeluaranUntuk(Schedule $schedule): string
{
    app()->instance(Schedule::class, $schedule);

    $command = new class extends CekJadwal
    {
        protected function procOpenTersedia(): bool
        {
            return false;
        }
    };
    Artisan::registerCommand($command);
    Artisan::call('app:cek-jadwal', [], $keluaran = new BufferedOutput);

    return $keluaran->fetch();
}

it('mode campuran: sebagian entri in-process dan sebagian command biasa dicetak lengkap dengan hitungannya', function () {
    $schedule = new Schedule(config('app.timezone'));
    $schedule->command('fms:prune')->name('fms:prune')->dailyAt('02:40');
    $schedule->call(fn () => true)->name('payments:sync-pending')->everyTenMinutes();

    $keluaran = jdwcKeluaranUntuk($schedule);

    expect($keluaran)->toContain('mode jadwal: campuran (1 dari 2 entri in-process)')
        ->and($keluaran)->not->toContain('mode jadwal: process')
        ->and($keluaran)->not->toContain('mode jadwal: in-process')
        ->and(jdwcBaris($keluaran, 'fms:prune')[1])->toBe('40 2 * * *')
        ->and(jdwcBaris($keluaran, 'payments:sync-pending')[1])->toBe('*/10 * * * *');
});

it('tanpa entri jadwal sama sekali: mode dicetak "tidak ada entri jadwal" dan command tidak gagal', function () {
    $keluaran = jdwcKeluaranUntuk(new Schedule(config('app.timezone')));

    expect($keluaran)->toContain('mode jadwal: tidak ada entri jadwal')
        ->and($keluaran)->not->toContain('mode jadwal: process')
        ->and($keluaran)->not->toContain('mode jadwal: in-process');
});

it('schedule:list menampilkan kesembilan entri dengan ekspresi cron di kedua mode', function (bool $procOpenTersedia) {
    JadwalUji::bangun($procOpenTersedia);

    $kode = Artisan::call('schedule:list', [], $keluaran = new BufferedOutput);
    $teks = $keluaran->fetch();

    expect($kode)->toBe(0);

    foreach (['payments:sync-pending', 'audit:prune-auth --days=180', 'activitylog:clean --days=365 --force', 'auth:clear-resets invites', 'fms:kirim-outbox', 'fms:kirim-email', 'fms:periksa-status', 'fms:cocokkan-outbox', 'fms:prune'] as $perintah) {
        expect($teks)->toContain($perintah);
    }

    expect($teks)->toContain('*/10 * * * *')->toContain('0,30 * * * *');
})->with([
    'mode proses' => [true],
    'mode dalam-proses' => [false],
]);
