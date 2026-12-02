<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\Partner;

class PartnerSeeder extends Seeder
{
    public function run(): void
    {
        $dir = public_path('image/partner');
        if (!is_dir($dir)) {
            $this->command->warn("Direktori tidak ditemukan: {$dir}. Lewati seeding partner.");
            return;
        }

        $files = array_values(array_filter(scandir($dir), function ($f) use ($dir) {
            return !in_array($f, ['.', '..']) && is_file($dir . DIRECTORY_SEPARATOR . $f);
        }));

        if (empty($files)) {
            $this->command->warn('Tidak ada file gambar di public/image/partner.');
        }

        foreach ($files as $file) {
            $title = pathinfo($file, PATHINFO_FILENAME);
            $content = 'Partner kerjasama: ' . $title;

            Partner::updateOrCreate(
                ['title' => $title],
                [
                    'image' => $file,
                    'content' => $content,
                ]
            );
        }
    }
}
