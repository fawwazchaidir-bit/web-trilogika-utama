<?php

/**
 * Dijalankan sebagai subproses oleh JadwalSubproses: hidupkan aplikasi sungguhan (App\Console\Kernel asli, tanpa subclass)
 * lalu cetak isi Schedule-nya sebagai JSON, supaya tes bisa memeriksa jenis event yang benar-benar didaftarkan di PHP
 * dengan atau tanpa proc_open.
 */
require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$daftar = array_map(fn (Illuminate\Console\Scheduling\Event $event): array => [
    'kelas' => $event::class,
    'nama' => $event->description,
    'cron' => $event->expression,
    'tanpa_tumpang_tindih' => $event->withoutOverlapping,
    'kedaluwarsa_kunci' => $event->withoutOverlapping ? $event->expiresAt : null,
    'perintah_proses' => $event->command,
], $app->make(Illuminate\Console\Scheduling\Schedule::class)->events());

echo json_encode([
    'proc_open_ada' => function_exists('proc_open'),
    'entri' => $daftar,
], JSON_UNESCAPED_SLASHES);
