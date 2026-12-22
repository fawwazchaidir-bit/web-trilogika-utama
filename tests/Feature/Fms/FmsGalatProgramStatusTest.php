<?php

use App\Models\FmsOutbox;
use App\Models\FmsOutboxPercobaan;
use App\Services\Fms\FmsAlasan;
use App\Services\Fms\FmsBackoff;
use App\Services\Fms\FmsPemeriksaStatus;
use App\Services\Fms\FmsPengirimOutbox;
use App\Services\Fms\FmsRingkasan;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Monolog\Handler\TestHandler;
use Tests\Support\FmsFixtures as FX;
use Tests\Support\PembayaranFixtures as F;

/**
 * Galat program tak terduga pada SATU baris saat fms:periksa-status (keputusan pemilik R-8, F-2). Temuan: pemeriksa ini tidak
 * punya `break` pada galat per baris (satu-satunya `break` ada di sirkuit, yang BUKAN galat per baris dan tidak diubah),
 * tetapi juga tidak punya catch: pengecualian dari satu baris keluar dari seluruh putaran, dan karena jadwal baris itu tidak
 * pernah maju ia selalu di depan antrean sehingga baris di belakangnya tidak pernah diperiksa. Sekarang galat per baris
 * ditangkap, baris dijadwalkan ulang, putaran lanjut; paling banyak lima galat program per putaran; galat basis data
 * menghentikan putaran. Tidak ada eskalasi: baris yang diperiksa sudah NEEDS_ADMIN.
 *
 * Racun dibuat dengan pendengar FmsOutboxPercobaan::creating yang melempar hanya untuk riwayat STATUS satu baris.
 */
beforeEach(function () {
    F::siapkanPeran();
    Cache::flush();
    config(['midtrans.server_key' => 'SB-Mid-server-TEST']);
    app()->instance(FmsBackoff::class, new FmsBackoff(fn () => 0.5));
    Carbon::setTestNow(Carbon::parse('2026-12-08 10:00:00', 'Asia/Jakarta'));
});

afterEach(function () {
    FmsOutboxPercobaan::flushEventListeners();
    FmsOutbox::flushEventListeners();
});

function gpsBaris(string $nama): FmsOutbox
{
    static $urut = 0;
    $urut++;

    $baris = FX::outboxSiap('FULL', ['nama' => $nama, 'email' => "gps{$urut}@example.com"], ['transaction_id' => 'trx-gps-'.$urut]);
    FX::palsukan([FX::galat(409, 'CONFLICT', 'ACCOUNT_NOT_CONFIGURED')]);
    app(FmsPengirimOutbox::class)->jalankan(25, 40);

    return gpsSegar($baris);
}

function gpsSegar(FmsOutbox $baris): FmsOutbox
{
    return FmsOutbox::query()->findOrFail($baris->id);
}

function gpsPutar(int $limit = 50): FmsRingkasan
{
    return app(FmsPemeriksaStatus::class)->jalankan($limit);
}

function gpsMaju(int $menit): void
{
    Carbon::setTestNow(Carbon::now()->addMinutes($menit));
}

/** Balasan GET status (kontrak §5.2); $ditemukan: payments[] memuat externalId baris ini (Finance sudah "Proses ulang"). */
function gpsBalasan(FmsOutbox $baris, bool $ditemukan): array
{
    $pembayaran = $ditemukan
        ? [['id' => 'a1b2c3d4-0000-4000-8000-000000000009', 'externalId' => $baris->event_id, 'amount' => 1500000, 'paymentDate' => '2026-12-08', 'paidAt' => '2026-12-08T09:30:00+07:00', 'reversed' => false, 'refunded' => 0]]
        : [];

    return [200, ['data' => ['invoice' => FX::sukses()[1]['data']['invoice'], 'payments' => $pembayaran, 'lastChangedAt' => '2026-12-08T03:00:00.000Z']], ['X-Request-Id' => 'req-status-1']];
}

/** Balasan menurut baris: yang ada di $ditemukan dijawab "tercatat", selebihnya "belum ada". */
function gpsPalsukan(array $semua, array $ditemukan): ArrayObject
{
    $rekam = new ArrayObject;
    Http::swap(new Factory);
    Http::fake(function (Request $request) use ($rekam, $semua, $ditemukan) {
        $rekam->append($request);

        foreach ($semua as $baris) {
            if (str_contains($request->url(), (string) $baris->order_uuid)) {
                $balasan = gpsBalasan($baris, in_array($baris->id, array_map(fn ($b) => $b->id, $ditemukan), true));

                return Http::response($balasan[1], $balasan[0], $balasan[2]);
            }
        }

        return Http::response(['error' => ['code' => 'INVOICE_NOT_FOUND']], 404);
    });

    return $rekam;
}

function gpsRacun(FmsOutbox $baris, ?Throwable $galat = null): ArrayObject
{
    $sakelar = new ArrayObject(['hidup' => true]);
    $galat ??= new RuntimeException('galat uji untuk budi@example.com, Budi Santoso, 081234567890');

    FmsOutboxPercobaan::creating(function (FmsOutboxPercobaan $riwayat) use ($baris, $sakelar, $galat) {
        if ($sakelar['hidup'] && $riwayat->tipe === FmsOutboxPercobaan::TIPE_STATUS && (int) $riwayat->fms_outbox_id === $baris->id) {
            throw $galat;
        }
    });

    return $sakelar;
}

function gpsLogUji(): TestHandler
{
    $handler = new TestHandler;
    Log::getLogger()->pushHandler($handler);

    return $handler;
}

it('tiga baris A, B, C dengan A rusak: B dan C tetap diperiksa dan menjadi SENT pada putaran yang sama; A dijadwalkan ulang, tetap NEEDS_ADMIN dengan alasan lamanya', function () {
    $a = gpsBaris('Peserta A');
    $b = gpsBaris('Peserta B');
    $c = gpsBaris('Peserta C');
    gpsRacun($a);
    $rekam = gpsPalsukan([$a, $b, $c], [$b, $c]);

    $ringkasan = gpsPutar();

    $segarA = gpsSegar($a);
    expect($ringkasan->dapat('diperiksa'))->toBe(3)
        ->and($ringkasan->dapat('galat'))->toBe(1)
        ->and($ringkasan->dapat('terkirim'))->toBe(2)
        ->and($ringkasan->berhenti)->toBeNull()
        ->and(count($rekam))->toBe(3)
        ->and(gpsSegar($b)->status_sinkron)->toBe(FmsOutbox::SENT)
        ->and(gpsSegar($c)->status_sinkron)->toBe(FmsOutbox::SENT)
        ->and($segarA->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN)
        ->and($segarA->alasan)->toBe('ACCOUNT_NOT_CONFIGURED')
        // dijadwalkan ulang seperti "belum tercatat" (25 menit untuk baris baru), jadi tidak lagi di depan antrean
        ->and($segarA->next_attempt_at->equalTo(now()->addMinutes(25)))->toBeTrue();
});

it('baris rusak tidak menjadi penyumbat antrean: sesudah dijadwalkan ulang, putaran berikutnya tidak menyentuhnya sampai jatuh tempo', function () {
    $a = gpsBaris('Peserta A');
    $b = gpsBaris('Peserta B');
    gpsRacun($a);
    $rekam = gpsPalsukan([$a, $b], []);

    gpsPutar();
    expect(count($rekam))->toBe(2);

    // Lima menit kemudian: A (dan B) belum jatuh tempo, tidak ada panggilan baru.
    gpsMaju(5);
    gpsPutar();
    expect(count($rekam))->toBe(2);

    // Setelah 25 menit keduanya ditanya lagi; A masih rusak tetapi tidak menghalangi B.
    gpsMaju(21);
    $ringkasan = gpsPutar();
    expect(count($rekam))->toBe(4)->and($ringkasan->dapat('galat'))->toBe(1)->and($ringkasan->dapat('belum_tercatat'))->toBe(1);
});

it('batas lima galat program per putaran: pada galat ke-5 putaran berhenti dan baris sisanya tidak diperiksa; putaran berikutnya tidak kelaparan', function (int $jumlahRacun, bool $berhentiDiharapkan) {
    $racun = collect(range(1, $jumlahRacun))->map(fn (int $i) => gpsBaris('Racun '.$i));
    $sehat1 = gpsBaris('Sehat 1');
    $sehat2 = gpsBaris('Sehat 2');
    $racun->each(fn (FmsOutbox $r) => gpsRacun($r));
    $semua = $racun->concat([$sehat1, $sehat2])->all();
    $rekam = gpsPalsukan($semua, [$sehat1, $sehat2]);
    $log = gpsLogUji();

    $ringkasan = gpsPutar();

    expect($ringkasan->dapat('galat'))->toBe(min($jumlahRacun, 5))
        ->and($ringkasan->berhenti)->toBe($berhentiDiharapkan ? FmsRingkasan::BERHENTI_GALAT : null);

    if ($berhentiDiharapkan) {
        foreach ($racun->skip(5)->concat([$sehat1, $sehat2]) as $sisa) {
            expect(gpsSegar($sisa)->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN)->and(gpsSegar($sisa)->next_attempt_at)->toBeNull();
        }

        expect($ringkasan->dapat('diperiksa'))->toBe(5)->and(count($rekam))->toBe(5)->and($ringkasan->dapat('terkirim'))->toBe(0)
            ->and(json_encode(array_map(fn ($r) => $r->message, $log->getRecords())))->toContain('putaran periksa-status dihentikan');

        // Lima racun pertama dijadwalkan ulang (25 menit), jadi putaran berikutnya langsung mengerjakan yang tersisa.
        $berikut = gpsPutar();
        expect($berikut->dapat('terkirim'))->toBe(2)->and($berikut->berhenti)->toBeNull()
            ->and($berikut->dapat('galat'))->toBe(max(0, $jumlahRacun - 5))
            ->and(gpsSegar($sehat1)->status_sinkron)->toBe(FmsOutbox::SENT)->and(gpsSegar($sehat2)->status_sinkron)->toBe(FmsOutbox::SENT);
    } else {
        expect($ringkasan->dapat('terkirim'))->toBe(2)->and(gpsSegar($sehat1)->status_sinkron)->toBe(FmsOutbox::SENT)->and(gpsSegar($sehat2)->status_sinkron)->toBe(FmsOutbox::SENT);
    }
})->with([
    'empat racun (di bawah batas)' => [4, false],
    'lima racun (tepat pada batas)' => [5, true],
    'enam racun (melewati batas)' => [6, true],
]);

it('galat basis data (QueryException koneksi putus) menghentikan putaran seketika: baris tidak dijadwalkan ulang dan baris lain tidak diperiksa', function () {
    $a = gpsBaris('Peserta A');
    $b = gpsBaris('Peserta B');

    $driver = new PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away');
    $driver->errorInfo = ['HY000', 2006, 'MySQL server has gone away'];
    gpsRacun($a, new QueryException('mysql', 'insert into `fms_outbox_percobaan` (...) values (?)', ['Budi Santoso'], $driver));
    $rekam = gpsPalsukan([$a, $b], [$b]);

    $ringkasan = gpsPutar();

    expect($ringkasan->berhenti)->toBe(FmsRingkasan::BERHENTI_GALAT)
        ->and($ringkasan->dapat('galat'))->toBe(1)
        ->and(count($rekam))->toBe(1)
        ->and(gpsSegar($a)->next_attempt_at)->toBeNull()
        ->and(gpsSegar($b)->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN);
});

it('bila penjadwalan ulang baris itu sendiri gagal, database dianggap bermasalah: putaran berhenti', function () {
    $a = gpsBaris('Peserta A');
    $b = gpsBaris('Peserta B');
    gpsRacun($a);
    gpsPalsukan([$a, $b], [$b]);

    // Pengutip identifier berbeda (SQLite "x", MariaDB `x`): dibuang dulu supaya pola yang sama berlaku di keduanya.
    DB::beforeExecuting(function (string $sql) {
        $polos = str_replace(['"', '`'], '', $sql);

        if (str_contains($polos, 'update fms_outbox set') && str_contains($polos, 'next_attempt_at')) {
            throw new PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away');
        }
    });

    $ringkasan = gpsPutar();

    expect($ringkasan->berhenti)->toBe(FmsRingkasan::BERHENTI_GALAT)->and($ringkasan->dapat('diperiksa'))->toBe(1)->and(gpsSegar($b)->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN);
});

it('"Proses ulang" di FMS (jalur pemeriksa status) pada baris GALAT_PROGRAM: otomatis SENT, alasan dan pesan dibersihkan, keluar dari perlu tindakan', function () {
    // Baris pernah dijawab FMS (502, status HTTP tercatat), lalu galat program tiga kali beruntun.
    $baris = FX::outboxSiap('FULL', ['nama' => 'Peserta Racun', 'email' => 'gps-racun@example.com']);
    FX::palsukan([FX::galat(502, 'BAD_GATEWAY')]);
    app(FmsPengirimOutbox::class)->jalankan(25, 40);

    $sakelar = new ArrayObject(['hidup' => true]);
    FmsOutboxPercobaan::creating(function (FmsOutboxPercobaan $riwayat) use ($baris, $sakelar) {
        if ($sakelar['hidup'] && $riwayat->tipe === FmsOutboxPercobaan::TIPE_POST && (int) $riwayat->fms_outbox_id === $baris->id) {
            throw new RuntimeException('galat uji');
        }
    });
    FX::palsukan([FX::sukses(201)]);

    foreach ([60, 5, 5] as $maju) {
        gpsMaju($maju);
        app(FmsPengirimOutbox::class)->jalankan(25, 40);
    }

    $macet = gpsSegar($baris);
    expect($macet->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN)->and($macet->alasan)->toBe(FmsAlasan::GALAT_PROGRAM)
        ->and($macet->last_http_status)->toBe(502)
        ->and(FmsOutbox::query()->perluTindakan()->pluck('id')->all())->toBe([$baris->id]);

    // Finance menekan "Proses ulang" (atau POST sebenarnya sudah diterima FMS): pembayaran ada di FMS.
    gpsPalsukan([$baris], [$baris]);
    gpsPutar();

    $selesai = gpsSegar($baris);
    expect($selesai->status_sinkron)->toBe(FmsOutbox::SENT)->and($selesai->alasan)->toBeNull()->and($selesai->pesan_terakhir)->toBeNull()
        ->and($selesai->next_attempt_at)->toBeNull()
        ->and(FmsOutbox::query()->perluTindakan()->count())->toBe(0);
});

it('log galat pemeriksa status hanya memuat uuid pesanan dan nama kelas', function () {
    $a = gpsBaris('Peserta A');
    gpsRacun($a);
    $log = gpsLogUji();
    gpsPalsukan([$a], []);

    gpsPutar();

    $teks = json_encode(array_map(fn ($r) => [$r->message, $r->context], $log->getRecords())) ?: '';
    expect($teks)->toContain('memeriksa status satu baris')->toContain($a->order_uuid)->toContain('RuntimeException')
        ->not->toContain('budi@example.com')->not->toContain('Budi Santoso')->not->toContain('081234567890')->not->toContain('galat uji')->not->toContain('gps');
});

it('fms:periksa-status: galat program per baris tampil di ringkasan dengan exit code 0; batas lima galat menambah penanda "berhenti: galat"', function () {
    $a = gpsBaris('Peserta A');
    $b = gpsBaris('Peserta B');
    gpsRacun($a);
    gpsPalsukan([$a, $b], [$b]);

    $this->artisan('fms:periksa-status')->expectsOutput('FMS periksa-status: diperiksa=2, galat=1, terkirim=1')->doesntExpectOutputToContain('berhenti')->assertExitCode(0);

    $racun = collect(range(1, 5))->map(fn (int $i) => gpsBaris('Racun lain '.$i));
    $racun->each(fn (FmsOutbox $r) => gpsRacun($r));
    gpsPalsukan($racun->all(), []);

    $this->artisan('fms:periksa-status')->expectsOutput('FMS periksa-status: diperiksa=5, galat=5 (berhenti: galat)')->assertExitCode(0);
});
