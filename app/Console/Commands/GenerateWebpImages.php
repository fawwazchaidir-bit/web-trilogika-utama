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

                if ($dry) {
                    $this->line('akan dikonversi: '.$folder.'/'.$file->getFilename());
                    $converted++;

                    continue;
                }

                $webp = ImageOptimizer::optimize($path, self::FOLDERS[$folder]);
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

        $this->info(sprintf('%s: %d dikonversi, %d sudah ada, %d dilewati/gagal.', $dry ? 'Dry-run' : 'Selesai', $converted, $skipped, $failed));
        if (! $dry && $converted > 0) {
            $this->info(sprintf('Ukuran %.1f MB -> %.1f MB.', $before / 1048576, $after / 1048576));
        }

        return self::SUCCESS;
    }
}
