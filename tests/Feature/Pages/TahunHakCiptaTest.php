<?php

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;
use Symfony\Component\Finder\Finder;

/**
 * Tahun hak cipta di footer mengikuti tahun berjalan (zona waktu aplikasi), bukan teks statis yang ketinggalan zaman
 * ("© 2025" di footer situs dan "2026 ©" di panel admin masih tertulis saat sudah 2027).
 */
beforeEach(function () {
    Schema::disableForeignKeyConstraints();
    Cache::flush();
    config(['seo.base_url' => 'https://trilogikaedutama.id', 'seo.allow_indexing' => true]);
});

afterEach(fn () => Carbon::setTestNow());

/** Teks terlihat: tag dibuang, entitas diurai, spasi dilipat. */
function teksHakCipta(string $html): string
{
    $html = preg_replace('#<(script|style)\b.*?</\1>#si', ' ', $html) ?? $html;

    return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
}

test('footer situs menampilkan tahun berjalan, bukan 2025', function (string $waktu, string $tahun) {
    Carbon::setTestNow(Carbon::parse($waktu, 'Asia/Jakarta'));

    $teks = teksHakCipta($this->get('/')->assertOk()->getContent());

    expect($teks)->toContain('© '.$tahun.' - Trilogika Edutama')
        ->and($teks)->not->toContain('© 2025');
})->with([
    'awal 2027' => ['2027-01-01 00:05:00', '2027'],
    'akhir 2027' => ['2027-12-31 23:55:00', '2027'],
    'tahun berikutnya otomatis berganti' => ['2028-01-01 00:05:00', '2028'],
    'jauh ke depan' => ['2031-06-15 10:00:00', '2031'],
]);

test('pergantian tahun mengikuti zona waktu aplikasi (WIB), bukan UTC', function () {
    // 31 Des 2026 17:30 UTC = 1 Jan 2027 00:30 WIB.
    Carbon::setTestNow(Carbon::parse('2026-12-31 17:30:00', 'UTC'));

    expect(teksHakCipta($this->get('/')->assertOk()->getContent()))->toContain('© 2027 - Trilogika Edutama');
});

test('footer panel admin menampilkan tahun berjalan', function () {
    Carbon::setTestNow(Carbon::parse('2027-03-10 09:00:00', 'Asia/Jakarta'));
    foreach (['super-admin', 'admin', 'alumni', 'guest'] as $role) {
        Role::findOrCreate($role);
    }
    $admin = User::factory()->create();
    $admin->assignRole('super-admin');

    $teks = teksHakCipta($this->actingAs($admin)->get('/dashboard')->assertOk()->getContent());

    expect($teks)->toContain('2027 © Trilogika Edutama')->not->toContain('2026 © Trilogika Edutama');
});

test('tidak ada tahun hak cipta yang ditulis statis di view (semua memakai tahun berjalan)', function () {
    $akar = base_path('resources/views');
    $pelanggaran = [];

    foreach (Finder::create()->files()->in($akar)->name('*.php') as $berkas) {
        $isi = (string) file_get_contents($berkas->getPathname());

        foreach (preg_split('/\R/', $isi) ?: [] as $no => $baris) {
            // "© 2025", "&copy; 2025", "2026 ©", "2026 &copy;", "2024 Copyright"; tahun dinamis ({{ ... }}) tidak cocok dengan pola ini.
            if (preg_match('/(©|&copy;|&#169;)\s*(19|20)\d{2}\b|\b(19|20)\d{2}\s*(©|&copy;|&#169;|Copyright)/iu', $baris)) {
                $pelanggaran[] = str_replace(base_path().'/', '', $berkas->getPathname()).':'.($no + 1).': '.trim($baris);
            }
        }
    }

    expect($pelanggaran)->toBe([]);
});
