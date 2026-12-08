<?php

use App\Http\Controllers\Admin\ActivityLogController;
use App\Models\PesanProgram;
use App\Models\Program;
use App\Models\User;
use App\Services\Payment\MidtransPaymentService;
use App\Support\DashboardMetrics;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Midtrans\Config as MidtransConfig;
use Mockery\MockInterface;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;

/**
 * PR-8 (audit putaran 2, #50): "Tandai batal" massal pesanan menggantung.
 *
 * (a) Jejak audit: daftar id/order_id yang dibatalkan tercatat lewat AuditLog (muncul di halaman Log
 *     Aktivitas super-admin). Bila log aktivitas gagal ditulis, rincian yang sama ditulis ke log aplikasi
 *     level warning (produksi memakai LOG_LEVEL=warning, jadi Log::info tidak pernah tersimpan).
 * (b) Sinkron Midtrans sebelum membatalkan: pesanan yang dianggap menggantung bisa saja sudah
 *     dibayar di Midtrans (webhook terlewat dan cron sinkron hanya menjangkau 72 jam terakhir).
 *
 * API Midtrans selalu dipalsukan lewat MidtransPaymentService::fetchStatus; tidak ada jaringan nyata.
 * Waktu dibekukan di Selasa 15 Des 2026 10:00 WIB.
 */
beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-15 10:00:00', 'Asia/Jakarta'));
    Cache::flush();
    config(['midtrans.server_key' => 'SB-Mid-server-TEST']);

    foreach (['super-admin', 'admin', 'alumni', 'guest'] as $role) {
        Role::findOrCreate($role);
    }
    $this->superAdmin = User::factory()->create(['email' => 'ceo@example.test']);
    $this->superAdmin->assignRole('super-admin');
    $this->adminBiasa = User::factory()->create();
    $this->adminBiasa->assignRole('admin');

    $this->berkasLog = null;
    $this->berkasJawaban = null;
    $this->kunciServerAsli = MidtransConfig::$serverKey;
});

afterEach(function () {
    Carbon::setTestNow();
    MidtransConfig::$curlOptions = [];
    MidtransConfig::$serverKey = $this->kunciServerAsli;

    foreach ([$this->berkasLog, $this->berkasJawaban] as $berkas) {
        if ($berkas !== null && is_file($berkas)) {
            @unlink($berkas);
        }
    }
});

function tbmProgram(): Program
{
    return Program::firstOrCreate(['title' => 'Program Tandai Batal'], ['harga' => 3000000, 'content' => 'x', 'status' => 'active']);
}

/** Pesanan menggantung secara default: process_full, dibuat 10 hari lalu, punya order_id (transaksi Snap). */
function tbmPesanan(array $atribut = []): PesanProgram
{
    static $urut = 0;
    $urut++;

    $atribut += [
        'id_program' => tbmProgram()->id,
        'nama' => 'Peserta TBM '.$urut, 'email' => 'tbm'.$urut.'@example.test', 'no_hp' => '0813000'.$urut,
        'tempat_lahir' => 'Bandung', 'tgl_lahir' => '1995-03-04', 'jenis_kelamin' => 'Perempuan',
        'alamat_ktp' => 'Jl. KTP 1', 'alamat_domisili' => 'Jl. Domisili 2', 'pendidikan' => 'S1',
        'status' => 'process_full', 'harga' => 1000000, 'admin_fee' => 0,
        'order_id' => 'tbm-order-'.$urut,
        'created_at' => now()->subDays(10), 'updated_at' => now()->subDays(10),
    ];

    return PesanProgram::unguarded(fn () => PesanProgram::create($atribut));
}

/**
 * Palsukan API Midtrans. $peta: order_id => array transaksi | null (404, belum ada transaksi) | Throwable.
 * $saatDipanggil (opsional) dijalankan pada tiap panggilan, mis. untuk meniru perubahan di tengah jalan.
 *
 * @return ArrayObject daftar order_id yang ditanyakan ke Midtrans, berurutan
 */
function tbmFakeMidtrans(array $peta, ?Closure $saatDipanggil = null): ArrayObject
{
    $panggilan = new ArrayObject;

    test()->partialMock(MidtransPaymentService::class, function (MockInterface $mock) use ($peta, $panggilan, $saatDipanggil) {
        $mock->shouldReceive('fetchStatus')->andReturnUsing(function (string $orderId) use ($peta, $panggilan, $saatDipanggil) {
            $panggilan[] = $orderId;
            if ($saatDipanggil) {
                $saatDipanggil($orderId);
            }

            // null berarti 404 (sah), jadi cek kunci, bukan nilainya
            $jawaban = array_key_exists($orderId, $peta)
                ? $peta[$orderId]
                : new LogicException('Midtrans ditanya soal order tak terduga: '.$orderId);
            if ($jawaban instanceof Throwable) {
                throw $jawaban;
            }

            return $jawaban === null ? null : (object) $jawaban;
        });
    });

    return $panggilan;
}

/** Jawaban Midtrans: uang masuk, nominal cocok dengan tagihan default (Rp1.000.000, tanpa biaya admin). */
function tbmSettlement(array $ubah = []): array
{
    return $ubah + [
        'transaction_status' => 'settlement', 'fraud_status' => 'accept',
        'gross_amount' => '1000000.00', 'payment_type' => 'qris',
        'settlement_time' => '2026-12-05 10:00:00',
    ];
}

/** Arahkan log default ke berkas dengan level warning, seperti produksi (LOG_LEVEL=warning). */
function tbmCatatLogWarning(): string
{
    $path = tempnam(sys_get_temp_dir(), 'tbm-log-');
    $nama = 'tbm'.uniqid();
    config(['logging.default' => $nama, 'logging.channels.'.$nama => ['driver' => 'single', 'path' => $path, 'level' => 'warning']]);
    test()->berkasLog = $path;

    return $path;
}

/** Properti setiap entri Log Aktivitas (AuditLog) 'pesanan_batal_massal', dari yang terlama. */
function tbmEntriAudit(): array
{
    return tbmBarisAudit()->map(fn (Activity $a) => $a->properties->toArray())->all();
}

/** Baris Activity 'pesanan_batal_massal' lengkap (pelaku, jenis log, waktu). */
function tbmBarisAudit(): Illuminate\Support\Collection
{
    return Activity::query()->where('event', 'pesanan_batal_massal')->orderBy('id')->get();
}

/**
 * Konteks (array) setiap entri log APLIKASI cadangan batal massal (ditandai konteks 'aksi'). Baris lain yang ikut
 * menyebut event itu (laporan kegagalan menulis Log Aktivitas dari AuditLog) sengaja tidak dihitung.
 */
function tbmEntriLogAplikasi(string $path): array
{
    $hasil = [];
    foreach (file($path, FILE_IGNORE_NEW_LINES) ?: [] as $baris) {
        $awal = strpos($baris, '{"aksi"');
        $akhir = strrpos($baris, '}');
        if ($awal === false || $akhir === false || $akhir < $awal) {
            continue;
        }
        $konteks = json_decode(substr($baris, $awal, $akhir - $awal + 1), true);
        if (is_array($konteks) && ($konteks['aksi'] ?? null) === 'pesanan_batal_massal') {
            $hasil[] = $konteks;
        }
    }

    return $hasil;
}

/** Rusakkan penulisan Log Aktivitas: SQLite (CI) menjatuhkan tabelnya, MySQL/MariaDB mengarahkan model ke tabel yang tidak ada. */
function tbmRusakkanLogAktivitas(): void
{
    if (DB::connection()->getDriverName() === 'sqlite') {
        Schema::drop('activity_log');
    } else {
        config(['activitylog.table_name' => 'activity_log_tidak_ada']);
    }
}

/**
 * Pakai SDK Midtrans dan curl SUNGGUHAN (fetchStatus tidak dipalsukan), tetapi arahkan ke $url lokal.
 * SDK menimpa CURLOPT_URL dengan Config::$curlOptions, dan proxy lingkungan dimatikan agar tidak ada
 * jaringan sungguhan yang tersentuh. file:// meniru body respons Midtrans; port tertutup meniru jaringan gagal.
 */
function tbmArahkanSdk(string $url): void
{
    MidtransConfig::$serverKey = 'SB-Mid-server-TEST';
    MidtransConfig::$curlOptions = [CURLOPT_HTTPHEADER => [], CURLOPT_URL => $url, CURLOPT_PROXY => ''];
}

/** Respons Midtrans palsu berisi body JSON $isi (status_code di dalam body menentukan error SDK). */
function tbmSdkMenjawab(string $isi): void
{
    $path = tempnam(sys_get_temp_dir(), 'tbm-jawab-');
    file_put_contents($path, $isi);
    test()->berkasJawaban = $path;

    tbmArahkanSdk('file://'.$path);
}

/** Exception yang dilempar fetchStatus (null bila tidak melempar). */
function tbmTangkapFetchStatus(string $orderId): ?Throwable
{
    try {
        app(MidtransPaymentService::class)->fetchStatus($orderId);
    } catch (Throwable $e) {
        return $e;
    }

    return null;
}

function tbmKlik(): Illuminate\Testing\TestResponse
{
    return test()->actingAs(test()->superAdmin)->post(route('admin.dashboard.tandai-batal-menggantung'));
}

// ---------------------------------------------------------------------
// (b) Sinkron Midtrans sebelum membatalkan
// ---------------------------------------------------------------------

test('pesanan yang ternyata sudah dibayar di Midtrans tidak dibatalkan, disinkronkan jadi lunas', function () {
    $dibayar = tbmPesanan();
    $ditinggal = tbmPesanan();
    $panggilan = tbmFakeMidtrans([
        $dibayar->order_id => tbmSettlement(),
        $ditinggal->order_id => null,
    ]);

    tbmKlik()
        ->assertRedirect(route('dashboard'))
        ->assertSessionHas('success', '1 pesanan menggantung ditandai batal. 1 pesanan ternyata sudah dibayar di Midtrans dan diubah menjadi lunas (tidak dibatalkan).');

    $dibayar = $dibayar->fresh();
    expect($dibayar->status)->toBe('paid_full')
        ->and($dibayar->midtrans_status)->toBe('settlement')
        ->and($dibayar->paid_at)->not->toBeNull()
        ->and($ditinggal->fresh()->status)->toBe('canceled')
        ->and($panggilan->getArrayCopy())->toEqualCanonicalizing([$dibayar->order_id, $ditinggal->order_id]);
});

test('uang sudah masuk tetapi status belum jelas: dilewati, tidak dibatalkan, dan dihitung di pesan', function (array $jawaban) {
    $belumJelas = tbmPesanan();
    $ditinggal = tbmPesanan();
    tbmFakeMidtrans([
        $belumJelas->order_id => $jawaban,
        $ditinggal->order_id => null,
    ]);

    tbmKlik()->assertSessionHas('success', '1 pesanan menggantung ditandai batal. 1 pesanan dilewati karena uang sudah masuk atau status di Midtrans belum jelas (cek manual).');

    expect($belumJelas->fresh()->status)->toBe('process_full')
        ->and($ditinggal->fresh()->status)->toBe('canceled');
})->with([
    'settlement tetapi nominal tidak cocok' => [tbmSettlement(['gross_amount' => '1000.00'])],
    'capture menunggu review fraud' => [tbmSettlement(['transaction_status' => 'capture', 'fraud_status' => 'challenge'])],
    'authorize (dana ditahan)' => [['transaction_status' => 'authorize', 'gross_amount' => '1000000.00']],
    'refund (pernah dibayar)' => [['transaction_status' => 'refund', 'gross_amount' => '1000000.00']],
    'status tidak dikenal' => [['transaction_status' => 'aneh', 'gross_amount' => '1000000.00']],
]);

test('yang benar-benar ditinggal dibatalkan: belum ada transaksi, masih pending, atau sudah gagal di Midtrans', function () {
    $belumAda = tbmPesanan();
    $pending = tbmPesanan(['midtrans_status' => 'pending']);
    $kedaluwarsa = tbmPesanan(['status' => 'process_dp']);
    $ditolak = tbmPesanan();
    $panggilan = tbmFakeMidtrans([
        $belumAda->order_id => null,
        $pending->order_id => ['transaction_status' => 'pending', 'gross_amount' => '1000000.00'],
        $kedaluwarsa->order_id => ['transaction_status' => 'expire', 'gross_amount' => '1000000.00'],
        $ditolak->order_id => ['transaction_status' => 'deny', 'gross_amount' => '1000000.00'],
    ]);

    tbmKlik()->assertSessionHas('success', '4 pesanan menggantung ditandai batal.');

    foreach ([$belumAda, $pending, $kedaluwarsa, $ditolak] as $pesanan) {
        expect($pesanan->fresh()->status)->toBe('canceled');
    }
    // Setiap kandidat ditanyakan tepat satu kali
    expect($panggilan->getArrayCopy())->toEqualCanonicalizing([
        $belumAda->order_id, $pending->order_id, $kedaluwarsa->order_id, $ditolak->order_id,
    ]);
    expect(DashboardMetrics::menggantung()->count())->toBe(0);
});

test('gagal menghubungi Midtrans: pesanan itu tidak dibatalkan, terhitung, dan yang lain tetap diproses', function () {
    $gagal = tbmPesanan();
    $ditinggal = tbmPesanan();
    tbmFakeMidtrans([
        $gagal->order_id => new RuntimeException('CURL Error: Operation timed out'),
        $ditinggal->order_id => null,
    ]);

    tbmKlik()->assertSessionHas('success', '1 pesanan menggantung ditandai batal. 1 pesanan dilewati karena gagal menghubungi Midtrans (coba lagi nanti).');

    expect($gagal->fresh()->status)->toBe('process_full')
        ->and($ditinggal->fresh()->status)->toBe('canceled')
        // Masih menggantung, jadi bisa dicoba lagi nanti
        ->and(DashboardMetrics::menggantung()->count())->toBe(1);
});

test('kegagalan tak terduga pada satu pesanan (mis. baris hilang di tengah proses) tidak menghentikan pesanan lain', function () {
    $hilang = tbmPesanan();
    $ditinggal = tbmPesanan();
    tbmFakeMidtrans(
        [$hilang->order_id => tbmSettlement(), $ditinggal->order_id => null],
        function (string $orderId) use ($hilang) {
            // Baris terhapus permanen sesudah Midtrans dijawab: apply() gagal dengan ModelNotFoundException
            if ($orderId === $hilang->order_id) {
                PesanProgram::withTrashed()->whereKey($hilang->id)->forceDelete();
            }
        }
    );

    tbmKlik()->assertSessionHas('success', '1 pesanan menggantung ditandai batal. 1 pesanan dilewati karena gagal menghubungi Midtrans (coba lagi nanti).');

    expect($ditinggal->fresh()->status)->toBe('canceled');
});

test('pesanan tanpa transaksi Snap (tanpa order_id) atau bertipe gratis dibatalkan tanpa memanggil Midtrans', function () {
    $tanpaTransaksi = tbmPesanan(['order_id' => null]);
    $gratis = tbmPesanan(['payment_type' => 'free']);
    $panggilan = tbmFakeMidtrans([]);

    tbmKlik()->assertSessionHas('success', '2 pesanan menggantung ditandai batal.');

    expect($tanpaTransaksi->fresh()->status)->toBe('canceled')
        ->and($gratis->fresh()->status)->toBe('canceled')
        ->and($panggilan->count())->toBe(0);
});

test('hanya kandidat menggantung yang ditanyakan ke Midtrans; kategori lain tidak tersentuh', function () {
    $menggantung = tbmPesanan();
    $aktif = tbmPesanan(['created_at' => now()->subHours(5)]);
    $lunas = tbmPesanan(['status' => 'paid_full', 'paid_at' => now()->subDays(9)]);
    $perluDicek = tbmPesanan(['midtrans_status' => 'settlement']);
    $sudahBatal = tbmPesanan(['status' => 'canceled']);
    $terhapus = tbmPesanan();
    $terhapus->delete();
    $panggilan = tbmFakeMidtrans([$menggantung->order_id => null]);

    tbmKlik()->assertSessionHas('success', '1 pesanan menggantung ditandai batal.');

    expect($panggilan->getArrayCopy())->toBe([$menggantung->order_id])
        ->and($aktif->fresh()->status)->toBe('process_full')
        ->and($lunas->fresh()->status)->toBe('paid_full')
        ->and($perluDicek->fresh()->status)->toBe('process_full')
        ->and($sudahBatal->fresh()->status)->toBe('canceled')
        ->and(PesanProgram::withTrashed()->find($terhapus->id)->status)->toBe('process_full');
});

test('pesanan yang menjadi lunas di tengah proses tidak dibatalkan dan tidak masuk jejak audit', function () {
    $keduluan = tbmPesanan();
    $ditinggal = tbmPesanan();
    // Midtrans menjawab 404 untuk keduanya, tetapi webhook melunasi $keduluan sebelum pembatalan dijalankan
    tbmFakeMidtrans(
        [$keduluan->order_id => null, $ditinggal->order_id => null],
        function (string $orderId) use ($keduluan) {
            if ($orderId === $keduluan->order_id) {
                PesanProgram::whereKey($keduluan->id)->update(['status' => 'paid_full', 'paid_at' => now()]);
            }
        }
    );

    tbmKlik()->assertSessionHas('success', '1 pesanan menggantung ditandai batal. 1 pesanan dilewati karena uang sudah masuk atau status di Midtrans belum jelas (cek manual).');

    expect($keduluan->fresh()->status)->toBe('paid_full')
        ->and($ditinggal->fresh()->status)->toBe('canceled');

    $entri = tbmEntriAudit();
    expect($entri)->toHaveCount(1)
        ->and($entri[0]['id'])->toBe([$ditinggal->id])
        ->and($entri[0]['order_id'])->toBe([$ditinggal->order_id]);
});

// ---------------------------------------------------------------------
// Batas kerja per klik: jumlah pesanan, anggaran waktu, timeout per panggilan
// ---------------------------------------------------------------------

test('jumlah pesanan yang dicek ke Midtrans dibatasi per klik, sisanya dilanjutkan di klik berikutnya', function () {
    $batas = DashboardMetrics::BATAS_SINKRON_BATAL;
    $semua = collect(range(1, $batas + 3))->map(fn () => tbmPesanan());
    $panggilan = tbmFakeMidtrans($semua->mapWithKeys(fn ($p) => [$p->order_id => null])->all());

    tbmKlik()->assertSessionHas('success', $batas.' pesanan menggantung ditandai batal. 3 pesanan belum diproses karena melebihi batas per klik; tekan Tandai batal lagi untuk melanjutkan.');

    expect($panggilan->count())->toBe($batas)
        ->and(DashboardMetrics::menggantung()->count())->toBe(3);

    // Klik kedua menyelesaikan sisanya
    tbmKlik()->assertSessionHas('success', '3 pesanan menggantung ditandai batal.');
    expect(DashboardMetrics::menggantung()->count())->toBe(0)
        ->and($panggilan->count())->toBe($batas + 3);
});

test('pesanan yang gagal dicek pindah ke belakang antrean supaya klik berikutnya tidak mengulang yang sama', function () {
    $gagalA = tbmPesanan();
    $gagalB = tbmPesanan();
    $sehat = tbmPesanan();
    $panggilan = tbmFakeMidtrans([
        $gagalA->order_id => new RuntimeException('CURL Error: Operation timed out'),
        $gagalB->order_id => new RuntimeException('CURL Error: Operation timed out'),
        $sehat->order_id => null,
    ]);

    // Batas per klik 2 = tepat dua pesanan yang selalu gagal mengisi seluruh slot klik pertama
    $pertama = DashboardMetrics::tandaiBatalMenggantung($this->superAdmin, batas: 2);

    expect($pertama['dibatalkan'])->toBe(0)
        ->and($pertama['gagal_cek'])->toBe(2)
        ->and($pertama['belum_diproses'])->toBe(1)
        ->and($panggilan->getArrayCopy())->toBe([$gagalA->order_id, $gagalB->order_id]);

    // Klik kedua mendahulukan yang belum pernah dicoba, jadi pasti ada kemajuan
    $kedua = DashboardMetrics::tandaiBatalMenggantung($this->superAdmin, batas: 2);

    expect($kedua['dibatalkan'])->toBe(1)
        ->and($sehat->fresh()->status)->toBe('canceled')
        ->and($panggilan->getArrayCopy())->toBe([$gagalA->order_id, $gagalB->order_id, $sehat->order_id, $gagalA->order_id]);
});

test('gagal cek hanya menggeser urutan antrean: status dan updated_at pesanan tidak berubah', function () {
    $gagal = tbmPesanan();
    tbmFakeMidtrans([$gagal->order_id => new RuntimeException('CURL Error: Operation timed out')]);

    DashboardMetrics::tandaiBatalMenggantung($this->superAdmin);

    $gagal = $gagal->fresh();
    expect($gagal->status)->toBe('process_full')
        ->and($gagal->payment_synced_at)->toBe(now()->toDateTimeString())
        ->and($gagal->updated_at->equalTo(now()->subDays(10)))->toBeTrue();
});

test('kegagalan tak terduga saat menerapkan status juga memindahkan pesanan ke belakang antrean', function () {
    $rusak = tbmPesanan();
    tbmFakeMidtrans([$rusak->order_id => tbmSettlement()]);
    // Midtrans menjawab, tetapi menyimpan hasilnya gagal (mis. deadlock): sync() melempar, bukan mengembalikan error
    PesanProgram::saving(fn () => throw new RuntimeException('simulasi gagal simpan'));

    $hasil = DashboardMetrics::tandaiBatalMenggantung($this->superAdmin);

    $rusak = $rusak->fresh();
    expect($hasil['gagal_cek'])->toBe(1)
        ->and($rusak->status)->toBe('process_full')
        ->and($rusak->payment_synced_at)->toBe(now()->toDateTimeString());
});

test('anggaran waktu habis: pesanan yang belum sempat dicek tidak dibatalkan dan dihitung belum diproses', function () {
    $a = tbmPesanan();
    $b = tbmPesanan();
    $c = tbmPesanan();
    $panggilan = tbmFakeMidtrans(
        [$a->order_id => null, $b->order_id => null, $c->order_id => null],
        fn () => usleep(80_000) // tiap panggilan 80 ms, anggaran hanya 50 ms
    );

    $hasil = DashboardMetrics::tandaiBatalMenggantung($this->superAdmin, anggaranDetik: 0.05);

    // Satu pesanan selalu dicoba (kemajuan terjamin), sisanya menunggu klik berikutnya
    expect($panggilan->count())->toBe(1)
        ->and($hasil['dibatalkan'])->toBe(1)
        ->and($hasil['belum_diproses'])->toBe(2)
        ->and(DashboardMetrics::menggantung()->count())->toBe(2);
});

test('panggilan Midtrans memakai timeout yang dibatasi, lalu opsi curl SDK dikembalikan seperti semula', function () {
    $pesanan = tbmPesanan();
    MidtransConfig::$curlOptions = [CURLOPT_HTTPHEADER => ['X-Uji: ya']];
    $dilihat = [];
    tbmFakeMidtrans([$pesanan->order_id => null], function () use (&$dilihat) {
        $dilihat = MidtransConfig::$curlOptions;
    });

    tbmKlik()->assertSessionHas('success');

    expect($dilihat[CURLOPT_CONNECTTIMEOUT])->toBe(DashboardMetrics::CONNECT_TIMEOUT_MIDTRANS)
        ->and($dilihat[CURLOPT_TIMEOUT])->toBe(DashboardMetrics::TIMEOUT_MIDTRANS)
        // Header bawaan yang sudah ada tidak hilang (SDK menggabungkannya dengan header sendiri)
        ->and($dilihat[CURLOPT_HTTPHEADER])->toBe(['X-Uji: ya'])
        // Di luar aksi ini, alur pembayaran lain tidak terkena timeout baru
        ->and(MidtransConfig::$curlOptions)->toBe([CURLOPT_HTTPHEADER => ['X-Uji: ya']]);
});

// ---------------------------------------------------------------------
// (c) Gerbang pengaman: hanya 404 ASLI yang berarti "belum ada transaksi"
// ---------------------------------------------------------------------

test('404 asli dari Midtrans (status_code 404 di body) berarti belum ada transaksi', function () {
    tbmSdkMenjawab('{"status_code":"404","status_message":"Transaction doesn\'t exist."}');

    expect(app(MidtransPaymentService::class)->fetchStatus('tbm-order-x'))->toBeNull();
});

test('error non-404 yang pesannya kebetulan memuat angka 404 dilempar ulang, bukan dianggap belum ada transaksi', function (string $body) {
    tbmSdkMenjawab($body);

    $error = tbmTangkapFetchStatus('tbm-order-x');

    expect($error)->toBeInstanceOf(Exception::class)
        ->and($error->getMessage())->toContain('404')
        ->and($error->getCode())->not->toBe(404);
})->with([
    'otentikasi 401, id request berisi 404' => ['{"status_code":"401","status_message":"Access denied","id":"3b1f0404-aa11-4c33-9d2e-5a7b1c0e1f22"}'],
    'gateway 502, Ray ID berisi 404' => ['{"status_code":"502","status_message":"Bad gateway","ray_id":"8f2404ab"}'],
]);

test('jaringan gagal dengan pesan curl yang memuat 404 (port 404) dilempar ulang, bukan dianggap belum ada transaksi', function () {
    // Tidak ada yang mendengarkan di port 404 loopback: curl gagal tersambung, pesannya memuat "port 404"
    tbmArahkanSdk('http://127.0.0.1:404/');

    $error = tbmTangkapFetchStatus('tbm-order-x');

    expect($error)->toBeInstanceOf(Exception::class)
        ->and($error->getMessage())->toContain('CURL Error')->toContain('404')
        ->and($error->getCode())->not->toBe(404);
});

test('sync() menganggap error non-404 yang memuat angka 404 sebagai gagal cek: pesanan tidak diubah', function () {
    $pesanan = tbmPesanan();
    tbmSdkMenjawab('{"status_code":"401","status_message":"Access denied","id":"3b1f0404-aa11-4c33-9d2e-5a7b1c0e1f22"}');

    expect(app(MidtransPaymentService::class)->sync($pesanan))->toBe(MidtransPaymentService::RESULT_ERROR);

    $pesanan = $pesanan->fresh();
    expect($pesanan->status)->toBe('process_full')
        ->and($pesanan->payment_synced_at)->toBeNull();
});

test('respons HTTP 200 yang bukan JSON objek (kosong, HTML pemeliharaan, null) dilempar sebagai error, bukan dianggap belum ada transaksi', function (string $body) {
    // SDK memanggil json_decode tanpa JSON_THROW_ON_ERROR dan mengembalikan null untuk body seperti ini.
    // Null dari SDK identik dengan "belum ada transaksi" bagi pemanggil, padahal proxy/WAF/halaman
    // pemeliharaan yang menjawab 200 sama sekali tidak menjawab soal transaksi (bisa jadi sudah dibayar).
    tbmSdkMenjawab($body);

    $error = tbmTangkapFetchStatus('tbm-order-x');

    expect($error)->toBeInstanceOf(UnexpectedValueException::class)
        ->and($error->getCode())->not->toBe(404);
})->with([
    'body kosong' => [''],
    'halaman HTML pemeliharaan' => ['<html>Maintenance</html>'],
    'JSON null' => ['null'],
    'JSON skalar' => ['"ok"'],
]);

test('sync() menganggap respons 200 yang bukan JSON objek sebagai gagal cek: pesanan tidak diubah', function (string $body) {
    $pesanan = tbmPesanan();
    tbmSdkMenjawab($body);

    expect(app(MidtransPaymentService::class)->sync($pesanan))->toBe(MidtransPaymentService::RESULT_ERROR);

    $pesanan = $pesanan->fresh();
    expect($pesanan->status)->toBe('process_full')
        ->and($pesanan->payment_synced_at)->toBeNull();
})->with([
    'body kosong' => [''],
    'halaman HTML pemeliharaan' => ['<html>Maintenance</html>'],
]);

test('kegagalan sistemik Midtrans yang pesannya memuat 404 tidak membatalkan pesanan menggantung mana pun', function (string $url, ?string $body) {
    $a = tbmPesanan();
    $b = tbmPesanan();
    $body === null ? tbmArahkanSdk($url) : tbmSdkMenjawab($body);

    tbmKlik()->assertSessionHas('success', '0 pesanan menggantung ditandai batal. 2 pesanan dilewati karena gagal menghubungi Midtrans (coba lagi nanti).');

    expect($a->fresh()->status)->toBe('process_full')
        ->and($b->fresh()->status)->toBe('process_full')
        ->and(DashboardMetrics::menggantung()->count())->toBe(2);
})->with([
    'otentikasi 401, id request berisi 404' => ['', '{"status_code":"401","status_message":"Access denied","id":"3b1f0404-aa11-4c33-9d2e-5a7b1c0e1f22"}'],
    'gateway 502, Ray ID berisi 404' => ['', '{"status_code":"502","status_message":"Bad gateway","ray_id":"8f2404ab"}'],
    'jaringan gagal, pesan curl memuat port 404' => ['http://127.0.0.1:404/', null],
    'HTTP 200 body kosong (proxy/WAF)' => ['', ''],
    'HTTP 200 halaman HTML pemeliharaan' => ['', '<html>Maintenance</html>'],
]);

test('404 asli lewat SDK sungguhan tetap dianggap belum ada transaksi dan pesanannya dibatalkan', function () {
    $pesanan = tbmPesanan();
    tbmSdkMenjawab('{"status_code":"404","status_message":"Transaction doesn\'t exist."}');

    tbmKlik()->assertSessionHas('success', '1 pesanan menggantung ditandai batal.');

    expect($pesanan->fresh()->status)->toBe('canceled');
});

// ---------------------------------------------------------------------
// (a) Jejak audit di Log Aktivitas (cadangan: log aplikasi level warning)
// ---------------------------------------------------------------------

test('daftar id dan order_id yang dibatalkan tercatat di Log Aktivitas beserta pelaku dan waktu', function () {
    Log::spy();
    $batal1 = tbmPesanan();
    $batal2 = tbmPesanan(['order_id' => null]);
    $dibayar = tbmPesanan();
    tbmFakeMidtrans([$batal1->order_id => null, $dibayar->order_id => tbmSettlement()]);

    tbmKlik()->assertSessionHas('success');

    $baris = tbmBarisAudit();
    expect($baris)->toHaveCount(1);
    $catatan = $baris[0];
    $log = $catatan->properties->toArray();

    // Pelaku dan waktu datang dari kolom log (causer dan created_at), bukan dari properti
    expect($catatan->log_name)->toBe('admin')
        ->and($catatan->causer_id)->toBe($this->superAdmin->id)
        ->and($catatan->created_at->toIso8601String())->toBe(Carbon::now()->toIso8601String())
        ->and($log)->not->toHaveKeys(['pelaku_id', 'pelaku_email', 'waktu', 'aksi'])
        ->and($log['jumlah'])->toBe(2)
        ->and($log['terpotong'])->toBeFalse()
        ->and($log['id'])->toEqualCanonicalizing([$batal1->id, $batal2->id])
        // order_id yang kosong (pesanan tanpa transaksi Snap) tidak ikut sebagai nilai kosong
        ->and($log['order_id'])->toBe([$batal1->order_id])
        // Pesanan yang ternyata lunas dicatat terpisah: status-nya ikut berubah oleh aksi ini
        ->and($log['jadi_lunas_id'])->toBe([$dibayar->id]);

    // Jejak sudah ada di Log Aktivitas, jadi log aplikasi tidak perlu menuliskannya lagi
    Log::shouldNotHaveReceived('warning', fn ($pesan) => str_contains((string) $pesan, 'ditandai batal massal'));
});

test('rincian jejak mencatat tiap hasil pengecekan, dan pelaku adalah yang diteruskan walau tidak ada yang sedang login', function () {
    $batalMassal = tbmPesanan();                              // Midtrans: belum ada transaksi (404) -> dibatalkan massal
    $batalMidtrans = tbmPesanan();                            // Midtrans: expire -> dibatalkan oleh sinkron
    $lunas = tbmPesanan();                                    // Midtrans: settlement -> jadi lunas
    $perluDicek = tbmPesanan();                               // Midtrans: authorize -> dilewati, perlu ditinjau
    $gagalCek = tbmPesanan();                                 // Midtrans: error jaringan -> dilewati
    $sisa1 = tbmPesanan();                                    // di luar batas per klik
    $sisa2 = tbmPesanan();
    tbmFakeMidtrans([
        $batalMassal->order_id => null,
        $batalMidtrans->order_id => ['transaction_status' => 'expire', 'gross_amount' => '1000000.00'],
        $lunas->order_id => tbmSettlement(),
        $perluDicek->order_id => ['transaction_status' => 'authorize', 'gross_amount' => '1000000.00'],
        $gagalCek->order_id => new RuntimeException('CURL Error: Operation timed out'),
    ]);
    auth()->logout();

    // Dipanggil langsung (seperti dari console atau job): pelakunya argumen, bukan user yang sedang login
    $hasil = DashboardMetrics::tandaiBatalMenggantung($this->superAdmin, batas: 5);

    expect($hasil)->toBe(['dibatalkan' => 2, 'jadi_lunas' => 1, 'perlu_dicek' => 1, 'gagal_cek' => 1, 'belum_diproses' => 2]);

    $baris = tbmBarisAudit();
    expect($baris)->toHaveCount(1)
        ->and($baris[0]->causer_id)->toBe($this->superAdmin->id)
        ->and($baris[0]->causer_type)->toBe(User::class);

    $log = $baris[0]->properties->toArray();
    expect($log['jumlah'])->toBe(2)
        ->and($log['id'])->toEqualCanonicalizing([$batalMassal->id, $batalMidtrans->id])
        ->and($log['jumlah_batal_massal'])->toBe(1)
        ->and($log['jumlah_batal_midtrans'])->toBe(1)
        ->and($log['jumlah_jadi_lunas'])->toBe(1)
        ->and($log['jadi_lunas_id'])->toBe([$lunas->id])
        ->and($log['jumlah_dilewati'])->toBe(1)
        ->and($log['jumlah_gagal_cek'])->toBe(1)
        ->and($log['jumlah_belum_diproses'])->toBe(2);

    expect($sisa1->fresh()->status)->toBe('process_full')
        ->and($sisa2->fresh()->status)->toBe('process_full');
});

test('catatan batal massal muncul di halaman Log Aktivitas super-admin dan bisa difilter lewat event-nya', function () {
    $pesanan = tbmPesanan();
    tbmFakeMidtrans([$pesanan->order_id => null]);
    tbmKlik()->assertSessionHas('success');

    expect(ActivityLogController::EVENTS)->toContain('pesanan_batal_massal');

    $param = [
        'draw' => 1, 'start' => 0, 'length' => 50, 'search' => ['value' => '', 'regex' => 'false'],
        'order' => [['column' => 0, 'dir' => 'desc']],
        'columns' => [
            ['data' => 'created_at', 'name' => 'created_at', 'searchable' => 'true', 'orderable' => 'true'],
            ['data' => 'pelaku', 'searchable' => 'false', 'orderable' => 'false'],
            ['data' => 'jenis', 'name' => 'log_name', 'searchable' => 'true', 'orderable' => 'true'],
            ['data' => 'event', 'name' => 'event', 'searchable' => 'true', 'orderable' => 'true'],
            ['data' => 'objek', 'searchable' => 'false', 'orderable' => 'false'],
            ['data' => 'ip_address', 'name' => 'ip_address', 'searchable' => 'true', 'orderable' => 'true'],
            ['data' => 'detail', 'searchable' => 'false', 'orderable' => 'false'],
        ],
        'event' => 'pesanan_batal_massal',
    ];

    $json = $this->actingAs($this->superAdmin)
        ->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'])
        ->get(route('admin.activity-log.index').'?'.http_build_query($param))
        ->assertOk()->json();

    expect($json['data'])->toHaveCount(1)
        ->and($json['data'][0]['event'])->toBe('pesanan_batal_massal')
        ->and($json['data'][0]['pelaku'])->toContain('ceo@example.test')
        ->and(json_decode($json['data'][0]['detail'], true)['properties']['id'])->toBe([$pesanan->id]);
});

test('klik tanpa satu pun pesanan berubah (semua gagal dicek atau perlu ditinjau) tidak menulis entri jejak audit', function () {
    $gagal = tbmPesanan();
    $belumJelas = tbmPesanan();
    tbmFakeMidtrans([
        $gagal->order_id => new RuntimeException('CURL Error: Operation timed out'),
        $belumJelas->order_id => ['transaction_status' => 'authorize', 'gross_amount' => '1000000.00'],
    ]);

    tbmKlik()->assertSessionHas('success', '0 pesanan menggantung ditandai batal. 1 pesanan dilewati karena uang sudah masuk atau status di Midtrans belum jelas (cek manual). 1 pesanan dilewati karena gagal menghubungi Midtrans (coba lagi nanti).');

    // Entri "batal massal" dengan jumlah 0 menyesatkan saat audit: tidak ada yang dibatalkan
    expect(tbmEntriAudit())->toBe([])
        ->and($gagal->fresh()->status)->toBe('process_full')
        ->and($belumJelas->fresh()->status)->toBe('process_full');
});

test('pesanan yang hanya disinkronkan jadi lunas (tanpa pembatalan) tetap tercatat di jejak audit', function () {
    $dibayar = tbmPesanan();
    tbmFakeMidtrans([$dibayar->order_id => tbmSettlement()]);

    tbmKlik()->assertSessionHas('success');

    $entri = tbmEntriAudit();
    expect($entri)->toHaveCount(1)
        ->and($entri[0]['jumlah'])->toBe(0)
        ->and($entri[0]['jadi_lunas_id'])->toBe([$dibayar->id])
        ->and($entri[0]['jumlah_jadi_lunas'])->toBe(1);
});

test('daftar id yang sangat banyak dipotong di log tetapi jumlah totalnya tetap utuh', function () {
    $total = DashboardMetrics::BATAS_ID_LOG + 20;
    foreach (range(1, $total) as $i) {
        tbmPesanan(['order_id' => null]); // tanpa transaksi Snap: tidak ada panggilan jaringan
    }
    tbmFakeMidtrans([]);

    $hasil = DashboardMetrics::tandaiBatalMenggantung($this->superAdmin, batas: $total);

    expect($hasil['dibatalkan'])->toBe($total);
    $entri = tbmEntriAudit();
    expect($entri)->toHaveCount(1)
        ->and($entri[0]['jumlah'])->toBe($total)
        ->and($entri[0]['terpotong'])->toBeTrue()
        ->and($entri[0]['id'])->toHaveCount(DashboardMetrics::BATAS_ID_LOG);
});

test('Log Aktivitas gagal ditulis: pembatalan tetap berjalan dan rincian yang sama ditulis ke log aplikasi', function () {
    $path = tbmCatatLogWarning();
    $batal = tbmPesanan();
    $dibayar = tbmPesanan();
    tbmFakeMidtrans([$batal->order_id => null, $dibayar->order_id => tbmSettlement()]);
    tbmRusakkanLogAktivitas();

    // Kontrak AuditLog (#39): log yang gagal tidak menggagalkan aksi bisnis (tidak ada 500, tidak ada pengulangan klik)
    tbmKlik()->assertSessionHas('success');

    expect($batal->fresh()->status)->toBe('canceled')
        ->and($dibayar->fresh()->status)->toBe('paid_full');

    $entri = tbmEntriLogAplikasi($path);
    expect($entri)->toHaveCount(1)
        ->and($entri[0]['aksi'])->toBe('pesanan_batal_massal')
        ->and($entri[0]['pelaku_id'])->toBe($this->superAdmin->id)
        ->and($entri[0]['jumlah'])->toBe(1)
        ->and($entri[0]['id'])->toBe([$batal->id])
        ->and($entri[0]['order_id'])->toBe([$batal->order_id])
        ->and($entri[0]['jadi_lunas_id'])->toBe([$dibayar->id]);
});

test('Log Aktivitas dan log aplikasi sama-sama gagal: tidak ada pembatalan massal tanpa satu pun jejak', function () {
    $pesanan = tbmPesanan();
    tbmFakeMidtrans([$pesanan->order_id => null]);
    tbmRusakkanLogAktivitas();
    Log::shouldReceive('warning')->andThrow(new RuntimeException('disk log penuh'));
    $this->withoutExceptionHandling();

    expect(fn () => tbmKlik())->toThrow(RuntimeException::class, 'disk log penuh');

    expect($pesanan->fresh()->status)->toBe('process_full');
});

// ---------------------------------------------------------------------
// Hak akses
// ---------------------------------------------------------------------

test('admin biasa dan tamu ditolak tanpa menyentuh Midtrans maupun data', function () {
    $pesanan = tbmPesanan();
    $panggilan = tbmFakeMidtrans([$pesanan->order_id => null]);

    $this->actingAs($this->adminBiasa)
        ->post(route('admin.dashboard.tandai-batal-menggantung'))
        ->assertForbidden();

    auth()->logout();
    $this->post(route('admin.dashboard.tandai-batal-menggantung'))->assertRedirect(route('login'));

    expect($panggilan->count())->toBe(0)
        ->and($pesanan->fresh()->status)->toBe('process_full')
        ->and(tbmEntriAudit())->toBe([]);
});

test('dialog konfirmasi menjelaskan pengecekan ke Midtrans dan pembatalan bertahap tanpa menjanjikan angka', function () {
    tbmPesanan();

    $html = $this->actingAs($this->superAdmin)->get(route('dashboard'))->assertOk()->getContent();

    expect(preg_match("/onsubmit=\"return confirm\('(.*?)'\);\"/s", $html, $dialog))->toBe(1);
    expect($dialog[1])->toContain('dicek dulu ke Midtrans')
        ->toContain('tekan tombol ini lagi')
        ->and(preg_match('/\d/', str_replace('72', '', $dialog[1])))->toBe(0);
});

test('pesan hasil yang panjang tampil lebih lama di toast dashboard agar sempat dibaca', function () {
    $pendek = '2 pesanan menggantung ditandai batal.';
    $panjang = $pendek.' 1 pesanan dilewati karena gagal menghubungi Midtrans (coba lagi nanti). 3 pesanan belum diproses karena melebihi batas per klik; tekan Tandai batal lagi untuk melanjutkan.';

    $this->actingAs($this->superAdmin)->withSession(['success' => $pendek])->get(route('dashboard'))
        ->assertOk()->assertSee('duration: 3000', false);
    $this->actingAs($this->superAdmin)->withSession(['success' => $panjang])->get(route('dashboard'))
        ->assertOk()->assertSee('duration: 15000', false)->assertDontSee('duration: 3000', false);
});
