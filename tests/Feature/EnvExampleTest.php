<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * S5: .env.example harus selalu sinkron dengan config/*.php dan tidak boleh
 * memuat rahasia, supaya developer/vendor baru tahu env apa yang dibutuhkan.
 */
class EnvExampleTest extends TestCase
{
    /** @return array<string> key yang dibaca config/*.php lewat env() */
    private function keyDiConfig(): array
    {
        $keys = [];
        foreach (glob(base_path('config/*.php')) as $file) {
            preg_match_all('/env\(\s*[\'"]([A-Z][A-Z0-9_]*)[\'"]/', file_get_contents($file), $m);
            $keys = array_merge($keys, $m[1]);
        }

        return array_values(array_unique($keys));
    }

    /** @return array{aktif: array<string,string>, komentar: array<string>} */
    private function envExample(): array
    {
        $aktif = [];
        $komentar = [];

        foreach (file(base_path('.env.example'), FILE_IGNORE_NEW_LINES) as $line) {
            if (preg_match('/^([A-Z][A-Z0-9_]*)=(.*)$/', $line, $m)) {
                $aktif[$m[1]] = trim($m[2], " \"'");
            } elseif (preg_match('/^#\s([A-Z][A-Z0-9_]*)=/', $line, $m)) {
                $komentar[] = $m[1];
            }
        }

        return compact('aktif', 'komentar');
    }

    public function test_setiap_env_di_config_ada_di_env_example(): void
    {
        $example = $this->envExample();
        $terdaftar = array_merge(array_keys($example['aktif']), $example['komentar']);

        $hilang = array_diff($this->keyDiConfig(), $terdaftar);

        $this->assertSame([], array_values($hilang), 'Key env di config/ yang belum ada di .env.example: '.implode(', ', $hilang));
    }

    public function test_setiap_key_aktif_di_env_example_dipakai_config(): void
    {
        $example = $this->envExample();

        $tidakDipakai = array_diff(array_keys($example['aktif']), $this->keyDiConfig());

        $this->assertSame([], array_values($tidakDipakai), 'Key di .env.example yang tidak dibaca config/: '.implode(', ', $tidakDipakai));
    }

    public function test_env_example_tidak_berisi_nilai_rahasia(): void
    {
        $aktif = $this->envExample()['aktif'];

        foreach ($aktif as $key => $nilai) {
            if (preg_match('/(_KEY|_SECRET|_PASSWORD|_TOKEN)$/', $key)) {
                $this->assertSame('', $nilai, "{$key} di .env.example harus kosong");
            }
        }
    }

    public function test_default_aman_untuk_produksi(): void
    {
        $aktif = $this->envExample()['aktif'];

        $this->assertSame('false', $aktif['APP_DEBUG']);
        $this->assertSame('true', $aktif['SESSION_SECURE_COOKIE']);
        $this->assertSame('', $aktif['TRUSTED_PROXIES']);
        $this->assertSame('false', $aktif['MIDTRANS_IS_PRODUCTION']);
        // Meta Pixel mati secara bawaan dan tidak menyala di luar production.
        $this->assertSame('false', $aktif['META_PIXEL_ENABLED']);
        $this->assertSame('false', $aktif['META_PIXEL_ALLOW_NON_PRODUCTION']);
    }

    public function test_env_example_ikut_git(): void
    {
        $this->assertFileExists(base_path('.env.example'));
        $this->assertStringContainsString('!.env.example', file_get_contents(base_path('.gitignore')));
    }

    public function test_file_sisa_debugging_sudah_dihapus(): void
    {
        foreach ([
            'check_roles.php',
            'htaccess',
            'database/seeders/list_tables.php',
            'public/mazer/assets/compiled/css/layout-rtl-backup.css',
            'public/mazer/assets/compiled/css/layout-rtl-backup.rtl.css',
        ] as $file) {
            $this->assertFileDoesNotExist(base_path($file), "{$file} seharusnya sudah dihapus");
        }
    }
}
