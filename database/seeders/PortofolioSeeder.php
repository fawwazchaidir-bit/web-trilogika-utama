<?php

namespace Database\Seeders;

use App\Models\Portofolio;
use Illuminate\Database\Seeder;
use Database\Seeders\Traits\ParsesPhpMyAdminJson;

class PortofolioSeeder extends Seeder
{
    use ParsesPhpMyAdminJson;

    /**
     * Run the database seeds.
     * Loads portfolios from trilogika_laravel.json (PHPMyAdmin backup)
     */
    public function run(): void
    {
        $portofolios = $this->getTableDataFromBackup('portofolios');

        if (empty($portofolios)) {
            $this->command->warn('No portfolios found in backup');
            return;
        }

        foreach ($portofolios as $data) {
            Portofolio::updateOrCreate(
                ['id' => $data['id']],
                [
                    'title' => $data['title'],
                    'slug' => $data['slug'],
                    'content' => $data['content'],
                    'image' => $data['image'] ?? null,
                    'created_at' => $data['created_at'] ?? now(),
                    'updated_at' => $data['updated_at'] ?? now(),
                ]
            );
        }

        $this->command->info('Seeded ' . count($portofolios) . ' portfolios');
    }
}
