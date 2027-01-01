<?php

use App\Providers\AppServiceProvider;
use App\Services\Fms\FmsKonfigurasi;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Konfigurasi integrasi FMS: mati secara bawaan, menyala hanya bila semua syarat lengkap, dan tidak pernah mematikan
 * situs bila kredensial kosong. Tidak ada jaringan nyata.
 */
const FMS_KEY_ID_UJI = 'fmsk_0123456789abcdef0123';

/** Konfigurasi lengkap yang sah; $ubah menimpa sebagian. */
function fmsKonfigurasiLengkap(array $ubah = []): void
{
    config(['fms' => array_replace(config('fms'), [
        'enabled' => true,
        'base_url' => 'https://keuangan.example.id',
        'key_id' => FMS_KEY_ID_UJI,
        'secret' => 'fmss_rahasia-uji-jangan-bocor',
        'go_live_date' => '2027-01-01',
    ], $ubah)]);
}

/**
 * Jalankan $kerjakan dengan seluruh variabel FMS_* dihapus dari lingkungan proses ($_ENV, $_SERVER, dan getenv), lalu pulihkan.
 * env() membaca ketiganya, jadi tanpa ini nilai bawaan config/fms.php bercampur dengan isi .env mesin yang menjalankan tes:
 * .env hasil salinan .env.example memuat FMS_BASE_URL= (kosong, hasilnya '' bukan null), dan .env staging memuat kredensial
 * sungguhan. Yang diuji tes "config bawaan" adalah bawaan berkasnya, bukan isi .env siapa pun.
 */
function fmsTanpaEnv(Closure $kerjakan): mixed
{
    $semula = ['env' => [], 'server' => [], 'proses' => []];

    foreach ([['env', $_ENV], ['server', $_SERVER], ['proses', getenv()]] as [$tempat, $isi]) {
        foreach ($isi as $kunci => $nilai) {
            if (is_string($kunci) && str_starts_with($kunci, 'FMS_')) {
                $semula[$tempat][$kunci] = $nilai;
            }
        }
    }

    foreach (array_unique([...array_keys($semula['env']), ...array_keys($semula['server']), ...array_keys($semula['proses'])]) as $kunci) {
        unset($_ENV[$kunci], $_SERVER[$kunci]);
        putenv($kunci);
    }

    try {
        return $kerjakan();
    } finally {
        foreach ($semula['env'] as $kunci => $nilai) {
            $_ENV[$kunci] = $nilai;
        }

        foreach ($semula['server'] as $kunci => $nilai) {
            $_SERVER[$kunci] = $nilai;
        }

        foreach ($semula['proses'] as $kunci => $nilai) {
            putenv($kunci.'='.$nilai);
        }
    }
}

/**
 * Seperti fmsTanpaEnv(), tetapi dengan variabel FMS_* tertentu DIISI ($env: nama => nilai teks, seperti yang dibaca dari .env),
 * di $_ENV, $_SERVER, dan getenv(). Semua variabel FMS_* lain dihapus, dan keadaan semula dipulihkan sesudahnya.
 */
function fmsDenganEnv(array $env, Closure $kerjakan): mixed
{
    return fmsTanpaEnv(function () use ($env, $kerjakan) {
        foreach ($env as $kunci => $nilai) {
            putenv($kunci.'='.$nilai);
            $_ENV[$kunci] = $_SERVER[$kunci] = $nilai;
        }

        try {
            return $kerjakan();
        } finally {
            foreach (array_keys($env) as $kunci) {
                putenv($kunci);
                unset($_ENV[$kunci], $_SERVER[$kunci]);
            }
        }
    });
}

beforeEach(function () {
    Cache::flush();
});

it('mati secara bawaan: .env.example memuat FMS_ENABLED=false dan semua kredensial kosong', function () {
    $env = [];
    foreach (file(base_path('.env.example'), FILE_IGNORE_NEW_LINES) as $baris) {
        if (preg_match('/^(FMS_[A-Z_]+)=(.*)$/', $baris, $m)) {
            $env[$m[1]] = trim($m[2], " \"'");
        }
    }

    expect($env['FMS_ENABLED'])->toBe('false')
        ->and($env['FMS_EMAIL_ENABLED'])->toBe('false')
        ->and($env['FMS_BASE_URL'])->toBe('')
        ->and($env['FMS_KEY_ID'])->toBe('')
        ->and($env['FMS_SECRET'])->toBe('')
        ->and($env['FMS_GO_LIVE_DATE'])->toBe('')
        ->and($env['FMS_RETRY_HARI'])->toBe('7')
        ->and($env['FMS_PERCOBAAN_RETENSI_HARI'])->toBe('90')
        // Keputusan pemilik D8 (22 Des 2026): retensi payload 90 hari (bukan 365 hari).
        ->and($env['FMS_PAYLOAD_RETENSI_HARI'])->toBe('90');
});

it('config bawaan: fitur dan email mati, tanpa kredensial, batas waktu sesuai kontrak', function () {
    // Bawaan berkas config, bukan isi .env mesin ini: lihat fmsTanpaEnv(). Lulus untuk .env gaya CI maupun hasil salinan .env.example.
    $fms = fmsTanpaEnv(fn () => require base_path('config/fms.php'));

    expect($fms['enabled'])->toBeFalse()
        ->and($fms['email_enabled'])->toBeFalse()
        ->and($fms['base_url'])->toBeNull()
        ->and($fms['key_id'])->toBeNull()
        ->and($fms['secret'])->toBeNull()
        ->and($fms['go_live_date'])->toBeNull()
        ->and($fms['connect_timeout'])->toBe(5)
        ->and($fms['timeout'])->toBe(15)
        ->and($fms['pdf_timeout'])->toBe(30)
        ->and($fms['batch'])->toBe(25)
        ->and($fms['email_batch'])->toBe(10)
        ->and($fms['retry_hari'])->toBe(7)
        ->and($fms['percobaan_retensi_hari'])->toBe(90)
        ->and($fms['payload_retensi_hari'])->toBe(90);
});

it('kredensial kosong ("" dari .env hasil salinan .env.example) diperlakukan sama dengan tidak diisi (null)', function (?string $kosong) {
    fmsKonfigurasiLengkap(['base_url' => $kosong, 'key_id' => $kosong, 'secret' => $kosong, 'go_live_date' => $kosong]);
    $konfigurasi = app(FmsKonfigurasi::class);

    expect($konfigurasi->aktif())->toBeFalse()
        ->and($konfigurasi->baseUrl())->toBeNull()
        ->and($konfigurasi->keyId())->toBeNull()
        ->and($konfigurasi->secret())->toBeNull()
        ->and($konfigurasi->goLive())->toBeNull()
        ->and($konfigurasi->kekurangan())->toBe(['FMS_BASE_URL', 'FMS_KEY_ID', 'FMS_SECRET', 'FMS_GO_LIVE_DATE']);
})->with(['null' => [null], 'string kosong' => ['']]);

it('tidak aktif dan tidak berisik pada bawaan (sakelar mati)', function () {
    // Bawaan berkas config, bukan isi .env mesin ini (.env staging dapat memuat FMS_ENABLED=true): lihat fmsTanpaEnv().
    config(['fms' => fmsTanpaEnv(fn () => require base_path('config/fms.php'))]);
    Log::spy();

    expect(app(FmsKonfigurasi::class)->aktif())->toBeFalse();

    Log::shouldNotHaveReceived('warning');
});

it('aktif hanya bila sakelar menyala dan seluruh konfigurasi lengkap', function () {
    fmsKonfigurasiLengkap();

    expect(app(FmsKonfigurasi::class)->aktif())->toBeTrue()
        ->and(app(FmsKonfigurasi::class)->kekurangan())->toBe([]);
});

it('sakelar mati mematikan fitur walau konfigurasi lengkap', function () {
    fmsKonfigurasiLengkap(['enabled' => false]);

    expect(app(FmsKonfigurasi::class)->aktif())->toBeFalse();
});

it('setiap kekurangan konfigurasi mematikan fitur dan disebut namanya', function (array $ubah, string $kunciEnv) {
    fmsKonfigurasiLengkap($ubah);

    expect(app(FmsKonfigurasi::class)->aktif())->toBeFalse()
        ->and(app(FmsKonfigurasi::class)->kekurangan())->toBe([$kunciEnv]);
})->with([
    'base_url kosong' => [['base_url' => ''], 'FMS_BASE_URL'],
    'base_url berpath' => [['base_url' => 'https://keuangan.example.id/prefiks'], 'FMS_BASE_URL'],
    'key_id kosong' => [['key_id' => ''], 'FMS_KEY_ID'],
    'key_id bukan bentuk FMS' => [['key_id' => 'kunci-sembarang'], 'FMS_KEY_ID'],
    'secret kosong' => [['secret' => ''], 'FMS_SECRET'],
    'secret hanya spasi' => [['secret' => '   '], 'FMS_SECRET'],
    'go-live kosong' => [['go_live_date' => ''], 'FMS_GO_LIVE_DATE'],
    'go-live bukan tanggal' => [['go_live_date' => 'besok'], 'FMS_GO_LIVE_DATE'],
    'go-live tanggal tidak ada' => [['go_live_date' => '2027-02-31'], 'FMS_GO_LIVE_DATE'],
    'go-live format lain' => [['go_live_date' => '01-01-2027'], 'FMS_GO_LIVE_DATE'],
]);

it('kredensial kosong saat sakelar menyala: fitur mati dan SATU warning log berisi nama kunci tanpa nilai', function () {
    Log::spy();
    fmsKonfigurasiLengkap(['key_id' => '', 'secret' => '', 'go_live_date' => '']);

    $konfigurasi = app(FmsKonfigurasi::class);
    $konfigurasi->aktif();
    $konfigurasi->aktif();
    $konfigurasi->aktif();

    Log::shouldHaveReceived('warning')->once()->withArgs(function (string $pesan, array $konteks) {
        return str_contains($pesan, 'FMS')
            && $konteks === ['perlu_diperbaiki' => ['FMS_KEY_ID', 'FMS_SECRET', 'FMS_GO_LIVE_DATE']];
    });
});

it('warning konfigurasi tidak pernah memuat nilai rahasia atau url', function () {
    Log::spy();
    fmsKonfigurasiLengkap(['go_live_date' => '']);

    app(FmsKonfigurasi::class)->aktif();

    Log::shouldHaveReceived('warning')->once()->withArgs(function (string $pesan, array $konteks) {
        $teks = $pesan.json_encode($konteks);

        return ! str_contains($teks, 'fmss_rahasia-uji-jangan-bocor')
            && ! str_contains($teks, FMS_KEY_ID_UJI)
            && ! str_contains($teks, 'keuangan.example.id');
    });
});

it('base_url dinormalkan menjadi origin tanpa garis miring akhir; path, query, userinfo, dan skema lain ditolak', function (string $nilai, ?string $diharapkan) {
    fmsKonfigurasiLengkap(['base_url' => $nilai]);

    expect(app(FmsKonfigurasi::class)->baseUrl())->toBe($diharapkan);
})->with([
    'origin biasa' => ['https://keuangan.example.id', 'https://keuangan.example.id'],
    'garis miring akhir' => ['https://keuangan.example.id/', 'https://keuangan.example.id'],
    'huruf besar dan spasi' => ['  HTTPS://Keuangan.Example.ID  ', 'https://keuangan.example.id'],
    'dengan port' => ['https://keuangan.example.id:8443', 'https://keuangan.example.id:8443'],
    'http di non-produksi' => ['http://localhost:3000', 'http://localhost:3000'],
    'ada path' => ['https://keuangan.example.id/api', null],
    'ada query' => ['https://keuangan.example.id?x=1', null],
    'ada fragmen' => ['https://keuangan.example.id#a', null],
    'ada userinfo' => ['https://admin:sandi@keuangan.example.id', null],
    'skema ftp' => ['ftp://keuangan.example.id', null],
    'tanpa skema' => ['keuangan.example.id', null],
    'kosong' => ['', null],
]);

it('di produksi hanya https yang diterima sebagai base_url', function () {
    $semula = app()->environment();
    app()->detectEnvironment(fn () => 'production');

    try {
        fmsKonfigurasiLengkap(['base_url' => 'http://keuangan.example.id']);
        expect(app(FmsKonfigurasi::class)->baseUrl())->toBeNull();

        fmsKonfigurasiLengkap(['base_url' => 'https://keuangan.example.id']);
        expect(app(FmsKonfigurasi::class)->baseUrl())->toBe('https://keuangan.example.id');
    } finally {
        app()->detectEnvironment(fn () => $semula);
    }
});

it('go-live adalah awal tanggal WIB dan menjadi batas pelaporan yang inklusif', function () {
    fmsKonfigurasiLengkap(['go_live_date' => '2027-01-01']);
    $konfigurasi = app(FmsKonfigurasi::class);

    expect($konfigurasi->goLive()->toIso8601String())->toBe('2027-01-01T00:00:00+07:00')
        ->and($konfigurasi->sesudahGoLive(Carbon::parse('2026-12-31 23:59:59', 'Asia/Jakarta')))->toBeFalse()
        ->and($konfigurasi->sesudahGoLive(Carbon::parse('2027-01-01 00:00:00', 'Asia/Jakarta')))->toBeTrue()
        ->and($konfigurasi->sesudahGoLive(Carbon::parse('2027-01-01 00:00:01', 'Asia/Jakarta')))->toBeTrue()
        // 17:00 UTC tanggal 31 Desember = 00:00 WIB tanggal 1 Januari: zona waktu pembanding tidak memengaruhi hasil.
        ->and($konfigurasi->sesudahGoLive(Carbon::parse('2026-12-31 16:59:59', 'UTC')))->toBeFalse()
        ->and($konfigurasi->sesudahGoLive(Carbon::parse('2026-12-31 17:00:00', 'UTC')))->toBeTrue();
});

it('tanpa go-live tidak ada pembayaran yang masuk masa pelaporan', function () {
    fmsKonfigurasiLengkap(['go_live_date' => '']);

    expect(app(FmsKonfigurasi::class)->goLive())->toBeNull()
        ->and(app(FmsKonfigurasi::class)->sesudahGoLive(Carbon::now()))->toBeFalse();
});

it('batas waktu tidak pernah kurang dari satu detik', function () {
    config(['fms.timeout' => 0, 'fms.connect_timeout' => -3, 'fms.pdf_timeout' => 0]);
    $konfigurasi = app(FmsKonfigurasi::class);

    expect($konfigurasi->timeout())->toBe(1)
        ->and($konfigurasi->connectTimeout())->toBe(1)
        ->and($konfigurasi->pdfTimeout())->toBe(1);
});

it('konfigurasi FMS tidak menjadi rahasia wajib produksi (kredensial kosong tidak mematikan situs)', function () {
    expect(AppServiceProvider::REQUIRED_PRODUCTION_CONFIG)->toBe(['midtrans.server_key']);
});

// ---------------------------------------------------------------------------------------------------------------------
// Retensi dari .env: nilai kosong atau tidak sah tidak boleh menjadi "1 hari" (data terhapus sehari kemudian, tidak dapat dipulihkan)
// ---------------------------------------------------------------------------------------------------------------------

it('FMS_PAYLOAD_RETENSI_HARI dan FMS_PERCOBAAN_RETENSI_HARI dari env: bilangan bulat >= 1 dipakai, selain itu kembali ke 90', function (string $nilai, int $harapan) {
    $fms = fmsDenganEnv(['FMS_PAYLOAD_RETENSI_HARI' => $nilai, 'FMS_PERCOBAAN_RETENSI_HARI' => $nilai], fn () => require base_path('config/fms.php'));

    expect($fms['payload_retensi_hari'])->toBe($harapan)
        ->and($fms['percobaan_retensi_hari'])->toBe($harapan);

    config(['fms' => $fms]);

    expect(app(FmsKonfigurasi::class)->payloadRetensiHari())->toBe($harapan)
        ->and(app(FmsKonfigurasi::class)->percobaanRetensiHari())->toBe($harapan);
})->with([
    'sembilan puluh' => ['90', 90],
    'tiga puluh' => ['30', 30],
    'satu' => ['1', 1],
    'seribu' => ['1000', 1000],
    'dengan spasi' => [' 45 ', 45],
    'kosong (hasil salinan .env.example yang dikosongkan)' => ['', 90],
    'nol' => ['0', 90],
    'negatif' => ['-5', 90],
    'huruf' => ['abc', 90],
    'campuran angka dan huruf' => ['9O', 90],
    'pecahan' => ['3.5', 90],
    'notasi ilmiah' => ['1e1', 90],
    'spasi saja' => ['   ', 90],
]);

it('FMS_PAYLOAD_RETENSI_HARI dan FMS_PERCOBAAN_RETENSI_HARI tidak diatur: bawaan 90', function () {
    $fms = fmsTanpaEnv(fn () => require base_path('config/fms.php'));

    config(['fms' => $fms]);

    expect(app(FmsKonfigurasi::class)->payloadRetensiHari())->toBe(90)
        ->and(app(FmsKonfigurasi::class)->percobaanRetensiHari())->toBe(90);
});

it('retensi() membaca config yang disuntik langsung dengan aturan yang sama (bukan int >= 1 kembali ke 90)', function (mixed $nilai, int $harapan) {
    config(['fms.payload_retensi_hari' => $nilai, 'fms.percobaan_retensi_hari' => $nilai]);

    expect(app(FmsKonfigurasi::class)->payloadRetensiHari())->toBe($harapan)
        ->and(app(FmsKonfigurasi::class)->percobaanRetensiHari())->toBe($harapan);
})->with([
    'satu' => [1, 1],
    'tiga puluh' => [30, 30],
    'string angka' => ['30', 30],
    'nol' => [0, 90],
    'negatif' => [-1, 90],
    'null' => [null, 90],
    'kosong' => ['', 90],
    'huruf' => ['abc', 90],
    'pecahan' => [30.5, 90],
    'string pecahan' => ['30.5', 90],
    'boolean' => [true, 90],
    'larik' => [[30], 90],
]);
