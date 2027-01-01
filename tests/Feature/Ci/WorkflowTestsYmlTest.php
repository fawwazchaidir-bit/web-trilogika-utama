<?php

use Symfony\Component\Yaml\Yaml;

/**
 * Penjaga hemat kuota CI (.github/workflows/tests.yml):
 *  - branch PR diuji SEKALI (lewat pull_request); push hanya untuk main, jadi tidak ada run ganda (push + pull_request);
 *  - run lama PR dibatalkan otomatis bila ada push baru ke PR yang sama;
 *  - run main tidak pernah dibatalkan atau digantikan (setiap commit di main diuji).
 * GitHub Actions tidak bisa dijalankan dari sini, jadi tes ini mengunci isi berkasnya dan mensimulasikan rumus grup concurrency.
 */
function workflowTests(): array
{
    return Yaml::parse((string) file_get_contents(base_path('.github/workflows/tests.yml')));
}

/**
 * Hitung nilai grup concurrency seperti GitHub: setiap ${{ a || b }} memakai nilai konteks pertama yang terisi.
 *
 * @param  array<string, string|int|null>  $konteks
 */
function grupConcurrency(string $ekspresi, array $konteks): string
{
    return (string) preg_replace_callback('/\$\{\{\s*(.+?)\s*\}\}/', function (array $m) use ($konteks) {
        foreach (array_map('trim', explode('||', $m[1])) as $nama) {
            if (($konteks[$nama] ?? null) !== null && $konteks[$nama] !== '') {
                return (string) $konteks[$nama];
            }
        }

        return '';
    }, $ekspresi);
}

test('push hanya untuk main, dan pull_request tetap ada: branch PR tidak diuji dua kali', function () {
    $on = workflowTests()['on'];

    expect(array_keys($on))->toBe(['push', 'pull_request'])
        ->and($on['push'])->toBe(['branches' => ['main']])
        ->and($on['pull_request'])->toBeNull();   // tanpa filter: semua PR ke repo ini diuji
});

test('concurrency: run lama PR dibatalkan bila ada push baru; run main tidak pernah dibatalkan', function () {
    $c = workflowTests()['concurrency'];

    expect($c['cancel-in-progress'])->toBe("\${{ github.event_name == 'pull_request' }}")
        ->and($c['cancel-in-progress'])->not->toBeTrue()   // true polos akan membatalkan run main juga
        ->and($c['group'])->toContain('github.workflow')->toContain('github.event.pull_request.number')->toContain('github.sha');

    $pr = fn (int $nomor, string $sha) => grupConcurrency($c['group'], ['github.workflow' => 'tests', 'github.event.pull_request.number' => $nomor, 'github.sha' => $sha]);
    $main = fn (string $sha) => grupConcurrency($c['group'], ['github.workflow' => 'tests', 'github.event.pull_request.number' => null, 'github.sha' => $sha]);

    // Dua push ke PR yang sama sekelompok (yang lama dibatalkan); PR berbeda tidak saling membatalkan.
    expect($pr(83, 'aaa'))->toBe($pr(83, 'bbb'))->toBe('tests-83')
        ->and($pr(83, 'aaa'))->not->toBe($pr(84, 'aaa'))
        // Dua commit main berurutan tidak sekelompok (tidak saling membatalkan atau menggantikan), dan tidak bentrok dengan grup PR.
        ->and($main('aaa'))->not->toBe($main('bbb'))
        ->and($main('aaa'))->toBe('tests-aaa')
        ->and($main('aaa'))->not->toBe($pr(83, 'aaa'));
});

test('isi job tidak ikut berubah: tes penuh dan pemeriksaan Pint file baru tetap berjalan', function () {
    $workflow = workflowTests();
    $langkah = collect($workflow['jobs']['tests']['steps']);

    expect($workflow['name'])->toBe('tests')
        ->and($langkah->pluck('run')->filter()->implode("\n"))->toContain('php artisan test')->toContain('./vendor/bin/pint --test')
        ->and($workflow['permissions'])->toBe(['contents' => 'read']);
});
