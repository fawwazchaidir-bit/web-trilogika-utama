<?php

use App\Models\FmsOutbox;
use App\Models\PembayaranPesanan;
use App\Models\PesanProgram;
use App\Services\Fms\FmsOutboxService;
use App\Services\Fms\FmsPayloadBuilder;
use App\Services\Fms\FmsPayloadHasil;
use App\Services\Payment\MidtransPaymentService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Mockery\MockInterface;
use Tests\Support\FmsFixtures;
use Tests\Support\PembayaranFixtures as F;

/**
 * Hook outbox FMS di PembayaranService::catatDariMidtrans: satu baris outbox per pembayaran, di transaksi yang sama
 * dengan baris buku, fitur mati secara bawaan (perilaku lama tidak berubah), kegagalan hook tidak pernah menahan uang,
 * dan tidak ada HTTP/email di jalur webhook/callback. API Midtrans dan FMS selalu dipalsukan.
 */
const KUNCI_SERVER_FMS = 'SB-Mid-server-TEST';

beforeEach(function () {
    F::siapkanPeran();
    config(['midtrans.server_key' => KUNCI_SERVER_FMS]);
    $this->travelTo(Carbon::parse('2026-12-08 10:00:00', 'Asia/Jakarta'));
});

/** Palsukan jawaban API Midtrans (Transaction::status) untuk semua order. */
function fmsAtPalsukan(object|array $transaksi): void
{
    test()->partialMock(MidtransPaymentService::class, function (MockInterface $mock) use ($transaksi) {
        $mock->shouldReceive('fetchStatus')->andReturn((object) $transaksi);
    });
}

/** Pesanan menunggu bayar + API Midtrans yang menjawab settlement untuknya. */
function fmsAtSiapBayar(string $jenis = 'FULL', array $atribut = [], array $transaksi = []): PesanProgram
{
    $pesanan = F::pesanan($jenis, $atribut + ['admin_fee' => 4440]);
    fmsAtPalsukan(FmsFixtures::transaksi($pesanan, $transaksi));

    return $pesanan;
}

function fmsAtSinkron(PesanProgram $pesanan): string
{
    return app(MidtransPaymentService::class)->sync($pesanan);
}

function fmsAtWebhook(PesanProgram $pesanan): Illuminate\Testing\TestResponse
{
    $transaksi = FmsFixtures::transaksi($pesanan);
    $payload = ['order_id' => $transaksi->order_id, 'status_code' => '200', 'gross_amount' => $transaksi->gross_amount, 'transaction_status' => 'settlement'];
    $payload['signature_key'] = hash('sha512', $payload['order_id'].$payload['status_code'].$payload['gross_amount'].KUNCI_SERVER_FMS);

    return test()->postJson(route('midtrans.notification'), $payload);
}

it('settlement lewat sinkron membuat TEPAT satu baris outbox bersama baris buku, tanpa HTTP', function () {
    FmsFixtures::aktifkan();
    Http::fake();
    $pesanan = fmsAtSiapBayar('DP');

    $hasil = fmsAtSinkron($pesanan);

    $buku = PembayaranPesanan::query()->where('pesan_program_id', $pesanan->id)->sole();
    $outbox = FmsOutbox::query()->sole();
    $payload = json_decode($outbox->payload, true);

    expect($hasil)->toBe(MidtransPaymentService::RESULT_PAID)
        ->and($outbox->pembayaran_pesanan_id)->toBe($buku->id)
        ->and($outbox->pesan_program_id)->toBe($pesanan->id)
        ->and($outbox->event_id)->toBe('midtrans:'.$pesanan->uuid)
        ->and($outbox->order_uuid)->toBe((string) $pesanan->uuid)
        ->and($outbox->status_sinkron)->toBe(FmsOutbox::PENDING)
        ->and($outbox->alasan)->toBeNull()
        ->and($outbox->percobaan)->toBe(0)
        ->and($outbox->resend_seq)->toBe(1)
        ->and($outbox->idempotency_key)->toBe('wp:midtrans:'.$pesanan->uuid)
        ->and($outbox->next_attempt_at->equalTo(now()))->toBeTrue()
        ->and($outbox->locked_until)->toBeNull()
        ->and($outbox->sent_at)->toBeNull()
        ->and($outbox->status_email)->toBeNull()
        ->and($outbox->payload_sha256)->toBe(hash('sha256', $outbox->payload))
        ->and($payload['payment']['kind'])->toBe('dp')
        ->and($payload['payment']['externalId'])->toBe($outbox->event_id)
        ->and($payload['payment']['midtrans']['transactionId'])->toBe($buku->midtrans_transaction_id);

    // Uang tercatat persis seperti tanpa FMS.
    $segar = $pesanan->fresh();
    expect($buku->nominal)->toBe(500000)->and($buku->jenis)->toBe('dp')
        ->and($segar->status)->toBe('paid_dp')
        ->and($segar->total_dibayar)->toBe(500000);

    Http::assertNothingSent();
});

it('webhook, webhook ganda, sinkron susulan, dan callback browser tetap satu baris outbox, tanpa HTTP', function () {
    FmsFixtures::aktifkan();
    Http::fake();
    $pesanan = fmsAtSiapBayar('FULL');

    fmsAtWebhook($pesanan)->assertOk();
    fmsAtWebhook($pesanan)->assertOk();
    $susulan = fmsAtSinkron($pesanan->fresh());
    $this->postJson(route('pay.success', ['pesanProgram' => $pesanan->uuid]))->assertOk();

    expect($susulan)->toBe(MidtransPaymentService::RESULT_ALREADY_PAID)
        ->and(PembayaranPesanan::query()->count())->toBe(1)
        ->and(FmsOutbox::query()->count())->toBe(1)
        ->and(FmsOutbox::query()->sole()->event_id)->toBe('midtrans:'.$pesanan->uuid);

    Http::assertNothingSent();
});

it('catatDariMidtrans dipanggil dua kali untuk transaksi yang sama: baris lama dikembalikan, outbox tidak bertambah', function () {
    FmsFixtures::aktifkan();
    $pesanan = F::pesanan('FULL', ['admin_fee' => 4440]);
    $transaksi = FmsFixtures::transaksi($pesanan);

    $pertama = F::layanan()->catatDariMidtrans($pesanan, $transaksi);
    $kedua = F::layanan()->catatDariMidtrans($pesanan->fresh(), $transaksi);

    expect($kedua->getKey())->toBe($pertama->getKey())
        ->and(PembayaranPesanan::query()->count())->toBe(1)
        ->and(FmsOutbox::query()->count())->toBe(1);
});

it('baris outbox ikut dibatalkan bersama baris buku bila transaksi luar gagal setelah hook', function () {
    FmsFixtures::aktifkan();
    $pesanan = F::pesanan('FULL', ['admin_fee' => 4440]);
    $transaksi = FmsFixtures::transaksi($pesanan);

    try {
        DB::transaction(function () use ($pesanan, $transaksi) {
            F::layanan()->catatDariMidtrans($pesanan, $transaksi);

            // Di dalam transaksi yang sama keduanya sudah ada.
            expect(PembayaranPesanan::query()->count())->toBe(1)->and(FmsOutbox::query()->count())->toBe(1);

            throw new RuntimeException('gagal sesudah hook');
        });
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toBe('gagal sesudah hook');
    }

    expect(PembayaranPesanan::query()->count())->toBe(0)
        ->and(FmsOutbox::query()->count())->toBe(0)
        ->and($pesanan->fresh()->total_dibayar)->toBe(0);
});

it('fitur mati secara bawaan: nol baris outbox, nol query ke fms_outbox, perilaku pembayaran tidak berubah', function () {
    Http::fake();
    $pesanan = fmsAtSiapBayar('FULL');

    DB::enableQueryLog();
    fmsAtSinkron($pesanan);
    $kueriOutbox = collect(DB::getQueryLog())->filter(fn (array $q) => str_contains($q['query'], 'fms_outbox'));

    expect(FmsOutbox::query()->count())->toBe(0)
        ->and($kueriOutbox)->toHaveCount(0)
        ->and(PembayaranPesanan::query()->count())->toBe(1)
        ->and($pesanan->fresh()->status)->toBe('paid_full');

    Http::assertNothingSent();
});

it('konfigurasi tidak lengkap atau sakelar mati: tidak ada baris outbox, pembayaran tetap tercatat', function (array $ubah) {
    FmsFixtures::aktifkan($ubah);
    $pesanan = fmsAtSiapBayar('FULL');

    fmsAtSinkron($pesanan);

    expect(FmsOutbox::query()->count())->toBe(0)
        ->and(PembayaranPesanan::query()->count())->toBe(1)
        ->and($pesanan->fresh()->status)->toBe('paid_full');
})->with([
    'sakelar mati' => [['enabled' => false]],
    'go-live kosong' => [['go_live_date' => '']],
    'go-live bukan tanggal' => [['go_live_date' => 'segera']],
    'rahasia kosong' => [['secret' => '']],
    'key id kosong' => [['key_id' => '']],
    'base url kosong' => [['base_url' => '']],
    'base url berpath' => [['base_url' => 'https://keuangan.example.id/prefiks']],
]);

it('sakelar menyala tanpa kredensial: satu warning log, nol baris outbox, nol HTTP, situs tetap jalan', function () {
    Log::spy();
    Http::fake();
    FmsFixtures::aktifkan(['key_id' => '', 'secret' => '']);

    fmsAtSinkron(fmsAtSiapBayar('FULL'));
    fmsAtSinkron(fmsAtSiapBayar('DP'));

    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $pesan, array $konteks) => $konteks === ['perlu_diperbaiki' => ['FMS_KEY_ID', 'FMS_SECRET']]);
    expect(FmsOutbox::query()->count())->toBe(0)
        ->and(PembayaranPesanan::query()->count())->toBe(2);
    Http::assertNothingSent();
});

it('filter go-live: dibayar sebelum 00:00 WIB tanggal go-live tidak dilaporkan, tepat pukul 00:00 dilaporkan', function (string $waktuBayar, int $jumlah) {
    FmsFixtures::aktifkan(['go_live_date' => '2026-12-08']);
    $pesanan = fmsAtSiapBayar('FULL', [], ['settlement_time' => $waktuBayar]);

    fmsAtSinkron($pesanan);

    expect(FmsOutbox::query()->count())->toBe($jumlah)
        ->and(PembayaranPesanan::query()->count())->toBe(1);
})->with([
    'sedetik sebelum go-live' => ['2026-12-07 23:59:59', 0],
    'tepat go-live' => ['2026-12-08 00:00:00', 1],
    'sesudah go-live' => ['2026-12-08 09:59:00', 1],
]);

it('hanya uang Midtrans jenis dp/penuh yang layak: manual, migrasi, refund, pelunasan, void, gratis, dan pesanan manual tidak', function () {
    FmsFixtures::aktifkan();
    $layanan = app(FmsOutboxService::class);
    $pesanan = F::pesanan('FULL');

    $midtrans = FmsFixtures::catat($pesanan);
    expect($layanan->layak($pesanan, $midtrans))->toBeTrue();

    foreach ([
        'manual' => ['sumber' => 'manual', 'jenis' => 'penuh'],
        'migrasi' => ['sumber' => 'migrasi', 'jenis' => 'pelunasan'],
        'refund' => ['sumber' => 'midtrans', 'jenis' => 'refund'],
        'pelunasan' => ['sumber' => 'midtrans', 'jenis' => 'pelunasan'],
    ] as $nama => $atribut) {
        $baris = PembayaranPesanan::factory()->create($atribut + ['pesan_program_id' => $pesanan->id, 'dibayar_at' => now()->subHour()]);

        expect($layanan->layak($pesanan, $baris))->toBeFalse("Baris {$nama} tidak boleh dilaporkan");
    }

    // Void: baris Midtrans yang dibatalkan super-admin tidak dilaporkan (lagi). Pesanan terpisah supaya total tidak bentrok.
    $pesananVoid = F::pesanan('FULL');
    $void = F::layanan()->batalkan(FmsFixtures::catat($pesananVoid), 'Salah input uji outbox', F::superAdmin());
    expect($void->isVoid())->toBeTrue()->and($layanan->layak($pesananVoid, $void))->toBeFalse();

    // Pesanan gratis atau manual (tanpa Midtrans) dan pesanan inputan admin.
    foreach (['free', 'manual'] as $tipe) {
        $p = F::pesanan('FULL', ['payment_type' => $tipe]);
        $b = PembayaranPesanan::factory()->midtrans('midtrans-'.$tipe, 'qris')->create(['pesan_program_id' => $p->id, 'jenis' => 'penuh', 'dibayar_at' => now()->subHour()]);
        expect($layanan->layak($p, $b))->toBeFalse("Pesanan {$tipe} tidak boleh dilaporkan");
    }

    $inputan = F::pesanan('FULL', ['dibuat_oleh' => F::admin()->id]);
    $b = PembayaranPesanan::factory()->midtrans('midtrans-inputan', 'qris')->create(['pesan_program_id' => $inputan->id, 'jenis' => 'penuh', 'dibayar_at' => now()->subHour()]);
    expect($layanan->layak($inputan, $b))->toBeFalse();
});

it('pembayaran manual dan pelunasan manual tidak pernah membuat baris outbox (hanya Midtrans pertama)', function () {
    FmsFixtures::aktifkan();
    $pesanan = fmsAtSiapBayar('DP');
    fmsAtSinkron($pesanan);

    F::layanan()->catat($pesanan->fresh(), F::data(['jenis' => 'pelunasan', 'nominal' => 1000000]), F::admin());

    expect(PembayaranPesanan::query()->count())->toBe(2)
        ->and(FmsOutbox::query()->count())->toBe(1)
        ->and(FmsOutbox::query()->sole()->pembayaran_pesanan_id)->toBe(PembayaranPesanan::query()->where('sumber', 'midtrans')->sole()->id);
});

it('pesanan yang lunas karena biaya layanan saja (tanpa baris buku) tidak membuat outbox', function () {
    FmsFixtures::aktifkan();
    $pesanan = F::pesanan('FULL', ['harga' => 0, 'admin_fee' => 4440]);

    $hasil = F::layanan()->catatDariMidtrans($pesanan, FmsFixtures::transaksi($pesanan));

    expect($hasil)->toBeNull()
        ->and(PembayaranPesanan::query()->count())->toBe(0)
        ->and(FmsOutbox::query()->count())->toBe(0);
});

it('data peserta yang tidak lolos validasi: baris NEEDS_ADMIN tanpa payload dan tanpa jadwal kirim, uang tetap tercatat', function () {
    FmsFixtures::aktifkan();
    Http::fake();
    $pesanan = fmsAtSiapBayar('FULL', ['email' => 'bukan-email']);

    fmsAtSinkron($pesanan);

    $outbox = FmsOutbox::query()->sole();

    expect($outbox->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN)
        ->and($outbox->alasan)->toBe(FmsPayloadHasil::EMAIL_TIDAK_VALID)
        ->and($outbox->payload)->toBeNull()
        ->and($outbox->payload_sha256)->toBeNull()
        ->and($outbox->next_attempt_at)->toBeNull()
        ->and($outbox->pesan_terakhir)->not->toBeEmpty()->not->toContain('bukan-email')
        ->and($outbox->event_id)->toBe('midtrans:'.$pesanan->uuid)
        ->and(PembayaranPesanan::query()->count())->toBe(1)
        ->and($pesanan->fresh()->status)->toBe('paid_full');

    Http::assertNothingSent();
});

it('id transaksi Midtrans yang sangat panjang tetap menghasilkan baris NEEDS_ADMIN yang muat di kolom (tanpa INSERT gagal)', function () {
    FmsFixtures::aktifkan();
    $pesanan = fmsAtSiapBayar('FULL', [], ['order_id' => str_repeat('a', 250)]);

    fmsAtSinkron($pesanan);

    $outbox = FmsOutbox::query()->sole();

    expect($outbox->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN)
        ->and($outbox->alasan)->toBe(FmsPayloadHasil::ID_TIDAK_VALID)
        ->and($outbox->payload)->toBeNull()
        ->and(strlen($outbox->event_id))->toBeLessThanOrEqual(200)
        ->and(strlen($outbox->idempotency_key))->toBeLessThanOrEqual(128)
        ->and(strlen($outbox->order_uuid))->toBeLessThanOrEqual(36)
        ->and(PembayaranPesanan::query()->count())->toBe(1);
});

it('catatAman idempoten: panggilan kedua mengembalikan baris yang sama dan tidak menambah baris', function () {
    FmsFixtures::aktifkan();
    $pesanan = F::pesanan('FULL', ['admin_fee' => 4440]);
    $buku = FmsFixtures::catat($pesanan);
    $transaksi = FmsFixtures::transaksi($pesanan);
    $locked = PesanProgram::query()->findOrFail($pesanan->id);

    $pertama = FmsOutbox::query()->sole();
    $kedua = FmsOutboxService::catatAman($locked, $buku, $transaksi);

    expect($kedua->is($pertama))->toBeTrue()
        ->and(FmsOutbox::query()->count())->toBe(1);
});

it('kegagalan menulis outbox (tabel belum ada) tidak menahan uang dan dilaporkan tanpa data pribadi', function () {
    Log::spy();
    FmsFixtures::aktifkan();
    $pesanan = fmsAtSiapBayar('FULL', ['nama' => 'Budi Rahasia', 'email' => 'budi.rahasia@example.com']);
    Schema::drop('fms_outbox_percobaan');
    Schema::drop('fms_outbox');

    $hasil = fmsAtSinkron($pesanan);

    expect($hasil)->toBe(MidtransPaymentService::RESULT_PAID)
        ->and(PembayaranPesanan::query()->count())->toBe(1)
        ->and($pesanan->fresh()->status)->toBe('paid_full')
        ->and($pesanan->fresh()->total_dibayar)->toBe(1500000);

    Log::shouldHaveReceived('error')->once()->withArgs(function (string $pesan, array $konteks) use ($pesanan) {
        $teks = $pesan.json_encode($konteks);

        return $konteks['order_uuid'] === (string) $pesanan->uuid
            && $konteks['exception'] === QueryException::class
            && ! str_contains($teks, 'budi.rahasia@example.com')
            && ! str_contains($teks, 'Budi Rahasia')
            && ! str_contains($teks, FmsFixtures::RAHASIA);
    });
});

it('kegagalan di dalam pembangun payload tidak menahan uang dan pesan galat tidak ikut dicatat', function () {
    Log::spy();
    FmsFixtures::aktifkan();
    $pesanan = fmsAtSiapBayar('FULL');
    app()->bind(FmsPayloadBuilder::class, fn () => throw new RuntimeException('meledak: budi@example.com'));

    $hasil = fmsAtSinkron($pesanan);

    expect($hasil)->toBe(MidtransPaymentService::RESULT_PAID)
        ->and(PembayaranPesanan::query()->count())->toBe(1)
        ->and(FmsOutbox::query()->count())->toBe(0)
        ->and($pesanan->fresh()->status)->toBe('paid_full');

    Log::shouldHaveReceived('error')->once()->withArgs(fn (string $pesan, array $konteks) => $konteks['exception'] === RuntimeException::class
        && ! str_contains($pesan.json_encode($konteks), 'budi@example.com'));
});

it('pelanggaran kunci unik di outbox (event_id sudah dipakai) ditelan: uang tetap tercatat, baris lama tidak tersentuh', function () {
    // Pesanan lain dibukukan SEBELUM FMS menyala supaya belum punya baris outbox otomatis.
    $lain = F::pesanan('FULL');
    $bukuLain = FmsFixtures::catat($lain);
    FmsFixtures::aktifkan();
    $pesanan = fmsAtSiapBayar('FULL');

    // Baris outbox lain yang sudah memakai event_id pesanan ini.
    $bentrok = new FmsOutbox;
    $bentrok->forceFill([
        'pesan_program_id' => $lain->id,
        'pembayaran_pesanan_id' => $bukuLain->id,
        'event_id' => 'midtrans:'.$pesanan->uuid,
        'order_uuid' => (string) $lain->uuid,
        'idempotency_key' => 'wp:midtrans:'.$pesanan->uuid,
        'status_sinkron' => FmsOutbox::SENT,
    ])->save();

    fmsAtSinkron($pesanan);

    expect(PembayaranPesanan::query()->where('pesan_program_id', $pesanan->id)->count())->toBe(1)
        ->and($pesanan->fresh()->status)->toBe('paid_full')
        ->and(FmsOutbox::query()->count())->toBe(1)
        ->and(FmsOutbox::query()->sole()->status_sinkron)->toBe(FmsOutbox::SENT);
});

it('kegagalan SETELAH insert outbox dibatalkan bersama savepoint-nya: tidak ada baris setengah jadi, uang tetap tercatat', function () {
    FmsFixtures::aktifkan();
    $pesanan = fmsAtSiapBayar('FULL');
    FmsOutbox::created(function () {
        throw new RuntimeException('gagal sesudah insert');
    });

    try {
        $hasil = fmsAtSinkron($pesanan);
    } finally {
        FmsOutbox::flushEventListeners();
    }

    expect($hasil)->toBe(MidtransPaymentService::RESULT_PAID)
        ->and(FmsOutbox::query()->count())->toBe(0)
        ->and(PembayaranPesanan::query()->count())->toBe(1)
        ->and($pesanan->fresh()->status)->toBe('paid_full');
});

it('deadlock atau koneksi putus TIDAK ditelan: dilempar ulang agar Laravel membatalkan transaksi dengan bersih', function () {
    FmsFixtures::aktifkan();
    $pesanan = F::pesanan('FULL', ['admin_fee' => 4440]);

    $pdo = new PDOException('Deadlock found when trying to get lock');
    $pdo->errorInfo = ['40001', 1213, 'Deadlock found when trying to get lock'];
    app()->bind(FmsPayloadBuilder::class, fn () => throw new QueryException('mysql', 'insert into fms_outbox', [], $pdo));

    try {
        F::layanan()->catatDariMidtrans($pesanan, FmsFixtures::transaksi($pesanan));
        $this->fail('Deadlock seharusnya dilempar ulang.');
    } catch (Throwable $e) {
        // Yang dilempar ulang pengecualian driver (tanpa SQL dan nilai bind), bukan QueryException pembungkusnya.
        expect($e)->toBeInstanceOf(PDOException::class)
            ->and($e->getMessage())->toContain('Deadlock found when trying to get lock')
            ->and($e->getPrevious())->toBeNull();
    }
});

it('deadlock yang dilempar ulang tidak membawa SQL dan nilai bind: nama dan email peserta tidak masuk log galat, dan tetap dikenali Laravel sebagai deadlock', function () {
    FmsFixtures::aktifkan();
    $pesanan = fmsAtSiapBayar('FULL');

    $pdo = new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction');
    $pdo->errorInfo = ['40001', 1213, 'Deadlock found when trying to get lock; try restarting transaction'];
    // Seperti INSERT outbox sungguhan: nilai bind memuat payload dengan data peserta.
    FmsOutbox::creating(function () use ($pdo) {
        throw new QueryException('mysql', 'insert into `fms_outbox` (`payload`) values (?)', ['{"participant":{"name":"Budi Rahasia","email":"budi.rahasia@example.com"}}'], $pdo);
    });

    try {
        fmsAtSinkron($pesanan);
        $this->fail('Deadlock seharusnya dilempar ulang.');
    } catch (Throwable $e) {
        $pesanSemua = '';
        for ($x = $e; $x !== null; $x = $x->getPrevious()) {
            $pesanSemua .= $x->getMessage()."\n";
        }

        $deteksi = new class
        {
            use Illuminate\Database\DetectsConcurrencyErrors;

            public function deadlock(Throwable $e): bool
            {
                return $this->causedByConcurrencyError($e);
            }
        };

        expect($pesanSemua)->not->toContain('budi.rahasia@example.com')
            ->and($pesanSemua)->not->toContain('Budi Rahasia')
            ->and($pesanSemua)->not->toContain('insert into')
            ->and($deteksi->deadlock($e))->toBeTrue();
    } finally {
        FmsOutbox::flushEventListeners();
    }

    // Transaksi pencatatan dibatalkan bersih bersama deadlock-nya (Midtrans mengulang webhook): tidak ada buku setengah jadi.
    expect(PembayaranPesanan::query()->count())->toBe(0)
        ->and(FmsOutbox::query()->count())->toBe(0);
});

it('koneksi putus saat ROLLBACK TO SAVEPOINT tidak ditelan: webhook gagal (Midtrans mengulang), bukan menjawab sukses tanpa buku', function () {
    FmsFixtures::aktifkan();
    $pesanan = fmsAtSiapBayar('FULL');

    // Meniru Connection::handleRollBackException pada koneksi putus: tingkat transaksi direset ke 0 lalu galat driver
    // dilempar. Tanpa deteksi tingkat transaksi, AuditLog::mematikanTransaksi() (mensyaratkan tingkat >= 1) menelannya.
    FmsOutbox::creating(function () {
        $koneksi = DB::connection();
        $properti = new ReflectionProperty($koneksi, 'transactions');
        $properti->setAccessible(true);
        $properti->setValue($koneksi, 0);

        throw new PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away');
    });

    try {
        fmsAtSinkron($pesanan);
        $this->fail('Koneksi putus di dalam savepoint seharusnya dilempar ulang.');
    } catch (Throwable $e) {
        expect($e)->toBeInstanceOf(PDOException::class)
            ->and($e->getMessage())->toContain('server has gone away');
    } finally {
        FmsOutbox::flushEventListeners();
    }
});

it('kegagalan biasa di dalam savepoint (tingkat transaksi kembali ke semula) tetap ditelan: tidak ada pelemparan ulang yang salah', function () {
    FmsFixtures::aktifkan();
    $pesanan = fmsAtSiapBayar('FULL');
    FmsOutbox::creating(function () {
        throw new RuntimeException('galat program biasa');
    });

    try {
        $hasil = fmsAtSinkron($pesanan);
    } finally {
        FmsOutbox::flushEventListeners();
    }

    expect($hasil)->toBe(MidtransPaymentService::RESULT_PAID)
        ->and(PembayaranPesanan::query()->count())->toBe(1)
        ->and(FmsOutbox::query()->count())->toBe(0);
});

it('hook tidak menyentuh pesanan: kolom ringkasan dan status identik dengan hasil tanpa FMS', function () {
    // Tanpa FMS.
    $tanpa = fmsAtSiapBayar('DP');
    fmsAtSinkron($tanpa);
    $hasilTanpa = $tanpa->fresh()->only(['status', 'total_tagihan', 'total_dibayar', 'paid_at', 'lunas_at', 'midtrans_status', 'payment_type']);

    // Dengan FMS, pesanan setara.
    FmsFixtures::aktifkan();
    $dengan = fmsAtSiapBayar('DP');
    fmsAtSinkron($dengan);
    $hasilDengan = $dengan->fresh()->only(['status', 'total_tagihan', 'total_dibayar', 'paid_at', 'lunas_at', 'midtrans_status', 'payment_type']);

    expect($hasilDengan)->toBe($hasilTanpa)
        ->and(FmsOutbox::query()->count())->toBe(1);
});

it('jalur webhook tidak mengirim HTTP maupun email dan tidak menambah panggilan keluar apa pun', function () {
    FmsFixtures::aktifkan();
    Http::fake();
    Illuminate\Support\Facades\Mail::fake();
    Illuminate\Support\Facades\Notification::fake();
    $pesanan = fmsAtSiapBayar('FULL');

    fmsAtWebhook($pesanan)->assertOk();

    Http::assertNothingSent();
    Illuminate\Support\Facades\Mail::assertNothingSent();
    Illuminate\Support\Facades\Mail::assertNothingQueued();
    Illuminate\Support\Facades\Notification::assertNothingSent();
    expect(FmsOutbox::query()->count())->toBe(1);
});
