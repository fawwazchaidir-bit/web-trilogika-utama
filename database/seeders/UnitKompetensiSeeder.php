<?php

namespace Database\Seeders;

use App\Models\UnitKompetensi;
use App\Models\Schema as SchemaModel;
use Illuminate\Database\Seeder;
use Database\Seeders\Traits\ParsesPhpMyAdminJson;

class UnitKompetensiSeeder extends Seeder
{
    use ParsesPhpMyAdminJson;

    /**
     * Run the database seeds.
     * Loads unit kompetensis from trilogika_laravel.json (PHPMyAdmin backup)
     */
    public function run(): void
    {
        $units = $this->getTableDataFromBackup('unit_kompetensis');

        if (empty($units)) {
            $this->command->warn('No unit kompetensis found in backup');
            return;
        }

        foreach ($units as $data) {
            UnitKompetensi::updateOrCreate(
                ['id' => $data['id']],
                [
                    'schema_id' => $data['schema_id'],
                    'kode' => $data['kode'],
                    'judul' => $data['judul'],
                    'jenis_standar' => $data['jenis_standar'] ?? 'SKKNI',
                    'created_at' => $data['created_at'] ?? now(),
                    'updated_at' => $data['updated_at'] ?? now(),
                ]
            );
        }

        $this->command->info('Seeded ' . count($units) . ' unit kompetensis from backup');
    }
}
