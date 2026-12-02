<?php

namespace Database\Seeders;

use App\Models\Schema as SchemaModel;
use Illuminate\Database\Seeder;
use Database\Seeders\Traits\ParsesPhpMyAdminJson;

class SchemaSeeder extends Seeder
{
    use ParsesPhpMyAdminJson;

    /**
     * Run the database seeds.
     * Loads schemas from trilogika_laravel.json (PHPMyAdmin backup)
     */
    public function run(): void
    {
        $schemas = $this->getTableDataFromBackup('schemas');

        if (empty($schemas)) {
            $this->command->warn('No schemas found in backup, seeding defaults');
            $this->seedDefaults();
            return;
        }

        foreach ($schemas as $data) {
            SchemaModel::updateOrCreate(
                ['id' => $data['id']],
                [
                    'jenis' => $data['jenis'],
                    'nomor' => $data['nomor'],
                    'judul' => $data['judul'],
                    'deskripsi' => $data['deskripsi'] ?? null,
                    'status' => $data['status'] ?? 'active',
                    'created_at' => $data['created_at'] ?? now(),
                    'updated_at' => $data['updated_at'] ?? now(),
                ]
            );
        }

        $this->command->info('Seeded ' . count($schemas) . ' schemas from backup');
    }

    /**
     * Seed default schemas if backup is empty
     */
    private function seedDefaults(): void
    {
        $defaults = [
            [
                'jenis' => 'Pelatihan',
                'nomor' => 'SCM-001',
                'judul' => 'Junior Web Developer',
                'deskripsi' => 'Pelatihan pengembangan aplikasi web dasar.',
                'status' => 'active',
            ],
            [
                'jenis' => 'Pelatihan',
                'nomor' => 'SCM-002',
                'judul' => 'Digital Marketing Specialist',
                'deskripsi' => 'Pelatihan pemasaran digital dan strategi media sosial.',
                'status' => 'active',
            ],
        ];

        foreach ($defaults as $schema) {
            SchemaModel::updateOrCreate(
                ['nomor' => $schema['nomor']],
                $schema
            );
        }

        $this->command->info('Seeded ' . count($defaults) . ' default schemas');
    }
}
