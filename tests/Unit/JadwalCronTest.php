<?php

use App\Support\JadwalCron;

/**
 * Deteksi proc_open dari nilai disable_functions: dipisah koma dan/atau spasi, tidak peka huruf besar, dan hanya cocok
 * dengan nama fungsi utuh (proc_open_x atau xproc_open bukan proc_open).
 */
it('dinonaktifkan: membaca daftar disable_functions', function (string $daftar, bool $diharapkan) {
    expect(JadwalCron::dinonaktifkan('proc_open', $daftar))->toBe($diharapkan);
})->with([
    'kosong' => ['', false],
    'hanya proc_open' => ['proc_open', true],
    'koma' => ['exec,passthru,proc_open,shell_exec', true],
    'koma dan spasi' => ['exec, passthru, proc_open , shell_exec', true],
    'spasi saja' => ['exec passthru proc_open', true],
    'huruf besar' => ['EXEC,PROC_OPEN', true],
    'campuran huruf' => ['Proc_Open', true],
    'baris baru' => ["exec,\nproc_open,\nshell_exec", true],
    'tanpa proc_open' => ['exec,passthru,shell_exec,system,popen', false],
    'nama mirip' => ['proc_open_x,xproc_open,proc_get_status,proc_close', false],
    'hanya koma' => [',,,', false],
]);

it('procOpenTersedia: sama dengan fungsi ada dan tidak dimatikan di php.ini mesin ini', function () {
    expect(JadwalCron::procOpenTersedia())->toBe(
        function_exists('proc_open') && ! JadwalCron::dinonaktifkan('proc_open', (string) ini_get('disable_functions'))
    );
});

it('kunciTerakhir: awalan jadwal:terakhir: diikuti nama jadwal lengkap termasuk argumen', function () {
    expect(JadwalCron::kunciTerakhir('payments:sync-pending'))->toBe('jadwal:terakhir:payments:sync-pending')
        ->and(JadwalCron::kunciTerakhir('audit:prune-auth --days=180'))->toBe('jadwal:terakhir:audit:prune-auth --days=180');
});
