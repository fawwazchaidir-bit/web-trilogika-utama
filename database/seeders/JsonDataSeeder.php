<?php

namespace Database\Seeders;

use App\Casts\KurikulumJson;
use App\Models\PesanProgram;
use Illuminate\Database\Seeder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

class JsonDataSeeder extends Seeder
{
    /**
     * Tabel-tabel yang akan di-seed dari file JSON export.
     * 
     * Dikecualikan:
     * - Tabel wilayah (provinces, regencies, districts, villages) - data terlalu besar
     * - Tabel sistem (migrations, failed_jobs, password_reset_tokens, etc)
     * - Tabel kosong
     * - Tabel users & related (agar data admin login tidak terhapus)
     */
    protected array $tablesToSeed = [
        // Auth & Users - DIKECUALIKAN agar admin login tetap ada
        // 'roles',             // dikecualikan
        // 'users',             // dikecualikan
        // 'user_data',         // dikecualikan
        // 'model_has_roles',   // dikecualikan
        // 'social_accounts',   // dikecualikan

        // Content
        'tags',                 // 13 records
        'articles',             // 40 records
        'article_tag',          // 11 records
        'portofolios',          // 44 records

        // Programs & Sertifikasi
        'programs',             // 114 records
        // 'schemas',              // 1 records
        // 'unit_kompetensis',     // 3 records
        'pesan_programs',       // 506 records
        'testimonials',

        // Data Peserta
        // 'bukti_persyaratans',   // 15 records
        // 'data_pekerjaans',      // 2 records
        // 'data_sertifikasis',    // 2 records

        // Facebook Integration
        'fb_ads',               // 3 records
        'fb_messages',          // 70 records
    ];

    /**
     * Tabel-tabel yang harus di-truncate terlebih dahulu.
     * Urutan penting untuk menghindari constraint FK (child tables first).
     * 
     * DIKECUALIKAN: users, roles, model_has_roles, user_data, social_accounts
     * agar data admin login tetap tersimpan.
     */
    protected array $tablesToTruncate = [
        // FK dependencies first (child tables)
        'article_tag',
        // 'model_has_roles',   // dikecualikan - terkait users
        // 'social_accounts',   // dikecualikan - terkait users
        // 'user_data',         // dikecualikan - terkait users
        // Outbox integrasi FMS (beserta riwayat percobaannya) merujuk pembayaran_pesanan dan pesan_programs, jadi harus dikosongkan
        // LEBIH DULU dari keduanya: FK dimatikan di bawah, sehingga baris outbox yang tertinggal menempel ke pembayaran BARU yang
        // kebetulan memakai id sama (pembayaran_pesanan_id UNIQUE). Akibatnya pembayaran baru itu tidak pernah dilaporkan ke FMS
        // (dianggap "sudah ada") dan payload beku peserta lama dikirim ulang. Tidak perlu diisi ulang: pembayaran hasil backfill
        // bersumber migrasi, dan data lama tidak pernah dilaporkan ke FMS.
        'fms_outbox_percobaan',
        'fms_outbox',
        // Riwayat pembayaran harus ikut dikosongkan: FK dimatikan di bawah, jadi baris yatim yang tertinggal akan
        // menempel ke pesanan BARU yang kebetulan memakai id yang sama. Isi ulang lewat `php artisan pembayaran:backfill`.
        'pembayaran_pesanan',
        'pesan_programs',
        // 'bukti_persyaratans',
        // 'data_pekerjaans',
        // 'data_sertifikasis',
        // 'unit_kompetensis',
        'fb_messages',
        'fb_ads',
        'testimonials',

        // Then parent tables
        'articles',
        'tags',
        'portofolios',
        // 'schemas',
        'programs',
        // 'users',             // dikecualikan - data admin login
        // 'roles',             // dikecualikan - terkait users
    ];

    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $jsonPath = database_path('seeders/backup/trilogika_laravel.json');

        if (!File::exists($jsonPath)) {
            $this->command->error("File JSON tidak ditemukan: {$jsonPath}");
            return;
        }

        $this->command->info("Membaca dan mem-parse file JSON...");

        $jsonContent = File::get($jsonPath);
        $data = json_decode($jsonContent, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            $this->command->error("Error parsing JSON: " . json_last_error_msg());
            return;
        }

        // Extract tabel dari struktur JSON PHPMyAdmin
        $tables = $this->extractTables($data);

        if (empty($tables)) {
            $this->command->error("Tidak ada tabel yang ditemukan dalam file JSON.");
            return;
        }

        $this->command->info("Ditemukan " . count($tables) . " tabel dalam file JSON.");

        // Disable foreign key checks untuk memudahkan truncate
        DB::statement('SET FOREIGN_KEY_CHECKS=0;');

        // Truncate tabel yang akan di-seed
        $this->truncateTables();

        // Seed data untuk setiap tabel
        foreach ($this->tablesToSeed as $tableName) {
            if (isset($tables[$tableName]) && !empty($tables[$tableName])) {
                $this->seedTable($tableName, $tables[$tableName]);
            } else {
                $this->command->warn("Tabel '{$tableName}' tidak ditemukan atau kosong dalam JSON.");
            }
        }

        // Re-enable foreign key checks
        DB::statement('SET FOREIGN_KEY_CHECKS=1;');

        $this->command->info("Seeder selesai!");
    }

    /**
     * Extract data tabel dari struktur JSON PHPMyAdmin export.
     */
    protected function extractTables(array $data): array
    {
        $tables = [];

        foreach ($data as $item) {
            if (isset($item['type']) && $item['type'] === 'table' && isset($item['name'])) {
                $tableName = $item['name'];
                $tableData = $item['data'] ?? [];
                $tables[$tableName] = $tableData;
            }
        }

        return $tables;
    }

    /**
     * Truncate (hapus semua data) dari tabel-tabel yang akan di-seed.
     */
    protected function truncateTables(): void
    {
        $this->command->info("Menghapus data lama dari tabel...");

        foreach ($this->tablesToTruncate as $table) {
            try {
                if (DB::getSchemaBuilder()->hasTable($table)) {
                    DB::table($table)->truncate();
                    $this->command->line("  - Truncated: {$table}");
                }
            } catch (\Exception $e) {
                $this->command->warn("  - Gagal truncate {$table}: " . $e->getMessage());
            }
        }
    }

    /**
     * Seed data ke tabel.
     */
    protected function seedTable(string $tableName, array $data): void
    {
        if (empty($data)) {
            return;
        }

        $this->command->info("Seeding tabel '{$tableName}' dengan " . count($data) . " records...");

        try {
            // Insert data in chunks untuk menghindari memory issues
            $chunks = array_chunk($data, 100);

            foreach ($chunks as $chunk) {
                // Convert string values ke tipe yang sesuai jika perlu
                $cleanedChunk = array_map(function ($row) use ($tableName) {
                    // Riwayat pembayaran tidak ikut di backup (dan tabelnya dikosongkan di atas): ringkasan pesanan yang ikut
                    // masuk akan menyimpang dari buku dan dilewati backfill. Dibuang supaya `pembayaran:backfill` membangunnya.
                    if ($tableName === 'pesan_programs') {
                        $row = Arr::except($row, PesanProgram::KOLOM_RINGKASAN_PEMBAYARAN);
                    }

                    return $this->cleanRowData($row);
                }, $chunk);

                DB::table($tableName)->insert($cleanedChunk);
            }

            $this->command->line("  - Berhasil: {$tableName} (" . count($data) . " records)");
        } catch (\Exception $e) {
            $this->command->error("  - Gagal seed {$tableName}: " . $e->getMessage());
        }
    }

    /**
     * Bersihkan dan konversi data row.
     */
    protected function cleanRowData(array $row): array
    {
        $cleaned = [];

        foreach ($row as $key => $value) {
            // Konversi null string ke actual null
            if ($value === 'null' || $value === '') {
                $cleaned[$key] = null;
            }
            // programs.kurikulum: backup lama bisa berisi JSON ter-encode ganda
            elseif ($key === 'kurikulum' && is_string($value) && KurikulumJson::kanonik($value) !== null) {
                $cleaned[$key] = KurikulumJson::kanonik($value);
            }
            // Handle numeric strings
            elseif (is_string($value) && is_numeric($value) && !str_contains($value, ' ')) {
                // Tetap sebagai string untuk ID dan field yang perlu string
                $cleaned[$key] = $value;
            } else {
                $cleaned[$key] = $value;
            }
        }

        return $cleaned;
    }
}
