<?php

namespace Tests\Feature\Security;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

/**
 * TUGAS 2.3 - W1: command sekali jalan content:sanitize untuk data lama.
 */
class SanitizeHtmlContentCommandTest extends TestCase
{
    use RefreshDatabase;

    private const LAMA = '2020-01-01 00:00:00';

    private int $programKotor;

    private int $programBersih;

    private int $programTerhapus;

    private int $article;

    private int $portofolio;

    private int $surat;

    protected function setUp(): void
    {
        parent::setUp();

        // Supaya Artisan::call() menangkap output asli (bukan mock bekas migrate RefreshDatabase).
        $this->withoutMockingConsoleOutput();

        // Insert lewat query builder = meniru data lama yang masuk sebelum ada sanitasi.
        $program = fn (string $judul, string $isi, ?string $deleted = null) => DB::table('programs')->insertGetId([
            'title' => $judul, 'slug' => str($judul)->slug()->toString(), 'content' => $isi, 'status' => 'active',
            'created_at' => self::LAMA, 'updated_at' => self::LAMA, 'deleted_at' => $deleted,
        ]);

        $this->programKotor = $program('Program Kotor', '<p>Isi</p><script>alert(1)</script><img src="x" onerror="alert(2)">');
        $this->programBersih = $program('Program Bersih', '<h2>Judul</h2><ul><li>satu</li></ul>');
        $this->programTerhapus = $program('Program Terhapus', '<a href="javascript:alert(3)">x</a>', self::LAMA);

        $this->article = DB::table('articles')->insertGetId([
            'title' => 'Artikel Kotor', 'slug' => 'artikel-kotor', 'image' => 'x.jpg',
            'content' => '<p onclick="alert(4)">teks</p><iframe src="https://evil.example/x"></iframe>',
            'created_at' => self::LAMA, 'updated_at' => self::LAMA,
        ]);

        $this->portofolio = DB::table('portofolios')->insertGetId([
            'title' => 'Porto Kotor', 'slug' => 'porto-kotor', 'image' => 'x.jpg',
            'content' => '<p>ok</p><script>alert(5)</script>',
            'created_at' => self::LAMA, 'updated_at' => self::LAMA,
        ]);

        $this->surat = DB::table('surats')->insertGetId([
            'tipe' => 'external', 'perihal' => 'Lama', 'tanggal_surat' => '2020-01-01',
            'tujuan_nama' => 'Bapak', 'salam_pembuka' => 'Salam,',
            'isi_surat' => '<p style="text-align: justify;" onmouseover="alert(6)">Isi</p><script>alert(6)</script>',
            'penandatangan_nama' => 'A', 'penandatangan_jabatan' => 'B',
            'created_by' => User::factory()->create()->id,
            'created_at' => self::LAMA, 'updated_at' => self::LAMA,
        ]);
    }

    private int $exitCode = 0;

    private function jalankan(array $opsi = []): string
    {
        $this->exitCode = Artisan::call('content:sanitize', $opsi, $buffer = new BufferedOutput);

        return $buffer->fetch();
    }

    private function kolom(string $tabel, int $id, string $kolom): string
    {
        return DB::table($tabel)->where('id', $id)->value($kolom);
    }

    public function test_default_adalah_dry_run_dan_tidak_menulis_apa_pun(): void
    {
        $sebelum = $this->kolom('programs', $this->programKotor, 'content');

        $output = $this->jalankan();

        $this->assertSame(0, $this->exitCode);
        $this->assertStringContainsString('backup database', $output);
        $this->assertStringContainsString('DRY-RUN', $output);
        $this->assertStringContainsString('Program.content', $output);

        $this->assertSame($sebelum, $this->kolom('programs', $this->programKotor, 'content'));
        $this->assertStringContainsString('<script>', $this->kolom('articles', $this->article, 'content').$this->kolom('portofolios', $this->portofolio, 'content'));
        $this->assertStringContainsString('onmouseover', $this->kolom('surats', $this->surat, 'isi_surat'));
    }

    public function test_dry_run_melaporkan_jumlah_baris_per_model_dan_kolom(): void
    {
        $output = $this->jalankan(['--dry-run' => true]);

        // Program: 3 baris diperiksa (termasuk yang soft-delete), 2 berisiko; Article/Portofolio/Surat masing-masing 1
        $this->assertMatchesRegularExpression('/Program\.content\s*\|\s*3\s*\|\s*\d+\s*\|\s*2\s*\|\s*0/', $output);
        $this->assertMatchesRegularExpression('/Article\.content\s*\|\s*1\s*\|\s*1\s*\|\s*1\s*\|\s*0/', $output);
        $this->assertMatchesRegularExpression('/Portofolio\.content\s*\|\s*1\s*\|\s*1\s*\|\s*1\s*\|\s*0/', $output);
        $this->assertMatchesRegularExpression('/Surat\.isi_surat\s*\|\s*1\s*\|\s*1\s*\|\s*1\s*\|\s*0/', $output);
    }

    public function test_force_menulis_hasil_bersih_tanpa_menyentuh_updated_at(): void
    {
        $output = $this->jalankan(['--force' => true]);

        $this->assertSame(0, $this->exitCode);
        $this->assertStringContainsString('FORCE', $output);

        $this->assertSame('<p>Isi</p><img src="x" alt="x">', $this->kolom('programs', $this->programKotor, 'content'));
        $this->assertSame('<a>x</a>', $this->kolom('programs', $this->programTerhapus, 'content')); // soft-delete ikut dibersihkan
        $this->assertSame('<p>teks</p>', $this->kolom('articles', $this->article, 'content'));
        $this->assertSame('<p>ok</p>', $this->kolom('portofolios', $this->portofolio, 'content'));
        $this->assertSame('<p style="text-align:justify;">Isi</p>', $this->kolom('surats', $this->surat, 'isi_surat'));

        // Tidak memicu timestamp
        foreach (['programs' => $this->programKotor, 'articles' => $this->article, 'portofolios' => $this->portofolio, 'surats' => $this->surat] as $tabel => $id) {
            $this->assertSame(self::LAMA, $this->kolom($tabel, $id, 'updated_at'), "updated_at {$tabel} berubah");
        }
    }

    public function test_konten_bersih_tidak_diubah_dan_command_idempoten(): void
    {
        $this->jalankan(['--force' => true]);
        $setelahPertama = DB::table('programs')->orderBy('id')->pluck('content', 'id')->all();

        $this->assertSame('<h2>Judul</h2><ul><li>satu</li></ul>', $setelahPertama[$this->programBersih]);

        // Jalan kedua: tidak ada lagi yang berubah
        $output = $this->jalankan(['--dry-run' => true]);
        $this->assertMatchesRegularExpression('/Program\.content\s*\|\s*3\s*\|\s*0\s*\|\s*0\s*\|\s*0/', $output);
        $this->assertMatchesRegularExpression('/Surat\.isi_surat\s*\|\s*1\s*\|\s*0\s*\|\s*0\s*\|\s*0/', $output);

        $this->jalankan(['--force' => true]);
        $this->assertSame($setelahPertama, DB::table('programs')->orderBy('id')->pluck('content', 'id')->all());
    }

    public function test_opsi_only_membatasi_model(): void
    {
        $this->jalankan(['--force' => true, '--only' => 'Surat']);
        $this->assertSame(0, $this->exitCode);

        $this->assertSame('<p style="text-align:justify;">Isi</p>', $this->kolom('surats', $this->surat, 'isi_surat'));
        $this->assertStringContainsString('<script>', $this->kolom('programs', $this->programKotor, 'content'));
        $this->assertStringContainsString('<script>', $this->kolom('articles', $this->article, 'content').$this->kolom('portofolios', $this->portofolio, 'content'));
    }

    public function test_dry_run_dan_force_bersamaan_ditolak(): void
    {
        $this->jalankan(['--dry-run' => true, '--force' => true]);
        $this->assertSame(2, $this->exitCode);

        $this->assertStringContainsString('<script>', $this->kolom('programs', $this->programKotor, 'content'));
    }

    public function test_baris_dengan_kolom_null_diabaikan(): void
    {
        DB::table('surats')->where('id', $this->surat)->update(['isi_surat' => '']);

        $this->jalankan(['--force' => true]);
        $this->assertSame(0, $this->exitCode);

        $this->assertSame('', $this->kolom('surats', $this->surat, 'isi_surat'));
    }
}
