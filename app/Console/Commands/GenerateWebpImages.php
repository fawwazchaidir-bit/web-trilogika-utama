<?php

namespace App\Console\Commands;

use App\Support\ImageOptimizer;
use Illuminate\Console\Command;
use Symfony\Component\Finder\Finder;

/**
 * Backfill salinan WebP untuk gambar unggahan yang sudah ada sebelum optimasi ini dipasang
 * (sampul program, artikel, portofolio, kategori, logo mitra). Aman diulang: berkas yang
 * sudah punya .webp dilewati. Berkas asli tidak pernah diubah atau dihapus.
 */
class GenerateWebpImages extends Command
{
    /** Folder di public/ beserta lebar maksimum salinan WebP-nya. */
    private const FOLDERS = [
        'image/program' => ImageOptimizer::MAX_WIDTH,
        'image/article' => ImageOptimizer::MAX_WIDTH,
        'image/portofolio' => ImageOptimizer::MAX_WIDTH,
        'image/category' => ImageOptimizer::MAX_WIDTH,
        'image/partner' => 640,
    ];

    protected $signature = 'images:webp
                            {--folder=* : Batasi ke folder ini saja (mis. image/partner); default semua folder unggahan}
                            {--force : Buat ulang meski .webp sudah ada}
                            {--dry-run : Hanya tampilkan yang akan dikonversi}';

    protected $description = 'Buat salinan WebP (foto.jpg.webp) untuk gambar unggahan agar halaman lebih ringan';

    public function handle(): int
    {
        if (! ImageOptimizer::supported()) {
            $this->error('PHP GD di server ini tidak mendukung WebP (imagewebp). Aktifkan ekstensi gd dengan WebP, atau minta hosting mengaktifkannya.');

            return self::FAILURE;
        }

        // Perintah CLI boleh memakai memori lebih besar dari request web (php.ini CLI di hosting sering 128M).
        $limit = ImageOptimizer::memoryLimitBytes();
        if ($limit >= 0 && $limit < 512 * 1048576) {
            @ini_set('memory_limit', '512M');
        }

        $folders = $this->option('folder') ?: array_keys(self::FOLDERS);
        $unknown = array_diff($folders, array_keys(self::FOLDERS));
        if ($unknown) {
            $this->error('Folder tidak dikenal: '.implode(', ', $unknown).'. Pilihan: '.implode(', ', array_keys(self::FOLDERS)));

            return self::FAILURE;
        }

        $dry = (bool) $this->option('dry-run');
        $force = (bool) $this->option('force');
        $converted = $skipped = $failed = 0;
        $before = $after = 0;
        $tooBig = [];

        foreach ($folders as $folder) {
            $dir = public_path($folder);
            if (! is_dir($dir)) {
                continue;
            }

            $files = (new Finder)->files()->in($dir)->depth(0)->name('/\.(jpe?g|png)$/i');
            foreach ($files as $file) {
                $path = $file->getPathname();

                if (! $force && is_file(ImageOptimizer::webpPath($path))) {
                    $skipped++;

                    continue;
                }

                // Gambar raksasa / memori kurang dilewati SEBELUM didecode: satu berkas besar tidak boleh
                // mematikan seluruh proses (kehabisan memori GD bersifat fatal) atau membuat perintah macet.
                $reason = ImageOptimizer::skipReason($path);
                if (in_array($reason, [ImageOptimizer::SKIP_TOO_MANY_PIXELS, ImageOptimizer::SKIP_MEMORY], true)) {
                    $tooBig[] = $folder.'/'.$file->getFilename().' ('.$reason.')';
                    $failed++;

                    continue;
                }

                if ($dry) {
                    $this->line('akan dikonversi: '.$folder.'/'.$file->getFilename());
                    $converted++;

                    continue;
                }

                // Batas waktu per berkas (bukan per proses) dan lepaskan memori antar berkas.
                @set_time_limit(60);
                $webp = ImageOptimizer::optimize($path, self::FOLDERS[$folder]);
                gc_collect_cycles();
                if ($webp) {
                    $converted++;
                    $before += filesize($path);
                    $after += filesize($webp);
                } else {
                    // Tidak ada hasil: gambar tidak mengecil, format tidak didukung, atau gagal diproses.
                    $failed++;
                }
            }
        }

        foreach ($tooBig as $line) {
            $this->warn('dilewati: '.$line.'. Perkecil dulu fotonya (maks '.number_format(ImageOptimizer::MAX_PIXELS / 1_000_000, 0).' megapiksel) atau naikkan memory_limit PHP.');
        }

        $this->info(sprintf('%s: %d dikonversi, %d sudah ada, %d dilewati/gagal.', $dry ? 'Dry-run' : 'Selesai', $converted, $skipped, $failed));
        if (! $dry && $converted > 0) {
            $this->info(sprintf('Ukuran %.1f MB -> %.1f MB.', $before / 1048576, $after / 1048576));
        }

        return self::SUCCESS;
    }
}
