<?php

namespace Database\Seeders\Traits;

use Illuminate\Support\Facades\File;

trait ParsesPhpMyAdminJson
{
    /**
     * Parse PHPMyAdmin JSON export and extract data for a specific table
     *
     * @param string $tableName The name of the table to extract
     * @param string|null $jsonPath Optional custom path to JSON file
     * @return array
     */
    protected function getTableDataFromBackup(string $tableName, ?string $jsonPath = null): array
    {
        $jsonPath = $jsonPath ?? database_path('seeders/backup/trilogika_laravel.json');

        if (!File::exists($jsonPath)) {
            if (property_exists($this, 'command') && $this->command) {
                $this->command->error("Backup file not found at: {$jsonPath}");
            }
            return [];
        }

        $content = File::get($jsonPath);

        // PHPMyAdmin exports as array of table objects
        // Format: [{"type":"table","name":"TABLE_NAME","database":"db_name","data":[...]}]

        // Find the table data using regex for efficiency with large files
        $pattern = '/\{"type":"table","name":"' . preg_quote($tableName, '/') . '","database":"[^"]+","data":\s*\[(.*?)\]\s*\}/s';

        if (preg_match($pattern, $content, $matches)) {
            $dataJson = '[' . $matches[1] . ']';
            $data = json_decode($dataJson, true);

            if (json_last_error() === JSON_ERROR_NONE) {
                return $data;
            }
        }

        // Fallback: try full JSON decode (slower but more reliable)
        $tables = json_decode($content, true);

        if (json_last_error() !== JSON_ERROR_NONE || !is_array($tables)) {
            // Try as newline-delimited JSON or concatenated objects
            $content = '[' . str_replace('}{', '},{', $content);
            $content = str_replace("}\n{", "},{", $content);
            $content = preg_replace('/^\[+/', '[', $content);
            $content = preg_replace('/\]+$/', ']', $content);
            $tables = json_decode($content, true);
        }

        if (!is_array($tables)) {
            return [];
        }

        foreach ($tables as $table) {
            if (isset($table['type'], $table['name'], $table['data'])
                && $table['type'] === 'table'
                && $table['name'] === $tableName
            ) {
                return $table['data'];
            }
        }

        return [];
    }

    /**
     * Get available tables in the backup
     *
     * @param string|null $jsonPath
     * @return array
     */
    protected function getAvailableTables(?string $jsonPath = null): array
    {
        $jsonPath = $jsonPath ?? database_path('seeders/backup/trilogika_laravel.json');

        if (!File::exists($jsonPath)) {
            return [];
        }

        $content = File::get($jsonPath);
        $tables = [];

        // Extract table names using regex
        preg_match_all('/"type":"table","name":"([^"]+)"/', $content, $matches);

        if (!empty($matches[1])) {
            $tables = array_unique($matches[1]);
        }

        return $tables;
    }
}
