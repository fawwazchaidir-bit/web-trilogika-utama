<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Monolog\Handler\RotatingFileHandler;

/**
 * S13: laravel.log tidak boleh membesar tanpa batas. Channel bawaan (stack)
 * harus memakai rotasi harian, dan .env.example harus mencatat level warning.
 */
test('S13: channel stack memakai daily, bukan single', function () {
    expect(config('logging.channels.stack.channels'))->toBe(['daily']);
});

test('S13: logger bawaan aplikasi memakai handler rotasi harian', function () {
    $handlers = Log::channel('stack')->getLogger()->getHandlers();

    expect($handlers)->not->toBeEmpty();
    foreach ($handlers as $handler) {
        expect($handler)->toBeInstanceOf(RotatingFileHandler::class);
    }
});

test('S13: pesan log masuk ke file harian laravel-TANGGAL.log, bukan laravel.log tunggal', function () {
    $dir = sys_get_temp_dir().'/trilogika-s13-'.uniqid();
    File::ensureDirectoryExists($dir);

    try {
        config(['logging.channels.daily.path' => $dir.'/laravel.log']);
        Log::forgetChannel('daily');
        Log::forgetChannel('stack');

        Log::channel('stack')->warning('uji rotasi S13');

        expect(file_exists($dir.'/laravel-'.now()->format('Y-m-d').'.log'))->toBeTrue();
        expect(file_exists($dir.'/laravel.log'))->toBeFalse();
    } finally {
        Log::forgetChannel('daily');
        Log::forgetChannel('stack');
        File::deleteDirectory($dir);
    }
});

test('S13: retensi file log harian dibatasi', function () {
    $hari = config('logging.channels.daily.days');

    expect($hari)->toBeInt()->toBeGreaterThan(0)->toBeLessThanOrEqual(30);
});

test('S13: .env.example memakai LOG_CHANNEL=daily dan LOG_LEVEL=warning', function () {
    $isi = file_get_contents(base_path('.env.example'));

    expect($isi)->toMatch('/^LOG_CHANNEL=daily\s*$/m');
    expect($isi)->toMatch('/^LOG_LEVEL=warning\s*$/m');
});

test('S13: checklist deploy memuat langkah produksi log', function () {
    $isi = file_get_contents(base_path('docs/CHECKLIST-DEPLOY-FINAL.md'));

    expect($isi)->toContain('LOG_CHANNEL=daily')
        ->toContain('LOG_LEVEL=warning')
        ->toContain('php artisan config:clear')
        ->toContain('laravel.log');
});
