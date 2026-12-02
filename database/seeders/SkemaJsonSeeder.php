<?php

namespace Database\Seeders;

use App\Models\Schema as SchemaModel;
use App\Models\UnitKompetensi;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\File;

/**
 * Seeder untuk mengimport data Schema dan Unit Kompetensi dari jsondata.json
 * 
 * Format jsondata.json (multiple JSON arrays concatenated):
 * - Baris dengan "No" berisi angka = Header skema baru + unit pertama
 * - Baris dengan "No" kosong = Unit kompetensi untuk skema di atasnya
 */
class SkemaJsonSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $jsonPath = database_path('seeders/backup/jsondata.json');
        
        if (!File::exists($jsonPath)) {
            $this->command->error("File tidak ditemukan: {$jsonPath}");
            return;
        }

        $this->command->info("Membaca dan mem-parse jsondata.json...");
        
        $content = File::get($jsonPath);
        
        // Parse the grouped JSON data
        $schemas = $this->parseGroupedJson($content);
        
        if (empty($schemas)) {
            $this->command->warn("Tidak ada data skema yang ditemukan.");
            return;
        }

        $this->command->info("Ditemukan " . count($schemas) . " skema.");
        
        // Insert into database
        $schemaCount = 0;
        $unitCount = 0;
        
        foreach ($schemas as $schemaData) {
            // Create or update schema
            $schema = SchemaModel::updateOrCreate(
                ['judul' => $schemaData['judul']],
                [
                    'jenis' => $schemaData['jenis'],
                    'nomor' => $schemaData['nomor'],
                    'judul' => $schemaData['judul'],
                    'deskripsi' => null,
                    'status' => 'active',
                ]
            );
            $schemaCount++;
            
            $unitCountForSchema = count($schemaData['units']);
            $this->command->line("  - {$schemaData['nomor']}: {$schemaData['judul']} ({$unitCountForSchema} units)");
            
            // Create units for this schema
            foreach ($schemaData['units'] as $unitData) {
                if (empty($unitData['kode'])) continue;
                
                UnitKompetensi::updateOrCreate(
                    [
                        'schema_id' => $schema->id,
                        'kode' => $unitData['kode'],
                    ],
                    [
                        'judul' => $unitData['judul'],
                        'jenis_standar' => 'SKKNI',
                    ]
                );
                $unitCount++;
            }
        }
        
        $this->command->info("Seeder selesai!");
        $this->command->info("  - Schemas: {$schemaCount}");
        $this->command->info("  - Unit Kompetensi: {$unitCount}");
    }
    
    /**
     * Parse the grouped JSON format from jsondata.json
     * The file contains multiple JSON arrays concatenated together
     */
    private function parseGroupedJson(string $content): array
    {
        $schemas = [];
        $schemaCounter = 0;
        
        // Split by '][' to get individual arrays
        $parts = preg_split('/\]\s*\[/', $content);
        
        foreach ($parts as $index => $part) {
            // Clean up the part
            $part = trim($part);
            if ($index === 0) {
                $part = ltrim($part, '[');
            }
            if ($index === count($parts) - 1) {
                $part = rtrim($part, ']');
            }
            $part = '[' . $part . ']';
            
            $data = json_decode($part, true);
            
            if (json_last_error() !== JSON_ERROR_NONE) {
                $this->command->warn("Error parsing JSON bagian " . ($index + 1) . ": " . json_last_error_msg());
                continue;
            }
            
            // Process rows in this part
            $currentSchemaIdx = null;
            
            foreach ($data as $row) {
                $no = trim($row['No'] ?? '');
                $skemaPelatihan = trim($row['Skema Pelatihan'] ?? '');
                $kodeUnit = trim($row['Kode Unit Kompetensi'] ?? '');
                $judulUnit = trim($row['Judul Unit Kompetensi'] ?? '');
                
                // Skip completely empty rows
                if (empty($skemaPelatihan) && empty($kodeUnit)) {
                    continue;
                }
                
                // Check if this is a new schema (has "No" value AND "Skema Pelatihan")
                if ($no !== '' && $skemaPelatihan !== '') {
                    $schemaCounter++;
                    $schemas[] = [
                        'judul' => $skemaPelatihan,
                        'nomor' => 'SCM-' . str_pad($schemaCounter, 3, '0', STR_PAD_LEFT),
                        'jenis' => 'Pelatihan',
                        'units' => []
                    ];
                    $currentSchemaIdx = count($schemas) - 1;
                }
                
                // Add unit if present (could be on same row as schema header OR subsequent row)
                if ($kodeUnit !== '' && $currentSchemaIdx !== null) {
                    $schemas[$currentSchemaIdx]['units'][] = [
                        'kode' => $kodeUnit,
                        'judul' => $judulUnit,
                    ];
                }
            }
        }
        
        return $schemas;
    }
}
