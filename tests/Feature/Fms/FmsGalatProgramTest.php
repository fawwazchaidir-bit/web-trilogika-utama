<?php

use App\Models\FmsOutbox;
use App\Models\FmsOutboxPercobaan;
use App\Models\PembayaranPesanan;
use App\Services\Fms\FmsAlasan;
use App\Services\Fms\FmsBackoff;
use App\Services\Fms\FmsGalatInfrastruktur;
use App\Services\Fms\FmsKirimUlang;
use App\Services\Fms\FmsPengirimOutbox;
use App\Services\Fms\FmsRingkasan;
use App\Support\AuditLog;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\LostConnectionException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Monolog\Handler\TestHandler;
use Tests\Support\FmsFixtures as FX;
use Tests\Support\PembayaranFixtures as F;

/**
 * Galat program tak terduga pada SATU baris outbox (keputusan pemilik R-8, F-2; melanjutkan temuan K-W5). Sebelum perbaikan: satu baris
 * racun (mis. penulisan riwayatnya selalu gagal) menghentikan seluruh putaran, dicoba lagi tiap lima menit tanpa batas
 * (percobaan naik 1, 2, 3, ...), tidak pernah masuk "perlu tindakan", dan tetap FAILED_RETRYABLE walau jam melompat
 * melewati FMS_RETRY_HARI. Sesudahnya: baris lain tetap diproses di putaran yang SAMA, galat ke-3 beruntun pada baris yang
 * sama menjadi NEEDS_ADMIN/GALAT_PROGRAM, dan galat INFRASTRUKTUR (database putus, deadlock) tetap menghentikan putaran
 * tanpa menghabiskan jatah baris mana pun. Jam dibekukan dengan Carbon::setTestNow; semua HTTP dipalsukan.
 *
 * Racun dibuat dengan pendengar FmsOutboxPercobaan::creating yang melempar hanya untuk satu baris: riwayat ditulis SETELAH
 * POST, jadi inilah galat yang paling licin (FMS sudah menerima, web tidak bisa mencatat) dan sekaligus bukti bahwa hitungan
 * galat tidak boleh bergantung pada riwayat percobaan.
 */
beforeEach(function () {
    F::siapkanPeran();
    Cache::flush();
    Mail::fake();
    config(['midtrans.server_key' => 'SB-Mid-server-TEST']);
    app()->instance(FmsBackoff::class, new FmsBackoff(fn () => 0.5));
    Carbon::setTestNow(Carbon::parse('2026-12-08 10:00:00', 'Asia/Jakarta'));
    $this->admin = F::admin();
    $this->superAdmin = F::superAdmin();
});

afterEach(function () {
    FmsOutboxPercobaan::flushEventListeners();
    FmsOutbox::flushEventListeners();
    PembayaranPesanan::flushEventListeners();
});

// ---------------------------------------------------------------------------------------------------------------------
// Bantu
// ---------------------------------------------------------------------------------------------------------------------

/** Baris outbox baru dengan peserta unik (urutan pembuatan = urutan pengiriman). */
function gpBaris(string $nama): FmsOutbox
{
    static $urut = 0;
    $urut++;

    return FX::outboxSiap('FULL', ['nama' => $nama, 'email' => "gp{$urut}@example.com"], ['transaction_id' => 'trx-gp-'.$urut]);
}

function gpSegar(FmsOutbox $baris): FmsOutbox
{
    return FmsOutbox::query()->findOrFail($baris->id);
}

/** Satu putaran pengirim (jam dibekukan, jadi anggaran waktu tidak pernah habis). */
function gpPutar(): FmsRingkasan
{
    return app(FmsPengirimOutbox::class)->jalankan(25, 40);
}

function gpMaju(int $menit): void
{
    Carbon::setTestNow(Carbon::now()->addMinutes($menit));
}

/**
 * Racunkan satu baris: penulisan riwayat POST-nya melempar $galat selama sakelar hidup (riwayat ULANG milik tombol admin
 * tidak ikut, supaya tombol tetap dapat dipakai). Pesan galat bawaan SENGAJA memuat data peserta: tes membuktikan pesan
 * itu tidak pernah masuk kolom outbox maupun log.
 */
function gpRacun(FmsOutbox $baris, ?Throwable $galat = null): ArrayObject
{
    $sakelar = new ArrayObject(['hidup' => true]);
    $galat ??= new RuntimeException('galat uji untuk budi@example.com, Budi Santoso, 081234567890');

    FmsOutboxPercobaan::creating(function (FmsOutboxPercobaan $riwayat) use ($baris, $sakelar, $galat) {
        if ($sakelar['hidup'] && $riwayat->tipe === FmsOutboxPercobaan::TIPE_POST && (int) $riwayat->fms_outbox_id === $baris->id) {
            throw $galat;
        }
    });

    return $sakelar;
}

/**
 * Galat uji menurut jenisnya. Dibuat di sini (bukan di dataset) supaya dataset hanya berisi teks.
 */
function gpGalat(string $jenis): Throwable
{
    $driver = function (string $pesan, array $info): PDOException {
        $e = new PDOException($pesan);
        $e->errorInfo = $info;

        return $e;
    };

    return match ($jenis) {
        'putus' => new PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away'),
        'deadlock' => new QueryException('mysql', 'insert into `fms_outbox_percobaan` (...) values (?)', ['Budi Santoso'],
            $driver('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction', ['40001', 1213, 'Deadlock found when trying to get lock; try restarting transaction'])),
        'query-putus' => new QueryException('mysql', 'insert into `fms_outbox_percobaan` (...) values (?)', ['Budi Santoso'],
            $driver('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away', ['HY000', 2006, 'MySQL server has gone away'])),
        'ditolak' => $driver('SQLSTATE[08006] [7] could not connect', ['08006', 7, 'could not connect']),
        'refused' => new PDOException('SQLSTATE[HY000] [2002] Connection refused'),
        'terkunci' => new PDOException('SQLSTATE[HY000]: General error: 5 database is locked'),
        'lock-timeout' => new PDOException('SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded; try restarting transaction'),
        'lost-connection' => new LostConnectionException('koneksi hilang'),
        'deadlock-laravel' => new DeadlockException('deadlock'),
        'kode-1040' => $driver('x', ['HY000', 1040, 'Too many connections']),
        'dibungkus' => new RuntimeException('dibungkus', 0, new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock')),
        'unik' => new QueryException('sqlite', 'insert into x', [], $driver('SQLSTATE[23000]: Integrity constraint violation: 19 UNIQUE constraint failed', ['23000', 19, 'UNIQUE constraint failed'])),
        'teks-peserta' => new QueryException('mysql', 'insert into x (instansi) values (?)', ['Lost connection server has gone away'],
            $driver('SQLSTATE[22001]: String data, right truncated: 1406 Data too long for column', ['22001', 1406, 'Data too long for column'])),
        'runtime-mirip' => new RuntimeException('server has gone away'),
        'typeerror' => new TypeError('bug'),
        'argumen' => new InvalidArgumentException('bug'),
    };
}

function gpLogUji(): TestHandler
{
    $handler = new TestHandler;
    Log::getLogger()->pushHandler($handler);

    return $handler;
}

function gpTeksLog(TestHandler $handler): string
{
    return json_encode(array_map(fn ($r) => [$r->message, $r->context], $handler->getRecords())) ?: '';
}

/** Tiga galat program beruntun pada satu baris racun (jam maju lima menit tiap putaran); mengembalikan penampung permintaan FMS. */
function gpEskalasikan(FmsOutbox $racun): void
{
    foreach ([0, 5, 5] as $maju) {
        gpMaju($maju);
        gpPutar();
    }

    expect(gpSegar($racun)->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN);
}

/** Parameter DataTables minimal untuk daftar pendaftar dengan kolom FMS. */
function gpParamDaftar(array $tambahan = []): array
{
    $kolom = [
        ['data' => 'DT_RowIndex', 'orderable' => false, 'searchable' => false],
        ['data' => 'nama'],
        ['data' => 'created_at'],
        ['data' => 'program.title'],
        ['data' => 'pembayaran', 'orderable' => false, 'searchable' => false],
        ['data' => 'status'],
        ['data' => 'fms', 'orderable' => false, 'searchable' => false],
        ['data' => 'action', 'orderable' => false, 'searchable' => false],
    ];

    return array_merge([
        'draw' => 1,
        'start' => 0,
        'length' => 100,
        'search' => ['value' => '', 'regex' => 'false'],
        'columns' => array_map(fn ($k) => [
            'data' => $k['data'], 'name' => '',
            'searchable' => ($k['searchable'] ?? true) ? 'true' : 'false',
            'orderable' => ($k['orderable'] ?? true) ? 'true' : 'false',
            'search' => ['value' => '', 'regex' => 'false'],
        ], $kolom),
        'order' => [['column' => 2, 'dir' => 'desc']],
    ], $tambahan);
}

// ---------------------------------------------------------------------------------------------------------------------
// Baris racun tidak menghalangi baris lain
// ---------------------------------------------------------------------------------------------------------------------

it('baris macet tidak menghalangi baris lain pada putaran yang SAMA, dan putaran tidak berhenti', function () {
    $racun = gpBaris('Peserta Racun');
    $b = gpBaris('Peserta B');
    $c = gpBaris('Peserta C');
    gpRacun($racun);
    $rekam = FX::palsukan([FX::sukses(201)]);

    $ringkasan = gpPutar();

    $segar = gpSegar($racun);
    expect(gpSegar($b)->status_sinkron)->toBe(FmsOutbox::SENT)
        ->and(gpSegar($c)->status_sinkron)->toBe(FmsOutbox::SENT)
        ->and($segar->status_sinkron)->toBe(FmsOutbox::FAILED_RETRYABLE)
        ->and($segar->alasan)->toBe('GALAT_PROGRAM_1')
        ->and($segar->pesan_terakhir)->toBe(FmsAlasan::pesan('GALAT_PROGRAM_1'))
        ->and($segar->locked_until)->toBeNull()
        ->and($segar->next_attempt_at->equalTo(now()->addMinutes(5)))->toBeTrue()
        ->and($ringkasan->dapat('galat'))->toBe(1)
        ->and($ringkasan->dapat('terkirim'))->toBe(2)
        ->and($ringkasan->berhenti)->toBeNull()
        ->and(count($rekam))->toBe(3);
});

it('galat program tidak mengubah hitungan percobaan POST: nilainya kembali ke sebelum klaim (tidak naik 1, 2, 3)', function () {
    $racun = gpBaris('Peserta Racun');
    gpRacun($racun);
    FX::palsukan([FX::sukses(201)]);

    gpPutar();
    expect(gpSegar($racun)->percobaan)->toBe(0);

    gpMaju(5);
    gpPutar();
    expect(gpSegar($racun)->percobaan)->toBe(0)->and(gpSegar($racun)->alasan)->toBe('GALAT_PROGRAM_2');
});

it('dua galat program lalu balasan yang tak dikenal: batas tiga percobaan dan backoff tetap dari awal (hitungan POST tidak tercemar)', function () {
    $racun = gpBaris('Peserta Racun');
    $sakelar = gpRacun($racun);
    FX::palsukan([FX::sukses(201)]);

    gpPutar();
    gpMaju(5);
    gpPutar();
    expect(gpSegar($racun)->alasan)->toBe('GALAT_PROGRAM_2');

    // Bug diperbaiki; FMS menjawab sesuatu yang tidak dikenali (batas tiga percobaan). Bila galat program ikut menaikkan
    // percobaan, baris ini langsung NEEDS_ADMIN di percobaan pertama yang sebenarnya.
    $sakelar['hidup'] = false;
    FX::palsukan([[418, [], []]]);
    gpMaju(5);
    gpPutar();

    $segar = gpSegar($racun);
    expect($segar->status_sinkron)->toBe(FmsOutbox::FAILED_RETRYABLE)
        ->and($segar->alasan)->toBe(FmsAlasan::RESPONS_TIDAK_DIKENAL)
        ->and($segar->percobaan)->toBe(1)
        ->and($segar->next_attempt_at->equalTo(now()->addSeconds(60)))->toBeTrue();
});

// ---------------------------------------------------------------------------------------------------------------------
// Eskalasi setelah tiga galat beruntun
// ---------------------------------------------------------------------------------------------------------------------

it('tiga galat program beruntun pada satu baris: NEEDS_ADMIN/GALAT_PROGRAM dengan pesan katalog, lease dilepas, tanpa jadwal, dan tidak dicoba lagi', function () {
    $racun = gpBaris('Peserta Racun');
    gpBaris('Peserta B');
    gpRacun($racun);
    $rekam = FX::palsukan([FX::sukses(201)]);

    gpPutar();
    expect(gpSegar($racun)->alasan)->toBe('GALAT_PROGRAM_1');
    gpMaju(5);
    $ringkasan2 = gpPutar();
    expect(gpSegar($racun)->alasan)->toBe('GALAT_PROGRAM_2')->and($ringkasan2->dapat('perlu_admin'))->toBe(0);
    $sebelumEskalasi = gpSegar($racun)->updated_at;
    gpMaju(5);
    $ringkasan3 = gpPutar();

    $segar = gpSegar($racun);
    expect($segar->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN)
        ->and($segar->alasan)->toBe(FmsAlasan::GALAT_PROGRAM)
        ->and($segar->pesan_terakhir)->toBe(FmsAlasan::pesan(FmsAlasan::GALAT_PROGRAM))
        ->and($segar->locked_until)->toBeNull()
        ->and($segar->next_attempt_at)->toBeNull()
        ->and($segar->percobaan)->toBe(0)
        ->and($ringkasan3->dapat('perlu_admin'))->toBe(1)
        ->and($ringkasan3->dapat('galat'))->toBe(1)
        ->and($ringkasan3->berhenti)->toBeNull()
        // updated_at ikut diperbarui pada perpindahan ke NEEDS_ADMIN (waktu eskalasi)
        ->and($segar->updated_at->equalTo(now()))->toBeTrue()
        ->and($segar->updated_at->greaterThan($sebelumEskalasi))->toBeTrue();

    // Sesudah itu tidak dicoba lagi: tidak ada POST baru berapa pun putarannya, juga setelah jam melompat jauh.
    $posSebelum = count($rekam);

    foreach ([1, 5, 60, 60 * 24, 60 * 24 * 8] as $maju) {
        gpMaju($maju);
        gpPutar();
    }

    expect(count($rekam))->toBe($posSebelum)->and(gpSegar($racun)->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN);
});

it('setiap perpindahan karena galat program menyentuh updated_at pada saat penulisannya (bukan hanya saat klaim)', function () {
    $racun = gpBaris('Peserta Racun');
    // Jam bergerak 30 detik di tengah pemrosesan baris, jadi waktu klaim dan waktu penulisan hasil berbeda. updated_at pada
    // baris yang dieskalasi harus waktu eskalasi (penulisan lewat query Eloquent), bukan waktu klaim.
    FmsOutboxPercobaan::creating(fn () => Carbon::setTestNow(Carbon::now()->addSeconds(30)));
    gpRacun($racun);
    FX::palsukan([FX::sukses(201)]);

    gpPutar();
    $galat1 = gpSegar($racun);
    expect($galat1->alasan)->toBe('GALAT_PROGRAM_1')->and($galat1->updated_at->equalTo(now()))->toBeTrue();

    gpMaju(5);
    gpPutar();
    gpMaju(5);
    gpPutar();

    $segar = gpSegar($racun);
    expect($segar->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN)
        ->and($segar->updated_at->equalTo(now()))->toBeTrue()
        ->and($segar->updated_at->greaterThan($galat1->updated_at->copy()->addMinutes(10)))->toBeTrue();
});

it('lompat jam melewati FMS_RETRY_HARI tidak membuat baris macet selamanya: tetap berakhir di NEEDS_ADMIN/GALAT_PROGRAM', function () {
    $racun = gpBaris('Peserta Racun');
    gpRacun($racun);
    FX::palsukan([FX::sukses(201)]);

    gpPutar();
    gpMaju(60 * 24 * 8);
    gpPutar();
    gpMaju(5);
    gpPutar();

    $segar = gpSegar($racun);
    expect($segar->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN)->and($segar->alasan)->toBe(FmsAlasan::GALAT_PROGRAM);
});

it('galat sementara FMS (5xx dan jaringan) di sela memutus rangkaian dan tidak ikut dihitung', function () {
    $racun = gpBaris('Peserta Racun');
    $sakelar = gpRacun($racun);
    FX::palsukan([FX::sukses(201)]);

    gpPutar(); // galat program ke-1
    expect(gpSegar($racun)->alasan)->toBe('GALAT_PROGRAM_1');

    // Gangguan sementara: riwayat dapat ditulis (bug tidak muncul di jalur ini), baris dijadwalkan ulang oleh backoff biasa.
    $sakelar['hidup'] = false;
    FX::palsukan([FX::galat(502, 'BAD_GATEWAY')]);
    gpMaju(5);
    gpPutar();
    expect(gpSegar($racun)->alasan)->toBe('HTTP_502')->and(gpSegar($racun)->status_sinkron)->toBe(FmsOutbox::FAILED_RETRYABLE);

    FX::palsukan([new ConnectionException('timeout')]);
    gpMaju(5);
    gpPutar();
    expect(gpSegar($racun)->alasan)->toBe('JARINGAN');

    // Rangkaian dimulai dari awal: galat program ke-1 dan ke-2 belum mengeskalasi. Bila gangguan di sela ikut dihitung (atau
    // hitungan lama bertahan), baris ini sudah NEEDS_ADMIN pada putaran kedua.
    $sakelar['hidup'] = true;
    FX::palsukan([FX::sukses(201)]);
    gpMaju(60);
    gpPutar();
    expect(gpSegar($racun)->alasan)->toBe('GALAT_PROGRAM_1');
    gpMaju(5);
    gpPutar();
    expect(gpSegar($racun)->status_sinkron)->toBe(FmsOutbox::FAILED_RETRYABLE)->and(gpSegar($racun)->alasan)->toBe('GALAT_PROGRAM_2');

    gpMaju(5);
    gpPutar();
    expect(gpSegar($racun)->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN)->and(gpSegar($racun)->alasan)->toBe(FmsAlasan::GALAT_PROGRAM);
});

it('galat program yang muncul SEBELUM POST (pra-cek) juga dihitung per baris dan tidak menghalangi baris lain', function () {
    $racun = gpBaris('Peserta Racun');
    $b = gpBaris('Peserta B');
    $rekam = FX::palsukan([FX::sukses(201)]);

    // Pra-cek membaca baris buku pembayaran: meledak hanya untuk buku milik baris racun (mis. bug pada data baris itu).
    PembayaranPesanan::retrieved(function (PembayaranPesanan $buku) use ($racun) {
        if ($buku->id === $racun->pembayaran_pesanan_id) {
            throw new LogicException('galat uji sebelum POST');
        }
    });

    $ringkasan = gpPutar();

    expect(gpSegar($racun)->alasan)->toBe('GALAT_PROGRAM_1')
        ->and(gpSegar($b)->status_sinkron)->toBe(FmsOutbox::SENT)
        ->and($ringkasan->dapat('galat'))->toBe(1)
        ->and($ringkasan->berhenti)->toBeNull()
        // hanya baris B yang sampai ke FMS
        ->and(count($rekam))->toBe(1);
});

it('hasil yang ditulis proses lain menang: galat program pada klaim yang sudah diambil alih tidak dihitung', function () {
    $racun = gpBaris('Peserta Racun');
    $b = gpBaris('Peserta B');
    FX::palsukan([FX::sukses(201)]);

    // Proses lain mengambil alih baris di tengah kirim (nilai percobaan berubah), lalu proses ini meledak.
    FmsOutboxPercobaan::creating(function (FmsOutboxPercobaan $riwayat) use ($racun) {
        if ((int) $riwayat->fms_outbox_id === $racun->id) {
            DB::table('fms_outbox')->where('id', $racun->id)->update(['percobaan' => 7]);

            throw new RuntimeException('galat uji');
        }
    });

    $ringkasan = gpPutar();

    $segar = gpSegar($racun);
    expect($segar->percobaan)->toBe(7)
        ->and($segar->status_sinkron)->toBe(FmsOutbox::SENDING)
        ->and($segar->alasan)->toBeNull()
        ->and(gpSegar($b)->status_sinkron)->toBe(FmsOutbox::SENT)
        ->and($ringkasan->dapat('perlu_admin'))->toBe(0);
});

// ---------------------------------------------------------------------------------------------------------------------
// Galat infrastruktur: tetap berhenti, tidak mengeskalasi
// ---------------------------------------------------------------------------------------------------------------------

it('galat infrastruktur (database putus atau deadlock) menghentikan putaran dan tidak pernah mengeskalasi baris', function (string $jenis) {
    $a = gpBaris('Peserta A');
    $b = gpBaris('Peserta B');
    $c = gpBaris('Peserta C');
    $sakelar = gpRacun($a, gpGalat($jenis));
    $rekam = FX::palsukan([FX::sukses(201)]);

    $ringkasan = gpPutar();

    // Putaran berhenti di baris pertama: baris lain tidak disentuh, baris itu dilepas tanpa dihitung.
    $segar = gpSegar($a);
    expect($ringkasan->berhenti)->toBe(FmsRingkasan::BERHENTI_GALAT)
        ->and($ringkasan->dapat('galat'))->toBe(1)
        ->and(gpSegar($b)->status_sinkron)->toBe(FmsOutbox::PENDING)
        ->and(gpSegar($c)->status_sinkron)->toBe(FmsOutbox::PENDING)
        ->and(count($rekam))->toBe(1)
        ->and($segar->status_sinkron)->toBe(FmsOutbox::SENDING)
        ->and($segar->locked_until)->toBeNull()
        ->and($segar->percobaan)->toBe(0)
        ->and($segar->alasan)->toBeNull();

    // Berapa pun kali database bermasalah, tidak ada eskalasi dan hitungan galat program tidak bertambah.
    foreach (range(1, 6) as $ulang) {
        gpMaju(5);
        expect(gpPutar()->berhenti)->toBe(FmsRingkasan::BERHENTI_GALAT);
    }

    expect(gpSegar($a)->alasan)->toBeNull()->and(gpSegar($a)->percobaan)->toBe(0)
        ->and(FmsOutbox::query()->perluTindakan()->count())->toBe(0);

    // Database pulih: semua baris terkirim, termasuk yang dilepas (kunci idempotensi tetap sama).
    $sakelar['hidup'] = false;
    gpMaju(1);
    $pulih = gpPutar();

    expect($pulih->dapat('terkirim'))->toBe(3)
        ->and(gpSegar($a)->status_sinkron)->toBe(FmsOutbox::SENT)
        ->and(gpSegar($a)->idempotency_key)->toBe('wp:midtrans:'.$a->order_uuid);
})->with([
    'koneksi putus (server has gone away)' => ['putus'],
    'QueryException koneksi putus (2006)' => ['query-putus'],
    'deadlock di dalam QueryException' => ['deadlock'],
    'koneksi ditolak (kelas SQLSTATE 08)' => ['ditolak'],
    'koneksi ditolak (2002)' => ['refused'],
    'database terkunci (SQLite)' => ['terkunci'],
    'lock wait timeout' => ['lock-timeout'],
    'LostConnectionException milik Laravel' => ['lost-connection'],
    'DeadlockException milik Laravel' => ['deadlock-laravel'],
    'deadlock di rantai previous pengecualian lain' => ['dibungkus'],
]);

it('galat infrastruktur di sela tidak menghabiskan jatah dan tidak memutus rangkaian galat program baris itu', function () {
    $racun = gpBaris('Peserta Racun');
    $program = gpRacun($racun);
    FX::palsukan([FX::sukses(201)]);

    gpPutar(); // galat program ke-1
    expect(gpSegar($racun)->alasan)->toBe('GALAT_PROGRAM_1');

    // Database bermasalah di putaran berikutnya: dilepas tanpa dihitung; alasan (hitungan) dibiarkan.
    $program['hidup'] = false;
    $infra = gpRacun($racun, new PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away'));
    gpMaju(5);
    expect(gpPutar()->berhenti)->toBe(FmsRingkasan::BERHENTI_GALAT)
        ->and(gpSegar($racun)->alasan)->toBe('GALAT_PROGRAM_1')
        ->and(gpSegar($racun)->percobaan)->toBe(0);

    // Dua galat program lagi (galat ke-2 dan ke-3) mengeskalasi: galat infrastruktur tadi tidak dihitung dan tidak mereset.
    $infra['hidup'] = false;
    $program['hidup'] = true;
    gpMaju(1);
    gpPutar();
    expect(gpSegar($racun)->alasan)->toBe('GALAT_PROGRAM_2');
    gpMaju(5);
    gpPutar();
    expect(gpSegar($racun)->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN)->and(gpSegar($racun)->alasan)->toBe(FmsAlasan::GALAT_PROGRAM);
});

it('bila pencatatan galat itu sendiri gagal, database dianggap bermasalah: putaran berhenti dan baris tidak dieskalasi', function () {
    $racun = gpBaris('Peserta Racun');
    $b = gpBaris('Peserta B');
    FX::palsukan([FX::sukses(201)]);
    gpRacun($racun);

    // Penulisan hasil galat (UPDATE ... SET status_sinkron = FAILED_RETRYABLE) gagal karena database.
    // Pengutip identifier berbeda (SQLite "x", MariaDB `x`): dibuang dulu supaya pola yang sama berlaku di keduanya.
    DB::beforeExecuting(function (string $sql) {
        $polos = str_replace(['"', '`'], '', $sql);

        if (str_contains($polos, 'update fms_outbox set') && str_contains($polos, 'alasan')) {
            throw new PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away');
        }
    });

    $ringkasan = gpPutar();

    expect($ringkasan->berhenti)->toBe(FmsRingkasan::BERHENTI_GALAT)
        ->and(gpSegar($b)->status_sinkron)->toBe(FmsOutbox::PENDING)
        ->and(gpSegar($racun)->status_sinkron)->toBe(FmsOutbox::SENDING)
        ->and(gpSegar($racun)->alasan)->toBeNull();
});

it('FmsGalatInfrastruktur: hanya database yang mati yang dianggap infrastruktur; galat lain dan data peserta bukan', function (string $jenis, bool $diharapkan) {
    expect(FmsGalatInfrastruktur::adalah(gpGalat($jenis)))->toBe($diharapkan);
})->with([
    'koneksi putus' => ['putus', true],
    'koneksi ditolak' => ['refused', true],
    'kelas SQLSTATE 08' => ['ditolak', true],
    'database terkunci (SQLite)' => ['terkunci', true],
    'lock wait timeout' => ['lock-timeout', true],
    'LostConnectionException milik Laravel' => ['lost-connection', true],
    'DeadlockException milik Laravel' => ['deadlock-laravel', true],
    'kode driver 1040 (terlalu banyak koneksi) lewat errorInfo' => ['kode-1040', true],
    'deadlock di rantai previous milik pengecualian lain' => ['dibungkus', true],
    'deadlock di dalam QueryException' => ['deadlock', true],
    'pelanggaran kunci unik (data baris itu) bukan infrastruktur' => ['unik', false],
    'teks peserta "Lost connection" di SQL QueryException bukan infrastruktur' => ['teks-peserta', false],
    'RuntimeException biasa walau pesannya mirip' => ['runtime-mirip', false],
    'TypeError' => ['typeerror', false],
    'InvalidArgumentException' => ['argumen', false],
]);

// ---------------------------------------------------------------------------------------------------------------------
// Terlihat sebagai "perlu tindakan" dan dapat dikirim ulang
// ---------------------------------------------------------------------------------------------------------------------

it('baris yang dieskalasi muncul di perlu tindakan: scope, badge sidebar, filter daftar pendaftar, halaman Sinkron FMS, dan panel detail', function () {
    $racun = gpBaris('Peserta Racun');
    $lain = gpBaris('Peserta Lancar');
    gpRacun($racun);
    FX::palsukan([FX::sukses(201)]);

    gpEskalasikan($racun);

    expect(FmsOutbox::query()->perluTindakan()->pluck('id')->all())->toBe([$racun->id]);

    // Badge sidebar
    $html = $this->actingAs($this->admin)->get(route('admin.pesan-program.index'))->assertOk()->getContent();
    expect($html)->toMatch('/data-badge-fms="menu"[^>]*>\s*1\s*</');

    // Filter daftar pendaftar
    app()->forgetInstance('datatables.request');
    app()->forgetInstance('datatables');
    $daftar = $this->actingAs($this->admin)
        ->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'])
        ->get(route('admin.pesan-program.index').'?'.http_build_query(gpParamDaftar(['fms' => 'perlu_tindakan'])))
        ->assertOk();
    $this->flushHeaders();
    expect(collect($daftar->json('data'))->pluck('nama')->all())->toBe(['Peserta Racun']);

    // Halaman Sinkron FMS: kartu baris, alasan, dan penjelasan non-teknis (tanpa 500)
    $halaman = $this->actingAs($this->admin)->get(route('admin.fms.index'))->assertOk();
    $halaman->assertSee('data-total-fms="1"', false)
        ->assertSee('GALAT_PROGRAM')
        ->assertSee('galat program', false)
        ->assertSee('Terjadi galat program berulang saat mengirim. Hubungi developer; setelah diperbaiki, gunakan Kirim ulang.', false)
        ->assertSee(route('admin.fms.kirim-ulang', $racun), false);
    expect($halaman->getContent())->not->toContain($lain->order_uuid);

    // Panel di detail pesanan: alasan dikenal, penjelasan dari katalog, siapa yang memperbaiki
    $detail = $this->actingAs($this->admin)->get(route('admin.pesan-program.show', $racun->pesan_program_id))->assertOk();
    $detail->assertSee('data-fms-alasan', false)->assertSee('GALAT_PROGRAM')->assertSee('Perlu tindakan')
        ->assertSee('Hubungi developer; setelah diperbaiki, gunakan Kirim ulang.', false)
        ->assertSee('pengembang (sertakan X-Request-Id)');
});

it('Kirim ulang memulihkan baris GALAT_PROGRAM setelah bug diperbaiki, dan hitungan beruntun mulai dari awal', function () {
    $racun = gpBaris('Peserta Racun');
    $sakelar = gpRacun($racun);
    FX::palsukan([FX::sukses(201)]);
    gpEskalasikan($racun);

    // Admin menekan Kirim ulang selama bug masih ada: baris PENDING dengan kunci baru, alasan dan percobaan dibersihkan.
    $this->actingAs($this->admin)->post(route('admin.fms.kirim-ulang', $racun), ['kembali' => 'daftar'])
        ->assertRedirect(route('admin.fms.index'))->assertSessionHas('success');

    $setelahUlang = gpSegar($racun);
    expect($setelahUlang->status_sinkron)->toBe(FmsOutbox::PENDING)
        ->and($setelahUlang->alasan)->toBeNull()
        ->and($setelahUlang->percobaan)->toBe(0)
        ->and($setelahUlang->idempotency_key)->toBe('wp:midtrans:'.$racun->order_uuid.':r2');

    // Bug masih ada: galat ke-1 lagi, BUKAN langsung NEEDS_ADMIN (hitungan lama sudah dibuang).
    gpPutar();
    expect(gpSegar($racun)->status_sinkron)->toBe(FmsOutbox::FAILED_RETRYABLE)->and(gpSegar($racun)->alasan)->toBe('GALAT_PROGRAM_1');

    // Bug diperbaiki: pada putaran berikutnya baris terkirim dengan kunci baru.
    $sakelar['hidup'] = false;
    gpMaju(5);
    gpPutar();
    expect(gpSegar($racun)->status_sinkron)->toBe(FmsOutbox::SENT)->and(gpSegar($racun)->alasan)->toBeNull();
});

it('Bangun ulang (super-admin) juga membersihkan hitungan galat program', function () {
    $racun = gpBaris('Peserta Racun');
    gpRacun($racun);
    FX::palsukan([FX::sukses(201)]);
    gpEskalasikan($racun);

    $this->actingAs($this->superAdmin)->post(route('admin.fms.bangun-ulang', $racun), ['kembali' => 'daftar'])->assertRedirect(route('admin.fms.index'));

    expect(gpSegar($racun)->status_sinkron)->toBe(FmsOutbox::PENDING)->and(gpSegar($racun)->alasan)->toBeNull();

    gpPutar();
    expect(gpSegar($racun)->alasan)->toBe('GALAT_PROGRAM_1');
});

// ---------------------------------------------------------------------------------------------------------------------
// Privasi
// ---------------------------------------------------------------------------------------------------------------------

it('tidak ada pesan galat mentah atau data pribadi di log, pesan_terakhir, alasan, maupun riwayat', function () {
    $racun = gpBaris('Peserta Racun');
    gpRacun($racun);
    $log = gpLogUji();
    FX::palsukan([FX::sukses(201)]);

    gpEskalasikan($racun);
    gpMaju(5);
    gpPutar();

    $segar = gpSegar($racun);
    $teks = gpTeksLog($log)
        .json_encode([$segar->alasan, $segar->pesan_terakhir, $segar->makeVisible('payload')->only(['alasan', 'pesan_terakhir'])])
        .json_encode(FmsOutboxPercobaan::query()->get()->toArray());

    expect($teks)->not->toContain('budi@example.com')->not->toContain('Budi Santoso')->not->toContain('081234567890')
        ->not->toContain('galat uji')->not->toContain('RuntimeException:')
        ->not->toContain(FX::RAHASIA)->not->toContain(FX::KEY_ID)
        // Yang dicatat: uuid pesanan dan KELAS pengecualian saja.
        ->and($teks)->toContain($racun->order_uuid)->toContain('RuntimeException')->toContain('galat program');
});

it('log galat infrastruktur juga hanya memuat uuid pesanan dan nama kelas', function () {
    $a = gpBaris('Peserta A');
    gpRacun($a, new PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away untuk budi@example.com'));
    $log = gpLogUji();
    FX::palsukan([FX::sukses(201)]);

    gpPutar();

    $teks = gpTeksLog($log);
    expect($teks)->toContain('galat infrastruktur')->toContain($a->order_uuid)->toContain('PDOException')
        ->not->toContain('budi@example.com')->not->toContain('gone away');
});

// ---------------------------------------------------------------------------------------------------------------------
// F-2: tiga baris A, B, C; batas lima galat per putaran
// ---------------------------------------------------------------------------------------------------------------------

it('tiga baris A, B, C dengan A rusak: B dan C terkirim sekali pada putaran pertama, A dieskalasi pada putaran ketiga, dan hanya A masuk perlu tindakan', function () {
    $a = gpBaris('Peserta A');
    $b = gpBaris('Peserta B');
    $c = gpBaris('Peserta C');
    gpRacun($a);
    $rekam = FX::palsukan([FX::sukses(201)]);

    $r1 = gpPutar();
    expect(gpSegar($a)->status_sinkron)->toBe(FmsOutbox::FAILED_RETRYABLE)
        ->and(gpSegar($a)->alasan)->toBe('GALAT_PROGRAM_1')
        ->and(gpSegar($b)->status_sinkron)->toBe(FmsOutbox::SENT)
        ->and(gpSegar($c)->status_sinkron)->toBe(FmsOutbox::SENT)
        ->and($r1->dapat('galat'))->toBe(1)
        ->and($r1->dapat('terkirim'))->toBe(2)
        ->and($r1->berhenti)->toBeNull()
        ->and(count($rekam))->toBe(3)
        // galat ke-1 dan ke-2 masih dicoba otomatis: belum "perlu tindakan"
        ->and(FmsOutbox::query()->perluTindakan()->count())->toBe(0);

    gpMaju(5);
    $r2 = gpPutar();
    expect(gpSegar($a)->status_sinkron)->toBe(FmsOutbox::FAILED_RETRYABLE)
        ->and(gpSegar($a)->alasan)->toBe('GALAT_PROGRAM_2')
        ->and($r2->dapat('diklaim'))->toBe(1)
        ->and($r2->dapat('galat'))->toBe(1)
        ->and($r2->berhenti)->toBeNull()
        ->and(count($rekam))->toBe(4)
        ->and(FmsOutbox::query()->perluTindakan()->count())->toBe(0);

    gpMaju(5);
    $r3 = gpPutar();
    $segarA = gpSegar($a);
    expect($segarA->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN)
        ->and($segarA->alasan)->toBe(FmsAlasan::GALAT_PROGRAM)
        ->and($r3->dapat('perlu_admin'))->toBe(1)
        ->and(count($rekam))->toBe(5)
        ->and(FmsOutbox::query()->perluTindakan()->pluck('id')->all())->toBe([$a->id])
        // percobaan ulang otomatis memakai kunci yang sama (hanya kirim ulang admin yang menggantinya)
        ->and($segarA->idempotency_key)->toBe('wp:midtrans:'.$a->order_uuid)
        ->and($segarA->resend_seq)->toBe(1);

    // B dan C tidak pernah dikirim dua kali; sesudah eskalasi A tidak dikirim lagi.
    gpMaju(60);
    $r4 = gpPutar();

    expect($r4->dapat('diklaim'))->toBe(0)->and(count($rekam))->toBe(5)
        ->and(gpSegar($b)->status_sinkron)->toBe(FmsOutbox::SENT)->and(gpSegar($c)->status_sinkron)->toBe(FmsOutbox::SENT);
});

it('batas lima galat program per putaran: sampai empat putaran lanjut, pada galat ke-5 putaran berhenti dan baris sisanya tidak disentuh', function (int $jumlahRacun, bool $berhentiDiharapkan) {
    $racun = collect(range(1, $jumlahRacun))->map(fn (int $i) => gpBaris('Racun '.$i));
    $sehat1 = gpBaris('Sehat 1');
    $sehat2 = gpBaris('Sehat 2');
    $racun->each(fn (FmsOutbox $r) => gpRacun($r));
    $rekam = FX::palsukan([FX::sukses(201)]);
    $log = gpLogUji();

    $ringkasan = gpPutar();

    // Putaran berhenti pada galat ke-5: racun ke-6 (bila ada) tidak pernah diklaim.
    expect($ringkasan->dapat('galat'))->toBe(min($jumlahRacun, 5))
        ->and($ringkasan->berhenti)->toBe($berhentiDiharapkan ? FmsRingkasan::BERHENTI_GALAT : null);

    // Semua racun yang sempat diklaim galat ke-1 (dijadwalkan lima menit ke depan).
    foreach ($racun->take(5) as $r) {
        expect(gpSegar($r)->alasan)->toBe('GALAT_PROGRAM_1')->and(gpSegar($r)->locked_until)->toBeNull();
    }

    if ($berhentiDiharapkan) {
        // Lima galat: baris di belakangnya (racun ke-6 dan baris sehat) tidak disentuh sama sekali (tidak diklaim, tidak dikirim).
        foreach ($racun->skip(5)->concat([$sehat1, $sehat2]) as $sisa) {
            expect(gpSegar($sisa)->status_sinkron)->toBe(FmsOutbox::PENDING)->and(gpSegar($sisa)->percobaan)->toBe(0)
                ->and(gpSegar($sisa)->locked_until)->toBeNull()->and(gpSegar($sisa)->alasan)->toBeNull();
        }

        expect($ringkasan->dapat('diklaim'))->toBe(5)->and(count($rekam))->toBe(5)->and($ringkasan->dapat('terkirim'))->toBe(0)
            ->and(gpTeksLog($log))->toContain('putaran kirim-outbox dihentikan');

        // Putaran berikutnya tidak kelaparan: lima racun pertama menunggu jadwal (lima menit), sehingga yang tersisa (racun
        // ke-6 bila ada, lalu baris sehat) dikerjakan dan baris sehat terkirim.
        $berikut = gpPutar();
        expect($berikut->dapat('terkirim'))->toBe(2)->and($berikut->berhenti)->toBeNull()
            ->and($berikut->dapat('galat'))->toBe(max(0, $jumlahRacun - 5))
            ->and(gpSegar($sehat1)->status_sinkron)->toBe(FmsOutbox::SENT)->and(gpSegar($sehat2)->status_sinkron)->toBe(FmsOutbox::SENT);
    } else {
        // Empat galat: belum batas, baris sehat sesudahnya tetap terkirim pada putaran yang sama.
        expect($ringkasan->dapat('terkirim'))->toBe(2)->and(gpSegar($sehat1)->status_sinkron)->toBe(FmsOutbox::SENT)
            ->and(gpSegar($sehat2)->status_sinkron)->toBe(FmsOutbox::SENT)->and(gpTeksLog($log))->not->toContain('putaran kirim-outbox dihentikan');
    }
})->with([
    'empat racun (di bawah batas)' => [4, false],
    'lima racun (tepat pada batas)' => [5, true],
    'enam racun (melewati batas)' => [6, true],
]);

it('batas lima galat per putaran hanya menunda, tidak melewatkan: keenam racun akhirnya dieskalasi masing-masing setelah tiga galat beruntun', function () {
    $racun = collect(range(1, 6))->map(fn (int $i) => gpBaris('Racun '.$i));
    $racun->each(fn (FmsOutbox $r) => gpRacun($r));
    FX::palsukan([FX::sukses(201)]);

    // Putaran 1: R1..R5 galat ke-1, lalu berhenti; R6 belum disentuh.
    gpPutar();
    expect(gpSegar($racun[5])->status_sinkron)->toBe(FmsOutbox::PENDING)->and(gpSegar($racun[5])->alasan)->toBeNull();

    // Putaran 2: R6 (jadwal paling lama) galat ke-1, R1..R4 galat ke-2, lalu berhenti; R5 menunggu giliran dengan hitungan ke-1.
    gpMaju(5);
    gpPutar();
    expect(gpSegar($racun[5])->alasan)->toBe('GALAT_PROGRAM_1')
        ->and(gpSegar($racun[0])->alasan)->toBe('GALAT_PROGRAM_2')
        ->and(gpSegar($racun[4])->alasan)->toBe('GALAT_PROGRAM_1');

    // Putaran 3 sampai 5: sisanya mendapat giliran (R1..R4 dan R5 dieskalasi di putaran 3 dan 4, R6 di putaran 5);
    // tidak ada baris yang hitungannya hilang atau dihitung dua kali.
    foreach ([5, 5, 5] as $maju) {
        gpMaju($maju);
        gpPutar();
    }

    foreach ($racun as $r) {
        expect(gpSegar($r)->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN)->and(gpSegar($r)->alasan)->toBe(FmsAlasan::GALAT_PROGRAM);
    }

    expect(FmsOutbox::query()->perluTindakan()->count())->toBe(6);
});

// ---------------------------------------------------------------------------------------------------------------------
// F-2: galat basis data (QueryException koneksi/deadlock) dan pembeda infrastruktur
// ---------------------------------------------------------------------------------------------------------------------

it('menghentikanPutaran: galat nyata ditutup oleh FmsGalatInfrastruktur::adalah; AuditLog::mematikanTransaksi menambah satu-satunya selisih (di dalam transaksi)', function (string $jenis, bool $adalah, bool $mematikan) {
    // mematikanTransaksi() hanya berarti pada tingkat transaksi >= 1. SQLite in-memory tidak membungkus tes dalam transaksi
    // (MariaDB membungkusnya), jadi buka transaksi sendiri supaya hasilnya sama di keduanya.
    DB::beginTransaction();

    try {
        $e = gpGalat($jenis);

        expect(DB::transactionLevel())->toBeGreaterThanOrEqual(1)
            ->and(AuditLog::mematikanTransaksi($e))->toBe($mematikan)
            ->and(FmsGalatInfrastruktur::adalah($e))->toBe($adalah)
            ->and(FmsGalatInfrastruktur::menghentikanPutaran($e))->toBe($adalah || $mematikan);
    } finally {
        DB::rollBack();
    }
})->with([
    // [jenis, adalah(), AuditLog::mematikanTransaksi() di dalam transaksi]
    'koneksi putus (PDOException)' => ['putus', true, true],
    'QueryException koneksi putus' => ['query-putus', true, true],
    'deadlock di dalam QueryException' => ['deadlock', true, true],
    'deadlock di rantai previous pengecualian lain (tanpa errorInfo)' => ['dibungkus', true, false],
    'koneksi ditolak 08006' => ['ditolak', true, false],
    'koneksi ditolak 2002 (connection refused)' => ['refused', true, true],
    'database terkunci (SQLite)' => ['terkunci', true, false],
    'lock wait timeout' => ['lock-timeout', true, false],
    'LostConnectionException' => ['lost-connection', true, false],
    'DeadlockException' => ['deadlock-laravel', true, false],
    'kode driver 1040' => ['kode-1040', true, false],
    'pelanggaran kunci unik' => ['unik', false, false],
    'RuntimeException bermirip pesan' => ['runtime-mirip', false, false],
    'TypeError' => ['typeerror', false, false],
    // Satu-satunya selisih: teks peserta di nilai bind QueryException. Di dalam transaksi mematikanTransaksi() membacanya
    // sebagai koneksi putus; pengirim berjalan di luar transaksi (tingkat 0), jadi di produksi hasilnya sama dengan adalah().
    'teks peserta "Lost connection" di nilai bind (hanya di dalam transaksi)' => ['teks-peserta', false, true],
]);

it('galat QueryException koneksi putus pada baris tengah: baris pertama selesai, putaran berhenti di baris itu, baris sesudahnya tidak disentuh dan tidak ada yang dieskalasi', function () {
    $a = gpBaris('Peserta A');
    $b = gpBaris('Peserta B');
    $c = gpBaris('Peserta C');
    gpRacun($b, gpGalat('query-putus'));
    $rekam = FX::palsukan([FX::sukses(201)]);

    $ringkasan = gpPutar();

    expect(gpSegar($a)->status_sinkron)->toBe(FmsOutbox::SENT)
        ->and(gpSegar($b)->status_sinkron)->toBe(FmsOutbox::SENDING)
        ->and(gpSegar($b)->percobaan)->toBe(0)
        ->and(gpSegar($b)->alasan)->toBeNull()
        ->and(gpSegar($b)->locked_until)->toBeNull()
        ->and(gpSegar($c)->status_sinkron)->toBe(FmsOutbox::PENDING)
        ->and($ringkasan->berhenti)->toBe(FmsRingkasan::BERHENTI_GALAT)
        ->and($ringkasan->dapat('galat'))->toBe(1)
        ->and($ringkasan->dapat('perlu_admin'))->toBe(0)
        ->and(count($rekam))->toBe(2);
});

it('galat infrastruktur tidak dihitung terhadap batas lima galat per putaran: berhenti seketika pada galat pertama', function () {
    $a = gpBaris('Peserta A');
    gpBaris('Peserta B');
    gpRacun($a, gpGalat('deadlock'));
    FX::palsukan([FX::sukses(201)]);

    $ringkasan = gpPutar();

    expect($ringkasan->berhenti)->toBe(FmsRingkasan::BERHENTI_GALAT)->and($ringkasan->dapat('diklaim'))->toBe(1)->and($ringkasan->dapat('galat'))->toBe(1);
});

// ---------------------------------------------------------------------------------------------------------------------
// F-2: setiap jalur admin yang menyentuh baris GALAT_PROGRAM / GALAT_PROGRAM_<n>
// ---------------------------------------------------------------------------------------------------------------------

it('Kirim ulang pada baris yang masih FAILED_RETRYABLE/GALAT_PROGRAM_2 juga mereset hitungan: galat berikutnya dimulai dari 1', function () {
    $racun = gpBaris('Peserta Racun');
    gpRacun($racun);
    FX::palsukan([FX::sukses(201)]);

    gpPutar();
    gpMaju(5);
    gpPutar();
    expect(gpSegar($racun)->status_sinkron)->toBe(FmsOutbox::FAILED_RETRYABLE)->and(gpSegar($racun)->alasan)->toBe('GALAT_PROGRAM_2');

    $this->actingAs($this->admin)->post(route('admin.fms.kirim-ulang', $racun), ['kembali' => 'daftar'])->assertSessionHas('success');

    expect(gpSegar($racun)->status_sinkron)->toBe(FmsOutbox::PENDING)->and(gpSegar($racun)->alasan)->toBeNull();

    // Seandainya hitungan lama bertahan, galat berikut ini sudah menjadi ke-3 dan langsung NEEDS_ADMIN.
    gpPutar();
    expect(gpSegar($racun)->status_sinkron)->toBe(FmsOutbox::FAILED_RETRYABLE)->and(gpSegar($racun)->alasan)->toBe('GALAT_PROGRAM_1');
    gpMaju(5);
    gpPutar();
    expect(gpSegar($racun)->status_sinkron)->toBe(FmsOutbox::FAILED_RETRYABLE)->and(gpSegar($racun)->alasan)->toBe('GALAT_PROGRAM_2');
});

it('layanan FmsKirimUlang langsung (dengan dan tanpa bangun ulang) pada baris GALAT_PROGRAM: PENDING, alasan kosong, dan eskalasi kembali butuh tiga galat baru', function (bool $bangunUlang) {
    $racun = gpBaris('Peserta Racun');
    gpRacun($racun);
    FX::palsukan([FX::sukses(201)]);
    gpEskalasikan($racun);

    $hasil = app(FmsKirimUlang::class)->kirimUlang(gpSegar($racun), $this->superAdmin, $bangunUlang);

    expect($hasil->status_sinkron)->toBe(FmsOutbox::PENDING)->and($hasil->alasan)->toBeNull()->and($hasil->pesan_terakhir)->toBeNull()
        ->and($hasil->percobaan)->toBe(0)->and($hasil->idempotency_key)->toBe('wp:midtrans:'.$racun->order_uuid.':r2');

    foreach ([1, 2] as $ke) {
        gpPutar();
        expect(gpSegar($racun)->status_sinkron)->toBe(FmsOutbox::FAILED_RETRYABLE)->and(gpSegar($racun)->alasan)->toBe('GALAT_PROGRAM_'.$ke);
        gpMaju(5);
    }

    gpPutar();
    expect(gpSegar($racun)->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN)->and(gpSegar($racun)->alasan)->toBe(FmsAlasan::GALAT_PROGRAM);
})->with([
    'kirim ulang (badan beku)' => [false],
    'bangun ulang' => [true],
]);

it('Bangun ulang yang ditolak karena data masih salah menimpa alasan GALAT_PROGRAM dengan alasan data (hitungan tidak bertahan)', function () {
    $racun = gpBaris('Peserta Racun');
    gpRacun($racun);
    FX::palsukan([FX::sukses(201)]);
    gpEskalasikan($racun);

    // Email peserta rusak: pembangun menolak, jadi baris tetap NEEDS_ADMIN tetapi dengan alasan terbaru.
    DB::table('pesan_programs')->where('id', $racun->pesan_program_id)->update(['email' => 'bukan-email']);

    $this->actingAs($this->superAdmin)->post(route('admin.fms.bangun-ulang', $racun), ['kembali' => 'daftar'])->assertSessionHasErrors();

    $segar = gpSegar($racun);
    expect($segar->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN)->and($segar->alasan)->toBe('EMAIL_TIDAK_VALID')
        ->and(FmsAlasan::hitungGalatProgram($segar->alasan))->toBe(0);
});

it('Tandai ditangani manual pada baris GALAT_PROGRAM_<n> dan GALAT_PROGRAM: DISMISSED, tidak pernah dikerjakan pengirim lagi', function (bool $sampaiEskalasi) {
    $racun = gpBaris('Peserta Racun');
    gpRacun($racun);
    $rekam = FX::palsukan([FX::sukses(201)]);

    if ($sampaiEskalasi) {
        gpEskalasikan($racun);
    } else {
        gpPutar();
        expect(gpSegar($racun)->alasan)->toBe('GALAT_PROGRAM_1');
    }

    $posSebelum = count($rekam);

    $this->actingAs($this->superAdmin)->post(route('admin.fms.selesai', $racun), ['kembali' => 'daftar', 'alasan' => 'Finance sudah mencatat manual di FMS'])
        ->assertSessionHas('success');

    expect(gpSegar($racun)->status_sinkron)->toBe(FmsOutbox::DISMISSED)
        ->and(FmsOutbox::query()->perluTindakan()->count())->toBe(0);

    foreach ([5, 60, 60 * 24] as $maju) {
        gpMaju($maju);
        gpPutar();
    }

    expect(count($rekam))->toBe($posSebelum)->and(gpSegar($racun)->status_sinkron)->toBe(FmsOutbox::DISMISSED);
})->with([
    'saat masih galat ke-1 (FAILED_RETRYABLE)' => [false],
    'setelah dieskalasi (NEEDS_ADMIN)' => [true],
]);

// ---------------------------------------------------------------------------------------------------------------------
// F-2: hitungan tidak bergantung pada riwayat; command
// ---------------------------------------------------------------------------------------------------------------------

it('riwayat percobaan tidak dapat ditulis sama sekali (semua tipe): baris tetap dieskalasi, karena hitungan tidak memakai riwayat', function () {
    $racun = gpBaris('Peserta Racun');
    FmsOutboxPercobaan::creating(fn () => throw new RuntimeException('tabel riwayat rusak untuk budi@example.com'));
    FX::palsukan([FX::sukses(201)]);

    gpEskalasikan($racun);

    expect(gpSegar($racun)->alasan)->toBe(FmsAlasan::GALAT_PROGRAM)->and(FmsOutboxPercobaan::query()->count())->toBe(0);
});

it('pesan log eskalasi menyebut batas tercapai dan tetap hanya memuat uuid pesanan dan nama kelas', function () {
    $racun = gpBaris('Peserta Racun');
    gpRacun($racun);
    $log = gpLogUji();
    FX::palsukan([FX::sukses(201)]);

    gpEskalasikan($racun);

    $teks = gpTeksLog($log);
    expect($teks)->toContain('mencapai batas')->toContain('NEEDS_ADMIN\\/GALAT_PROGRAM')->toContain($racun->order_uuid)
        ->not->toContain('budi@example.com')->not->toContain('Budi Santoso')->not->toContain('galat uji');
});

it('fms:kirim-outbox: galat program per baris tampil di ringkasan dengan exit code 0 dan tanpa penanda berhenti', function () {
    $a = gpBaris('Peserta A');
    gpBaris('Peserta B');
    gpRacun($a);
    FX::palsukan([FX::sukses(201)]);

    // Satu ekspektasi isi per baris keluaran (Laravel hanya memenuhi ekspektasi pertama yang cocok pada satu baris).
    $this->artisan('fms:kirim-outbox')
        ->expectsOutput('FMS kirim-outbox: diklaim=2, galat=1, terkirim=1')
        ->doesntExpectOutputToContain('berhenti')
        ->assertExitCode(0);
});

it('fms:kirim-outbox: eskalasi muncul sebagai perlu_admin pada ringkasan; batas lima galat menambah penanda "berhenti: galat"', function () {
    $racun = gpBaris('Peserta Racun');
    gpRacun($racun);
    FX::palsukan([FX::sukses(201)]);

    $this->artisan('fms:kirim-outbox')->expectsOutput('FMS kirim-outbox: diklaim=1, galat=1')->assertExitCode(0);
    gpMaju(5);
    $this->artisan('fms:kirim-outbox')->expectsOutput('FMS kirim-outbox: diklaim=1, galat=1')->assertExitCode(0);
    gpMaju(5);
    $this->artisan('fms:kirim-outbox')->expectsOutput('FMS kirim-outbox: diklaim=1, galat=1, perlu_admin=1')->doesntExpectOutputToContain('berhenti')->assertExitCode(0);

    expect(gpSegar($racun)->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN);

    // Batas lima galat dalam satu putaran
    foreach (range(1, 5) as $i) {
        gpRacun(gpBaris('Racun lain '.$i));
    }

    $this->artisan('fms:kirim-outbox')->expectsOutput('FMS kirim-outbox: diklaim=5, galat=5 (berhenti: galat)')->assertExitCode(0);
});

it('fms:kirim-outbox: galat infrastruktur berhenti dengan penanda "berhenti: galat" dan exit code 0, baris dilepas tanpa dihitung', function () {
    $a = gpBaris('Peserta A');
    gpRacun($a, gpGalat('query-putus'));
    FX::palsukan([FX::sukses(201)]);

    $this->artisan('fms:kirim-outbox')->expectsOutput('FMS kirim-outbox: diklaim=1, galat=1 (berhenti: galat)')->assertExitCode(0);

    expect(gpSegar($a)->alasan)->toBeNull()->and(gpSegar($a)->percobaan)->toBe(0);
});
