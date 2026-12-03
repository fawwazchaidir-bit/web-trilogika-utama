<?php

namespace Tests\Feature\Routing;

use Illuminate\Support\Str;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

/**
 * Setiap nama route yang dirujuk secara literal dari kode (route('x'), to_route('x'),
 * redirect()->route('x'), URL::route('x'), Route::has('x'), routeIs('x')) harus terdaftar
 * di RouteCollection. Rujukan ke route yang tidak ada baru meledak (500) saat halamannya dirender.
 *
 * Komentar PHP dan komentar Blade ({{-- --}}) diabaikan karena tidak dieksekusi. Komentar HTML
 * TIDAK diabaikan karena Blade tetap mengevaluasinya.
 */
class RouteReferencesTest extends TestCase
{
    /**
     * Allowlist: nama route yang sengaja dirujuk walau tidak terdaftar. Wajib disertai alasan tertulis.
     * Target: kosong.
     *
     * @var array<string, string>
     */
    private const ALLOWLIST = [];

    /** Pola nama route dengan rujukan literal: nama => lokasi pertama. */
    private function kumpulkanRujukan(): array
    {
        $rujukan = [];

        foreach (['resources/views', 'app', 'routes'] as $dir) {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator(base_path($dir), RecursiveDirectoryIterator::SKIP_DOTS)
            );

            foreach ($iterator as $file) {
                if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.php')) {
                    continue;
                }

                $kode = $this->bersihkanKomentar($file->getPathname());
                $relatif = Str::after($file->getPathname(), base_path().'/');

                foreach ($this->ekstrakNama($kode) as $nama => $offset) {
                    $baris = substr_count(substr($kode, 0, $offset), "\n") + 1;
                    $rujukan[$nama][] = $relatif.':'.$baris;
                }
            }
        }

        return $rujukan;
    }

    private function bersihkanKomentar(string $path): string
    {
        $isi = file_get_contents($path);

        if (str_ends_with($path, '.blade.php')) {
            // Ganti dengan baris kosong supaya nomor baris tetap akurat.
            return preg_replace_callback('/\{\{--.*?--\}\}/s', fn ($m) => str_repeat("\n", substr_count($m[0], "\n")), $isi);
        }

        $hasil = '';
        foreach (token_get_all($isi) as $token) {
            if (is_array($token)) {
                if (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                    $hasil .= str_repeat("\n", substr_count($token[1], "\n"));

                    continue;
                }
                $hasil .= $token[1];
            } else {
                $hasil .= $token;
            }
        }

        return $hasil;
    }

    /** @return array<string, int> nama route => offset */
    private function ekstrakNama(string $kode): array
    {
        $nama = [];

        // route('x'), to_route('x'), Route::has('x'), URL::route('x'), redirect()->route('x'), Redirect::route('x').
        // `$request->route('token')` (parameter route) sengaja tidak dihitung.
        $pola = '/(?:(?<![\w>:$])(?:route|to_route)|Route::has|URL::route|Redirect::route|redirect\(\)\s*->\s*route)\s*\(\s*([\'"])([^\'"$\\\\{}]+)\1/';
        if (preg_match_all($pola, $kode, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[2] as [$n, $offset]) {
                $nama[$n] ??= $offset;
            }
        }

        // routeIs('a', 'b.*') / routeIs(['a', 'b'])
        if (preg_match_all('/->routeIs\s*\(([^)]*)\)/', $kode, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[1] as [$argumen, $offset]) {
                if (preg_match_all('/([\'"])([^\'"$\\\\{}]+)\1/', $argumen, $lit)) {
                    foreach ($lit[2] as $n) {
                        $nama[$n] ??= $offset;
                    }
                }
            }
        }

        return $nama;
    }

    public function test_semua_rujukan_route_literal_terdaftar(): void
    {
        $terdaftar = collect(app('router')->getRoutes()->getRoutesByName())->keys()->all();

        $hilang = [];
        foreach ($this->kumpulkanRujukan() as $nama => $lokasi) {
            if (array_key_exists($nama, self::ALLOWLIST)) {
                continue;
            }

            $ada = str_contains($nama, '*')
                ? collect($terdaftar)->contains(fn ($t) => Str::is($nama, $t))
                : in_array($nama, $terdaftar, true);

            if (! $ada) {
                $hilang[] = $nama.' <- '.implode(', ', $lokasi);
            }
        }

        $this->assertSame([], $hilang, "Rujukan ke route yang tidak terdaftar:\n".implode("\n", $hilang));
    }

    public function test_allowlist_kosong(): void
    {
        $this->assertSame([], self::ALLOWLIST, 'Allowlist ditargetkan kosong; perbaiki rujukannya, bukan menambah allowlist.');
    }
}
