<?php
// Script untuk mengidentifikasi semua tabel dalam file JSON export PHPMyAdmin

$jsonPath = __DIR__ . '/backup/trilogika_laravel.json';

if (!file_exists($jsonPath)) {
    echo "File tidak ditemukan: {$jsonPath}\n";
    exit(1);
}

echo "Membaca file JSON...\n";
$jsonContent = file_get_contents($jsonPath);

echo "Parsing JSON...\n";
$data = json_decode($jsonContent, true);

if (json_last_error() !== JSON_ERROR_NONE) {
    echo "Error parsing JSON: " . json_last_error_msg() . "\n";
    exit(1);
}

echo "\n=== DAFTAR TABEL ===\n";
echo str_repeat("=", 50) . "\n";

$tables = [];
foreach ($data as $item) {
    if (isset($item['type']) && $item['type'] === 'table' && isset($item['name'])) {
        $tableName = $item['name'];
        $recordCount = count($item['data'] ?? []);
        $tables[$tableName] = $recordCount;
    }
}

// Sort by name
ksort($tables);

foreach ($tables as $name => $count) {
    printf("%-40s : %6d records\n", $name, $count);
}

echo str_repeat("=", 50) . "\n";
echo "Total: " . count($tables) . " tabel\n";
