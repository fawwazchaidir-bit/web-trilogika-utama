<?php

namespace App\Console\Commands;

use App\Models\Article;
use App\Models\Portofolio;
use App\Models\Program;
use App\Models\Surat;
use App\Support\HtmlSanitizer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Sekali jalan: bersihkan HTML WYSIWYG yang SUDAH tersimpan di database (W1 stored XSS).
 * Konten baru otomatis dibersihkan oleh mutator model; command ini untuk data lama.
 *
 * Default hanya melaporkan (dry-run). Tambahkan --force untuk benar-benar menulis.
 */
class SanitizeHtmlContent extends Command
{
    protected $signature = 'content:sanitize
                            {--dry-run : Hanya laporan, tidak menulis apa pun (default)}
                            {--force : Benar-benar menulis hasil sanitasi ke database}
                            {--only= : Batasi ke model tertentu, pisahkan dengan koma (mis. Program,Surat)}
                            {--chunk=200 : Jumlah baris per batch}';

    protected $description = 'Bersihkan HTML WYSIWYG lama (program, artikel, portofolio, surat) dengan HTMLPurifier. Default dry-run.';

    /**
     * Model => [kolom => profil purifier]. Harus sama dengan mutator di masing-masing model.
     */
    protected function targets(): array
    {
        return [
            Program::class => ['content' => HtmlSanitizer::PROFILE_EDITOR],
            Article::class => ['content' => HtmlSanitizer::PROFILE_EDITOR],
            Portofolio::class => ['content' => HtmlSanitizer::PROFILE_EDITOR],
            Surat::class => ['isi_surat' => HtmlSanitizer::PROFILE_SURAT],
        ];
    }

    public function handle(): int
    {
        $force = (bool) $this->option('force');

        if ($force && $this->option('dry-run')) {
            $this->error('Pilih salah satu: --dry-run atau --force, jangan keduanya.');

            return self::INVALID;
        }

        $chunk = max(1, (int) $this->option('chunk'));
        $only = collect(explode(',', (string) $this->option('only')))
            ->map(fn ($n) => strtolower(trim($n)))
            ->filter()
            ->all();

        $this->newLine();
        $this->warn('PERINGATAN: backup database dulu sebelum memakai --force (perubahan tidak bisa dibatalkan).');
        $this->line($force
            ? 'Mode: FORCE - hasil sanitasi AKAN ditulis ke database.'
            : 'Mode: DRY-RUN - tidak ada data yang diubah. Tambahkan --force untuk menulis.');
        $this->newLine();

        $rows = [];
        $totalChanged = 0;
        $totalErrors = 0;

        foreach ($this->targets() as $modelClass => $columns) {
            if ($only && ! in_array(strtolower(class_basename($modelClass)), $only, true)) {
                continue;
            }

            foreach ($columns as $column => $profile) {
                $stat = $this->processColumn($modelClass, $column, $profile, $chunk, $force);
                $totalChanged += $stat['changed'];
                $totalErrors += $stat['errors'];

                $rows[] = [
                    class_basename($modelClass).'.'.$column,
                    $stat['scanned'],
                    $stat['changed'],
                    $stat['risky'],
                    $stat['errors'],
                ];
            }
        }

        $this->table(['Model.kolom', 'Diperiksa', $force ? 'Diubah' : 'Akan berubah', 'Berisiko (heuristik)', 'Error'], $rows);
        $this->line('"Akan berubah" termasuk normalisasi markup yang tidak berbahaya (mis. <br> menjadi <br />, urutan atribut).');
        $this->line('"Berisiko" = mengandung script/iframe asing/on*=/javascript: dsb. yang dibuang sanitasi. Gunakan -v untuk daftar ID.');

        if (! $force && $totalChanged > 0) {
            $this->newLine();
            $this->info('Dry-run selesai. Jalankan "php artisan content:sanitize --force" (setelah backup) untuk menerapkan.');
        }

        if ($force) {
            $this->newLine();
            $this->info("Selesai. {$totalChanged} baris dibersihkan.");
        }

        if ($totalErrors > 0) {
            $this->error("{$totalErrors} baris gagal diproses (lihat pesan di atas).");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * @return array{scanned:int, changed:int, risky:int, errors:int}
     */
    protected function processColumn(string $modelClass, string $column, string $profile, int $chunk, bool $force): array
    {
        $table = (new $modelClass)->getTable();
        $stat = ['scanned' => 0, 'changed' => 0, 'risky' => 0, 'errors' => 0];

        // Query builder polos: melewati scope soft-delete (baris terhapus ikut dibersihkan),
        // mutator, event, dan timestamp updated_at.
        DB::table($table)
            ->select(['id', $column])
            ->whereNotNull($column)
            ->chunkById($chunk, function ($rows) use ($table, $column, $profile, $force, $modelClass, &$stat) {
                foreach ($rows as $row) {
                    $stat['scanned']++;
                    $original = $row->{$column};

                    try {
                        $clean = HtmlSanitizer::clean($original, $profile);

                        if ($clean === $original) {
                            continue;
                        }

                        $stat['changed']++;

                        if ($this->punyaKonstruksiBerbahaya((string) $original, (string) $clean)) {
                            $stat['risky']++;
                            if ($this->output->isVerbose()) {
                                $this->line('  berisiko: '.class_basename($modelClass)." #{$row->id}");
                            }
                        }

                        if ($force) {
                            DB::table($table)->where('id', $row->id)->update([$column => $clean]);
                        }
                    } catch (Throwable $e) {
                        $stat['errors']++;
                        $this->error('  gagal: '.class_basename($modelClass)." #{$row->id}: ".$e->getMessage());
                    }
                }
            }, 'id');

        return $stat;
    }

    /**
     * Heuristik laporan: apakah ada konstruksi berbahaya di data asli yang hilang setelah sanitasi.
     */
    protected function punyaKonstruksiBerbahaya(string $original, string $clean): bool
    {
        $pola = '/<\s*(script|object|embed|form|style|link|meta|base|svg|math|applet)\b|\son[a-z]+\s*=|(java|vb)script\s*:|data\s*:\s*text\/html/i';

        if (preg_match($pola, $original) && ! preg_match($pola, $clean)) {
            return true;
        }

        // iframe asing (bukan YouTube/Vimeo) dibuang; iframe sah tetap ada.
        return substr_count(strtolower($original), '<iframe') > substr_count(strtolower($clean), '<iframe');
    }
}
