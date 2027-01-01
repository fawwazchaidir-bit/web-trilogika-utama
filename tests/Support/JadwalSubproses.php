<?php

namespace Tests\Support;

use Symfony\Component\Process\Process;

/**
 * Menjalankan aplikasi SUNGGUHAN (artisan dan App\Console\Kernel asli, tanpa subclass tes) di proses PHP terpisah, dengan
 * atau tanpa proc_open (php -d disable_functions=proc_open). Hanya cara ini yang membuktikan kabel produksi deteksi proc_open:
 * Kernel::procOpenTersedia, JadwalCron::procOpenTersedia, dan CekJadwal::procOpenTersedia membaca PHP yang sedang berjalan,
 * sedangkan tes lain memalsukan hasil deteksinya lewat subclass dan karena itu tidak pernah melewati kodenya.
 *
 * Subproses memakai SQLite memori, cache array, dan log null: tidak menyentuh database, cache, maupun storage/logs tes.
 * Proses induk (tes) tetap perlu proc_open untuk memulai subproses; pemanggil melewati tesnya bila tidak tersedia.
 */
final class JadwalSubproses
{
    /** Lingkungan tertutup: tidak bergantung isi .env dan tidak menyentuh sumber daya luar. */
    private const LINGKUNGAN = [
        'APP_ENV' => 'testing',
        'APP_DEBUG' => 'false',
        'CACHE_DRIVER' => 'array',
        'DB_CONNECTION' => 'sqlite',
        'DB_DATABASE' => ':memory:',
        'SESSION_DRIVER' => 'array',
        'QUEUE_CONNECTION' => 'sync',
        'MAIL_MAILER' => 'array',
        'LOG_CHANNEL' => 'null',
        'TELESCOPE_ENABLED' => 'false',
        'FMS_ENABLED' => 'false',
        'FMS_EMAIL_ENABLED' => 'false',
    ];

    /**
     * Jalankan `php artisan ...` di proses baru. $tanpaProcOpen=true menambahkan disable_functions=proc_open, seperti PHP CLI
     * di server cPanel produksi.
     *
     * @param  list<string>  $argumen
     * @return array{0: int, 1: string} exit code dan keluaran (stdout dan stderr)
     */
    public static function artisan(array $argumen, bool $tanpaProcOpen): array
    {
        return self::jalankan(['artisan', ...$argumen], $tanpaProcOpen);
    }

    /**
     * Isi Schedule asli aplikasi di proses baru.
     *
     * @return array{proc_open_ada: bool, entri: list<array{kelas: string, nama: ?string, cron: string, tanpa_tumpang_tindih: bool, kedaluwarsa_kunci: ?int, perintah_proses: ?string}>}
     */
    public static function jadwal(bool $tanpaProcOpen): array
    {
        [$kode, $keluaran] = self::jalankan([base_path('tests/Support/jadwal-dump.php')], $tanpaProcOpen);

        expect($kode)->toBe(0, 'subproses jadwal-dump gagal: '.$keluaran);

        $hasil = json_decode($keluaran, true);

        expect($hasil)->toBeArray('keluaran subproses bukan JSON: '.$keluaran);

        return $hasil;
    }

    /**
     * @param  list<string>  $argumenPhp  berkas skrip lalu argumennya
     * @return array{0: int, 1: string}
     */
    private static function jalankan(array $argumenPhp, bool $tanpaProcOpen): array
    {
        $opsi = $tanpaProcOpen
            ? ['-d', 'disable_functions=proc_open', '-d', 'auto_prepend_file='.base_path('tests/Support/prepend-tanpa-collision.php')]
            : [];

        $proses = new Process([PHP_BINARY, ...$opsi, ...$argumenPhp], base_path(), self::LINGKUNGAN);
        $proses->setTimeout(120);
        $proses->run();

        return [(int) $proses->getExitCode(), $proses->getOutput().$proses->getErrorOutput()];
    }
}
