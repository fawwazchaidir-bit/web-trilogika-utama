<?php

namespace Database\Seeders;

use App\Models\Program;
use App\Models\Category;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\File;
use Carbon\Carbon;
use Exception;

class ProgramSeeder extends Seeder
{
    /**
     * Run the database seeds.
     * Loads programs from trilogika_laravel.json (PHPMyAdmin backup)
     */
    public function run(): void
    {
        // Find or create the parent category (Sertifikasi BNSP)
        $parentCategory = Category::where('slug', 'sertifikasi-bnsp')->first();

        if (!$parentCategory) {
            $parentCategory = Category::create([
                'name' => 'Sertifikasi BNSP',
                'slug' => 'sertifikasi-bnsp',
                'parent_id' => null
            ]);
        }

        // Create subcategories under Sertifikasi BNSP if they don't exist
        $subcategories = [
            'metodologi-pelatihan' => 'Metodologi Pelatihan',
            'digital-marketing' => 'Digital Marketing',
            'pengembangan-kompetensi' => 'Pengembangan Kompetensi',
            'keahlian-teknis' => 'Keahlian Teknis',
            'sumber-daya-manusia' => 'Sumber Daya Manusia',
            'pengembangan-desa-wisata' => 'Pengembangan Desa Wisata',
        ];

        foreach ($subcategories as $slug => $name) {
            Category::firstOrCreate(
                ['slug' => $slug],
                [
                    'name' => $name,
                    'parent_id' => $parentCategory->id
                ]
            );
        }

        // Load from trilogika_laravel.json (PHPMyAdmin export)
        $jsonPath = database_path('seeders/backup/trilogika_laravel.json');

        if (!File::exists($jsonPath)) {
            $this->command->error("Backup file not found at: {$jsonPath}");
            return;
        }

        // Parse PHPMyAdmin JSON export
        $programs = $this->parsePhpMyAdminJson($jsonPath);

        if (empty($programs)) {
            $this->command->error("No programs found in backup");
            return;
        }

        // Keyword-based category assignment
        $categoryKeywords = [
            'Metodologi Pelatihan' => ['metodologi', 'instruktur', 'trainer', 'tot', 'pengajar vokasi', 'level 4', 'level 6', 'master trainer'],
            'Digital Marketing' => ['digital marketing', 'e-commerce'],
            'Pengembangan Kompetensi' => ['kompetensi', 'sertifikasi', 'bsnp'],
            'Keahlian Teknis' => ['web developer', 'web development', 'design grafis', 'graphic design', 'operator komputer', 'coding'],
            'Sumber Daya Manusia' => ['hrd', 'staff', 'pengurus koperasi', 'manajer'],
            'Pengembangan Desa Wisata' => ['desa wisata', 'perencanaan desa', 'pengelolaan desa', 'pengembangan desa'],
        ];

        $parentCategory = Category::where('slug', 'sertifikasi-bnsp')->first();

        // If parent doesn't exist, create it
        if (!$parentCategory) {
            $parentCategory = Category::create([
                'name' => 'Sertifikasi BNSP',
                'slug' => 'sertifikasi-bnsp',
                'parent_id' => null
            ]);
        }

        $successCount = 0;

        foreach ($programs as $programData) {
            try {
                // Determine category based on keywords
                $subCategoryName = 'Pengembangan Kompetensi'; // default
                $lowerTitle = strtolower($programData['title'] ?? '');

                foreach ($categoryKeywords as $category => $keywords) {
                    foreach ($keywords as $keyword) {
                        if (strpos($lowerTitle, strtolower($keyword)) !== false) {
                            $subCategoryName = $category;
                            break 2;
                        }
                    }
                }

                // Get the category
                $category = Category::where('name', $subCategoryName)
                    ->where('parent_id', '!=', null)
                    ->first();

                // Convert price: harga is already in numeric format from backup
                $harga = isset($programData['harga']) ? floatval($programData['harga']) : 0;
                $hargaDp = isset($programData['harga_dp']) ? floatval($programData['harga_dp']) : 0;

                // Parse dates
                $startDate = null;
                $endDate = null;

                if (!empty($programData['start_date'])) {
                    try {
                        $startDate = Carbon::parse($programData['start_date'])->format('Y-m-d');
                    } catch (Exception $e) {
                        // Date parsing failed, leave null
                    }
                }

                if (!empty($programData['end_date'])) {
                    try {
                        $endDate = Carbon::parse($programData['end_date'])->format('Y-m-d');
                    } catch (Exception $e) {
                        // Date parsing failed, leave null
                    }
                }

                // Create or update program
                Program::updateOrCreate(
                    ['slug' => $programData['slug'] ?? ''],
                    [
                        'title' => $programData['title'] ?? '',
                        'content' => $programData['content'] ?? '',
                        'image' => $programData['image'] ?? '',
                        'status' => $programData['status'] ?? 'inactive',
                        'start_date' => $startDate,
                        'end_date' => $endDate,
                        'harga' => $harga,
                        'harga_dp' => $hargaDp,
                        'link' => $programData['link'] ?? '',
                        'rundown' => $programData['rundown'] ?? null,
                        'category_id' => $category?->id,
                    ]
                );

                $successCount++;
            } catch (Exception $e) {
                $this->command->warn("Error seeding program: {$programData['title']} - {$e->getMessage()}");
            }
        }

        $this->command->info("Programs seeded successfully! ({$successCount} programs processed)");
    }

    /**
     * Parse PHPMyAdmin JSON export and extract programs table data
     */
    private function parsePhpMyAdminJson(string $filePath): array
    {
        try {
            $content = File::get($filePath);

            // Parse the large JSON file
            $json = json_decode($content, true);

            if (json_last_error() !== JSON_ERROR_NONE) {
                throw new Exception('Invalid JSON: ' . json_last_error_msg());
            }

            // PHPMyAdmin format: array with table objects
            if (!is_array($json)) {
                throw new Exception('Expected JSON array');
            }

            // Find programs table
            foreach ($json as $table) {
                if (isset($table['type']) && $table['type'] === 'table' &&
                    isset($table['name']) && $table['name'] === 'programs') {

                    if (isset($table['data']) && is_array($table['data'])) {
                        return $table['data'];
                    }
                }
            }

            throw new Exception('Programs table not found in backup');
        } catch (Exception $e) {
            $this->command->error("Error parsing JSON: {$e->getMessage()}");
            return [];
        }
    }
}

