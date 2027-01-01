<?php

use App\Models\FmsOutbox;
use App\Models\FmsOutboxPercobaan;
use App\Models\PembayaranPesanan;
use App\Services\Fms\FmsBackoff;
use App\Services\Fms\FmsPengirimOutbox;
use App\Services\Fms\FmsSigner;
use App\Services\Fms\FmsSirkuit;
use Illuminate\Http\Client\ConnectionException;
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
 * Pengirim outbox FMS (fms:kirim-outbox) dengan Http::fake: klaim atomik, kunci idempotensi yang stabil di semua retry
 * otomatis, nonce baru tiap percobaan, backoff 1m/5m/15m/1j/6j, batas 7 hari, sakelar sirkuit, lease, pra-cek ledger, dan
 * larangan data pribadi/rahasia di riwayat dan log. Tidak ada jaringan nyata.
 */
beforeEach(function () {
    F::siapkanPeran();
    Cache::flush();
    config(['midtrans.server_key' => 'SB-Mid-server-TEST']);
    // Jitter nol (nilai acak 0,5 = faktor 1,0) supaya jadwal backoff dapat diperiksa persis.
    app()->instance(FmsBackoff::class, new FmsBackoff(fn () => 0.5));
    $this->travelTo(Carbon::parse('2026-12-08 10:00:00', 'Asia/Jakarta'));
});

function kirimJalankan(array $opsi = []): int
{
    return Artisan::call('fms:kirim-outbox', $opsi);
}

function kirimSegar(FmsOutbox $baris): FmsOutbox
{
    return FmsOutbox::query()->findOrFail($baris->id);
}

/** Nilai header pertama sebuah permintaan terekam. */
function kirimHeader(Request $r, string $nama): string
{
    return $r->header($nama)[0] ?? '';
}

it('201 -> SENT: nomor, jenis dokumen, status, X-Request-Id tersimpan; riwayat tercatat; kunci wp:<externalId>', function () {
    $baris = FX::outboxSiap('DP');
    $rekam = FX::palsukan([FX::sukses(201, ['number' => '00457', 'documentType' => 'INVOICE', 'paymentStatus' => 'PARTIAL'], ['X-Request-Id' => 'req-abc-1'])]);

    kirimJalankan();

    $segar = kirimSegar($baris);
    $riwayat = FmsOutboxPercobaan::query()->where('fms_outbox_id', $baris->id)->sole();

    expect($rekam)->toHaveCount(1)
        ->and($segar->status_sinkron)->toBe(FmsOutbox::SENT)
        ->and($segar->fms_invoice_number)->toBe('00457')
        ->and($segar->fms_document_type)->toBe('INVOICE')
        ->and($segar->fms_payment_status)->toBe('PARTIAL')
        ->and($segar->fms_request_id)->toBe('req-abc-1')
        ->and($segar->last_http_status)->toBe(201)
        ->and($segar->sent_at->equalTo(now()))->toBeTrue()
        ->and($segar->alasan)->toBeNull()
        ->and($segar->pesan_terakhir)->toBeNull()
        ->and($segar->next_attempt_at)->toBeNull()
        ->and($segar->locked_until)->toBeNull()
        ->and($segar->percobaan)->toBe(1)
        ->and($segar->idempotency_key)->toBe('wp:midtrans:'.$baris->order_uuid)
        ->and(kirimHeader($rekam[0], 'Idempotency-Key'))->toBe('wp:midtrans:'.$baris->order_uuid)
        ->and($riwayat->tipe)->toBe('POST')
        ->and($riwayat->http_status)->toBe(201)
        ->and($riwayat->fms_request_id)->toBe('req-abc-1')
        ->and($riwayat->idempotency_key)->toBe($segar->idempotency_key)
        ->and($riwayat->durasi_ms)->toBeInt()
        ->and($riwayat->oleh)->toBeNull();
});

it('200 (kunci baru menabrak externalId yang sudah tercatat) diperlakukan sama dengan 201: SENT', function () {
    $baris = FX::outboxSiap();
    FX::palsukan([FX::sukses(200)]);

    kirimJalankan();

    expect(kirimSegar($baris)->status_sinkron)->toBe(FmsOutbox::SENT);
});

it('jawaban yang diputar ulang (Idempotent-Replay: true) juga SENT dan tercatat sebagai replay', function () {
    $baris = FX::outboxSiap();
    FX::palsukan([FX::sukses(201, [], ['Idempotent-Replay' => 'true'])]);

    kirimJalankan();

    expect(kirimSegar($baris)->status_sinkron)->toBe(FmsOutbox::SENT)
        ->and(FmsOutboxPercobaan::query()->sole()->ringkasan)->toContain('diputar ulang');
});

it('permintaan: URL, metode, badan = payload beku persis, header lengkap, tanda tangan dapat dihitung ulang', function () {
    $baris = FX::outboxSiap('FULL');
    $rekam = FX::palsukan([FX::sukses()]);

    kirimJalankan();

    /** @var Request $r */
    $r = $rekam[0];

    expect($r->method())->toBe('POST')
        ->and($r->url())->toBe('https://keuangan.example.id/api/integration/v1/participant-payments')
        ->and($r->body())->toBe($baris->payload)
        ->and(hash('sha256', $r->body()))->toBe($baris->payload_sha256)
        ->and(kirimHeader($r, 'X-FMS-Key'))->toBe(FX::KEY_ID)
        ->and(kirimHeader($r, 'X-FMS-Nonce'))->toMatch(FmsSigner::POLA_NONCE)
        ->and(kirimHeader($r, 'Content-Type'))->toBe('application/json');

    $hitung = FmsSigner::tandaTangan(FX::RAHASIA, 'POST', '/api/integration/v1/participant-payments', '', kirimHeader($r, 'X-FMS-Timestamp'), kirimHeader($r, 'X-FMS-Nonce'), $r->body());

    expect(kirimHeader($r, 'X-FMS-Signature'))->toBe($hitung);
});

it('kunci idempotensi dan badan STABIL di semua retry otomatis, nonce dan tanda tangan baru tiap percobaan, backoff 1m/5m/15m/1j/6j', function () {
    $baris = FX::outboxSiap();
    $rekam = FX::palsukan([FX::galat(500, 'INTERNAL')]);

    $jedaDiharapkan = [60, 300, 900, 3600, 21600, 21600];

    foreach ($jedaDiharapkan as $i => $jeda) {
        kirimJalankan();
        $segar = kirimSegar($baris);

        expect($segar->status_sinkron)->toBe(FmsOutbox::FAILED_RETRYABLE)
            ->and($segar->percobaan)->toBe($i + 1)
            ->and($segar->last_http_status)->toBe(500)
            ->and($segar->alasan)->toBe('HTTP_500')
            ->and($segar->next_attempt_at->equalTo(now()->addSeconds($jeda)))->toBeTrue()
            ->and($segar->locked_until)->toBeNull();

        // Belum jatuh tempo: putaran berikut tidak mengirim apa pun.
        $sebelum = count($rekam);
        kirimJalankan();
        expect(count($rekam))->toBe($sebelum);

        $this->travelTo($segar->next_attempt_at->copy());
    }

    $kunci = array_unique(array_map(fn (Request $r) => kirimHeader($r, 'Idempotency-Key'), $rekam->getArrayCopy()));
    $nonce = array_map(fn (Request $r) => kirimHeader($r, 'X-FMS-Nonce'), $rekam->getArrayCopy());
    $tanda = array_map(fn (Request $r) => kirimHeader($r, 'X-FMS-Signature'), $rekam->getArrayCopy());
    $badan = array_unique(array_map(fn (Request $r) => $r->body(), $rekam->getArrayCopy()));

    expect(count($rekam))->toBe(6)
        ->and($kunci)->toBe(['wp:midtrans:'.$baris->order_uuid])
        ->and($badan)->toBe([$baris->payload])
        ->and(array_unique($nonce))->toHaveCount(6)
        ->and(array_unique($tanda))->toHaveCount(6);
});

it('jitter backoff +-10% dan Retry-After tidak pernah dilanggar', function () {
    $baris = FX::outboxSiap();

    app()->instance(FmsBackoff::class, new FmsBackoff(fn () => 0.0));
    FX::palsukan([FX::galat(502, 'BAD_GATEWAY')]);
    kirimJalankan();
    $awal = kirimSegar($baris)->next_attempt_at;
    expect($awal->equalTo(now()->addSeconds(54)))->toBeTrue();

    $this->travelTo($awal->copy());
    app()->forgetInstance(FmsPengirimOutbox::class);
    app()->instance(FmsBackoff::class, new FmsBackoff(fn () => 0.999999));
    FX::palsukan([FX::galat(500, 'INTERNAL', null, [], ['Retry-After' => '1000'])]);
    kirimJalankan();

    // Kegagalan ke-2: dasar 300 detik (+10% = 330), tetapi Retry-After 1000 detik lebih besar dan menang.
    expect(kirimSegar($baris)->next_attempt_at->equalTo(now()->addSeconds(1000)))->toBeTrue();
});

it('timeout atau galat koneksi = FAILED_RETRYABLE (JARINGAN) dengan kunci yang sama', function () {
    $baris = FX::outboxSiap();
    FX::palsukan([new ConnectionException('cURL error 28: Operation timed out')]);

    kirimJalankan();

    $segar = kirimSegar($baris);
    $riwayat = FmsOutboxPercobaan::query()->sole();

    expect($segar->status_sinkron)->toBe(FmsOutbox::FAILED_RETRYABLE)
        ->and($segar->alasan)->toBe('JARINGAN')
        ->and($segar->last_http_status)->toBe(0)
        ->and($segar->idempotency_key)->toBe('wp:midtrans:'.$baris->order_uuid)
        ->and($riwayat->http_status)->toBe(0)
        ->and($riwayat->ringkasan)->toBe('Tidak ada jawaban (jaringan)')
        ->and($riwayat->ringkasan)->not->toContain('cURL');
});

it('409 IDEMPOTENCY_IN_PROGRESS dicoba lagi dengan kunci sama, jeda tidak kurang dari Retry-After', function () {
    $baris = FX::outboxSiap();
    FX::palsukan([FX::galat(409, 'IDEMPOTENCY_IN_PROGRESS', null, [], ['Retry-After' => '2'])]);

    kirimJalankan();

    $segar = kirimSegar($baris);
    expect($segar->status_sinkron)->toBe(FmsOutbox::FAILED_RETRYABLE)
        ->and($segar->alasan)->toBe('IDEMPOTENCY_IN_PROGRESS')
        ->and($segar->resend_seq)->toBe(1)
        ->and($segar->idempotency_key)->toBe('wp:midtrans:'.$baris->order_uuid);
});

it('409 CONCURRENT_DUPLICATE: SEKALI pindah ke kunci :r2 setelah ~15 detik tanpa menghabiskan backoff; yang kedua hanya coba lagi biasa', function () {
    $baris = FX::outboxSiap();
    $rekam = FX::palsukan([
        FX::galat(409, 'CONFLICT', 'CONCURRENT_DUPLICATE'),
        FX::galat(409, 'CONFLICT', 'CONCURRENT_DUPLICATE'),
        FX::sukses(200),
    ]);

    kirimJalankan();
    $segar = kirimSegar($baris);

    expect($segar->status_sinkron)->toBe(FmsOutbox::FAILED_RETRYABLE)
        ->and($segar->resend_seq)->toBe(2)
        ->and($segar->idempotency_key)->toBe('wp:midtrans:'.$baris->order_uuid.':r2')
        ->and($segar->percobaan)->toBe(0)
        ->and($segar->alasan)->toBe('CONCURRENT_DUPLICATE')
        ->and($segar->next_attempt_at->equalTo(now()->addSeconds(15)))->toBeTrue();

    $this->travelTo(now()->addSeconds(16));
    kirimJalankan();
    $kedua = kirimSegar($baris);

    // Kunci :r2 dikirim; menabrak lagi: tidak pindah kunci lagi (sekali saja), backoff biasa dengan kunci :r2.
    expect(kirimHeader($rekam[1], 'Idempotency-Key'))->toBe('wp:midtrans:'.$baris->order_uuid.':r2')
        ->and($kedua->resend_seq)->toBe(2)
        ->and($kedua->idempotency_key)->toBe('wp:midtrans:'.$baris->order_uuid.':r2')
        ->and($kedua->percobaan)->toBe(1)
        ->and($kedua->status_sinkron)->toBe(FmsOutbox::FAILED_RETRYABLE);

    $this->travelTo($kedua->next_attempt_at->copy());
    kirimJalankan();

    expect(kirimSegar($baris)->status_sinkron)->toBe(FmsOutbox::SENT)
        ->and(kirimHeader($rekam[2], 'Idempotency-Key'))->toBe('wp:midtrans:'.$baris->order_uuid.':r2');
});

it('penolakan bisnis permanen -> NEEDS_ADMIN dengan alasan FMS, TANPA retry, pesan dari katalog (bukan teks bebas FMS)', function () {
    $baris = FX::outboxSiap();
    $rekam = FX::palsukan([FX::galat(422, 'VALIDATION', 'PRICE_MISMATCH')]);

    kirimJalankan();

    $segar = kirimSegar($baris);
    expect($segar->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN)
        ->and($segar->alasan)->toBe('PRICE_MISMATCH')
        ->and($segar->pesan_terakhir)->toContain('Total tagihan')
        ->and($segar->pesan_terakhir)->not->toContain('budi@example.com')
        ->and($segar->last_http_status)->toBe(422)
        ->and($segar->fms_request_id)->toBe('req-galat-1')
        ->and($segar->next_attempt_at)->toBeNull()
        ->and($segar->locked_until)->toBeNull();

    // Tidak pernah dicoba lagi otomatis.
    $this->travelTo(now()->addDays(2));
    kirimJalankan();
    expect($rekam)->toHaveCount(1);
});

it('VALIDATION tanpa reason (bug klien): NEEDS_ADMIN, hanya path fieldErrors yang disimpan', function () {
    $baris = FX::outboxSiap();
    FX::palsukan([FX::galat(422, 'VALIDATION', null, ['fieldErrors' => ['registration.participant.email' => 'nilai bocor budi@example.com']])]);

    kirimJalankan();

    $segar = kirimSegar($baris);
    expect($segar->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN)
        ->and($segar->alasan)->toBe('VALIDATION')
        ->and($segar->pesan_terakhir)->toContain('registration.participant.email')
        ->and($segar->pesan_terakhir)->not->toContain('budi@example.com')->not->toContain('nilai bocor');
});

it('422 BEFORE_GO_LIVE -> IGNORED (bukan masalah admin)', function () {
    $baris = FX::outboxSiap();
    FX::palsukan([FX::galat(422, 'VALIDATION', 'BEFORE_GO_LIVE')]);

    kirimJalankan();

    $segar = kirimSegar($baris);
    expect($segar->status_sinkron)->toBe(FmsOutbox::IGNORED)->and($segar->alasan)->toBe('BEFORE_GO_LIVE');
});

it('401, 403, 429, dan 503 membuka sirkuit: batch berhenti, baris tidak menghabiskan percobaan dan dijadwalkan ke akhir penundaan', function (array $balasan, string $sebab, int $menitMinimum) {
    $pertama = FX::outboxSiap();
    $kedua = FX::outboxSiap();
    $rekam = FX::palsukan([$balasan]);

    kirimJalankan();

    $a = kirimSegar($pertama);
    $b = kirimSegar($kedua);
    $sirkuit = new FmsSirkuit;

    expect($rekam)->toHaveCount(1)
        ->and($a->status_sinkron)->toBe(FmsOutbox::FAILED_RETRYABLE)
        ->and($a->percobaan)->toBe(0)
        ->and($a->alasan)->toBe($sebab)
        ->and($a->next_attempt_at->greaterThanOrEqualTo(now()->addMinutes($menitMinimum)))->toBeTrue()
        ->and($b->status_sinkron)->toBe(FmsOutbox::PENDING)
        ->and($b->percobaan)->toBe(0)
        ->and($sirkuit->terbuka())->toBeTrue()
        ->and($sirkuit->sebab())->toBe($sebab);

    // Selama terbuka tidak ada permintaan sama sekali (mis. cron menit berikutnya).
    $this->travelTo(now()->addMinutes(5));
    kirimJalankan();
    expect($rekam)->toHaveCount(1);

    // Sesudah penundaan sirkuit tertutup dan pengiriman berlanjut.
    $this->travelTo(now()->addMinutes($menitMinimum + 1));
    kirimJalankan();
    expect(count($rekam))->toBeGreaterThan(1);
})->with([
    '401 AUTH_FAILED' => [fn () => FX::galat(401, 'AUTH_FAILED'), 'AUTH_FAILED', 15],
    '401 TIMESTAMP_SKEW' => [fn () => FX::galat(401, 'TIMESTAMP_SKEW', null, ['serverTime' => 1790000000]), 'TIMESTAMP_SKEW', 15],
    '403 FORBIDDEN_IP' => [fn () => FX::galat(403, 'FORBIDDEN_IP'), 'FORBIDDEN_IP', 15],
    '429 RATE_LIMITED dengan Retry-After 20 menit' => [fn () => FX::galat(429, 'RATE_LIMITED', null, [], ['Retry-After' => '1200']), 'RATE_LIMITED', 20],
    '503 INTEGRATION_DISABLED' => [fn () => FX::galat(503, 'INTEGRATION_DISABLED'), 'INTEGRATION_DISABLED', 15],
]);

it('tiga kegagalan koneksi beruntun membuka sirkuit: baris keempat tidak disentuh', function () {
    $baris = [FX::outboxSiap(), FX::outboxSiap(), FX::outboxSiap(), FX::outboxSiap()];
    $rekam = FX::palsukan([new ConnectionException('timeout')]);

    kirimJalankan();

    expect($rekam)->toHaveCount(3)
        ->and((new FmsSirkuit)->terbuka())->toBeTrue()
        ->and((new FmsSirkuit)->sebab())->toBe('KONEKSI_GAGAL_BERUNTUN');

    $ketiga = kirimSegar($baris[2]);
    $keempat = kirimSegar($baris[3]);

    expect($ketiga->status_sinkron)->toBe(FmsOutbox::FAILED_RETRYABLE)
        ->and($ketiga->next_attempt_at->greaterThanOrEqualTo(now()->addMinutes(15)))->toBeTrue()
        ->and($keempat->status_sinkron)->toBe(FmsOutbox::PENDING)
        ->and($keempat->percobaan)->toBe(0);
});

it('kegagalan koneksi yang diselingi jawaban HTTP tidak dianggap beruntun', function () {
    FX::outboxSiap();
    FX::outboxSiap();
    FX::outboxSiap();
    $rekam = FX::palsukan([new ConnectionException('timeout'), new ConnectionException('timeout'), FX::galat(500, 'INTERNAL')]);

    kirimJalankan();

    expect($rekam)->toHaveCount(3)->and((new FmsSirkuit)->terbuka())->toBeFalse();

    $this->travelTo(now()->addHours(7));
    FX::palsukan([new ConnectionException('timeout')]);
    kirimJalankan();
    // Rangkaian dimulai dari nol setelah jawaban HTTP: tiga gagal koneksi baru diperlukan untuk membuka sirkuit.
    expect((new FmsSirkuit)->terbuka())->toBeTrue();
});

it('sirkuit dan peringatannya tidak memuat rahasia; TIMESTAMP_SKEW mencatat selisih jam', function () {
    FX::outboxSiap();
    FX::palsukan([FX::galat(401, 'TIMESTAMP_SKEW', null, ['serverTime' => now()->getTimestamp() + 400])]);
    $log = kirimLogUji();

    kirimJalankan();

    $teks = kirimTeksLog($log);
    expect($teks)->toContain('selisih_jam_detik')->toContain('400')
        ->and($teks)->not->toContain(FX::RAHASIA)->not->toContain(FX::KEY_ID);
});

it('lease: baris SENDING yang lease-nya belum habis tidak diklaim; yang sudah habis dipulihkan dan dikirim dengan kunci dan badan yang sama', function () {
    $baris = FX::outboxSiap();
    $rekam = FX::palsukan([FX::sukses(201, [], ['Idempotent-Replay' => 'true'])]);

    DB::table('fms_outbox')->where('id', $baris->id)->update([
        'status_sinkron' => FmsOutbox::SENDING, 'percobaan' => 1, 'locked_until' => now()->addMinutes(3), 'next_attempt_at' => now()->subMinute(),
    ]);
    kirimJalankan();
    expect($rekam)->toHaveCount(0)->and(kirimSegar($baris)->status_sinkron)->toBe(FmsOutbox::SENDING);

    $this->travelTo(now()->addMinutes(4));
    kirimJalankan();

    $segar = kirimSegar($baris);
    expect($rekam)->toHaveCount(1)
        ->and(kirimHeader($rekam[0], 'Idempotency-Key'))->toBe('wp:midtrans:'.$baris->order_uuid)
        ->and($rekam[0]->body())->toBe($baris->payload)
        ->and($segar->status_sinkron)->toBe(FmsOutbox::SENT)
        ->and($segar->percobaan)->toBe(2);
});

it('klaim compare-and-swap: dua pemanggil pada baris yang sama, hanya satu pemenang', function () {
    $baris = FX::outboxSiap();
    $klaim = new ReflectionMethod(FmsPengirimOutbox::class, 'klaim');
    $pengirim = app(FmsPengirimOutbox::class);

    $pertama = $klaim->invoke($pengirim, $baris->id);
    $kedua = $klaim->invoke($pengirim, $baris->id);
    $segar = kirimSegar($baris);

    expect($pertama)->toBeInstanceOf(FmsOutbox::class)
        ->and($kedua)->toBeNull()
        ->and($segar->status_sinkron)->toBe(FmsOutbox::SENDING)
        ->and($segar->percobaan)->toBe(1)
        ->and($segar->locked_until->equalTo(now()->addMinutes(FmsPengirimOutbox::LEASE_MENIT)))->toBeTrue();
});

it('command kedua yang berpapasan saat pengiriman berjalan tidak mengirim ganda (lease)', function () {
    FX::outboxSiap();
    $dalam = 0;
    $rekam = FX::palsukan([function (Request $r) use (&$dalam) {
        // Putaran kedua dijalankan SELAMA permintaan pertama masih berlangsung.
        if ($dalam === 0) {
            $dalam++;
            kirimJalankan();
        }

        return Http::response(FX::sukses()[1], 201);
    }]);

    kirimJalankan();

    expect($rekam)->toHaveCount(1)->and(FmsOutbox::query()->sole()->status_sinkron)->toBe(FmsOutbox::SENT);
});

it('hasil dibuang bila lease sudah diambil proses lain di tengah kirim (tidak menimpa)', function () {
    $baris = FX::outboxSiap();
    FX::palsukan([function (Request $r) use ($baris) {
        // Proses lain mengklaim ulang baris ini (lease dianggap habis) selagi POST berjalan.
        DB::table('fms_outbox')->where('id', $baris->id)->update(['percobaan' => 99]);

        return Http::response(FX::sukses()[1], 201);
    }]);

    kirimJalankan();

    expect(kirimSegar($baris)->status_sinkron)->toBe(FmsOutbox::SENDING)->and(kirimSegar($baris)->percobaan)->toBe(99);
});

it('pra-cek ledger: pembayaran sumber yang sudah di-void TIDAK dikirim (IGNORED, PEMBAYARAN_DIBATALKAN)', function () {
    $baris = FX::outboxSiap();
    $buku = PembayaranPesanan::query()->findOrFail($baris->pembayaran_pesanan_id);
    F::layanan()->batalkan($buku, 'Salah catat', F::superAdmin());
    $rekam = FX::palsukan([FX::sukses()]);

    kirimJalankan();

    $segar = kirimSegar($baris);
    expect($rekam)->toHaveCount(0)
        ->and($segar->status_sinkron)->toBe(FmsOutbox::IGNORED)
        ->and($segar->alasan)->toBe('PEMBAYARAN_DIBATALKAN')
        ->and($segar->pesan_terakhir)->toContain('dibatalkan');
});

it('pra-cek ledger: refund PENUH sebelum terkirim -> IGNORED (PEMBAYARAN_DIREFUND); refund SEBAGIAN tetap dikirim', function () {
    $penuh = FX::outboxSiap('FULL');
    $sebagian = FX::outboxSiap('FULL');
    $super = F::superAdmin();

    F::layanan()->catatRefund($penuh->pesanan()->first(), 1500000, 'Peserta mundur', $super);
    F::layanan()->catatRefund($sebagian->pesanan()->first(), 100000, 'Kelebihan', $super);
    $rekam = FX::palsukan([FX::sukses()]);

    kirimJalankan();

    expect(kirimSegar($penuh)->status_sinkron)->toBe(FmsOutbox::IGNORED)
        ->and(kirimSegar($penuh)->alasan)->toBe('PEMBAYARAN_DIREFUND')
        ->and(kirimSegar($sebagian)->status_sinkron)->toBe(FmsOutbox::SENT)
        ->and($rekam)->toHaveCount(1);
});

it('batas 7 hari: retry otomatis berhenti dengan NEEDS_ADMIN/RETRY_HABIS; sebelum itu masih dicoba lagi', function () {
    $baris = FX::outboxSiap();
    FX::palsukan([FX::galat(500, 'INTERNAL')]);

    kirimJalankan();
    expect(kirimSegar($baris)->status_sinkron)->toBe(FmsOutbox::FAILED_RETRYABLE);

    $this->travelTo(now()->addDays(6)->addHours(23));
    kirimJalankan();
    expect(kirimSegar($baris)->status_sinkron)->toBe(FmsOutbox::FAILED_RETRYABLE);

    $this->travelTo(now()->addDays(1));
    kirimJalankan();

    $segar = kirimSegar($baris);
    expect($segar->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN)
        ->and($segar->alasan)->toBe('RETRY_HABIS')
        ->and($segar->pesan_terakhir)->toContain('HTTP_500');
});

it('balasan tak dikenal dicoba paling banyak 3 kali lalu menunggu admin', function () {
    $baris = FX::outboxSiap();
    FX::palsukan([[418, ['x' => 1], []]]);

    foreach ([1, 2] as $_) {
        kirimJalankan();
        expect(kirimSegar($baris)->status_sinkron)->toBe(FmsOutbox::FAILED_RETRYABLE);
        $this->travelTo(kirimSegar($baris)->next_attempt_at->copy());
    }

    kirimJalankan();

    expect(kirimSegar($baris)->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN)
        ->and(kirimSegar($baris)->alasan)->toBe('RESPONS_TIDAK_DIKENAL');
});

it('payload yang sidik jarinya tidak cocok TIDAK dikirim (PAYLOAD_RUSAK); payload kosong -> DATA_TIDAK_LENGKAP', function () {
    $rusak = FX::outboxSiap();
    $kosong = FX::outboxSiap();
    DB::table('fms_outbox')->where('id', $rusak->id)->update(['payload' => $rusak->payload.' ']);
    DB::table('fms_outbox')->where('id', $kosong->id)->update(['payload' => null]);
    $rekam = FX::palsukan([FX::sukses()]);

    kirimJalankan();

    expect($rekam)->toHaveCount(0)
        ->and(kirimSegar($rusak)->alasan)->toBe('PAYLOAD_RUSAK')
        ->and(kirimSegar($rusak)->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN)
        ->and(kirimSegar($kosong)->alasan)->toBe('DATA_TIDAK_LENGKAP');
});

it('batas --limit dan urutan: yang paling lama menunggu didahulukan', function () {
    $a = FX::outboxSiap();
    $b = FX::outboxSiap();
    $c = FX::outboxSiap();
    DB::table('fms_outbox')->where('id', $a->id)->update(['next_attempt_at' => now()->subMinutes(1)]);
    DB::table('fms_outbox')->where('id', $b->id)->update(['next_attempt_at' => now()->subMinutes(30)]);
    DB::table('fms_outbox')->where('id', $c->id)->update(['next_attempt_at' => now()->subMinutes(10)]);
    $rekam = FX::palsukan([FX::sukses()]);

    kirimJalankan(['--limit' => 2]);

    expect($rekam)->toHaveCount(2)
        ->and(kirimSegar($b)->status_sinkron)->toBe(FmsOutbox::SENT)
        ->and(kirimSegar($c)->status_sinkron)->toBe(FmsOutbox::SENT)
        ->and(kirimSegar($a)->status_sinkron)->toBe(FmsOutbox::PENDING);
});

it('anggaran waktu --detik: putaran berhenti bila waktunya habis dan sisa baris menunggu putaran berikut', function () {
    $a = FX::outboxSiap();
    $b = FX::outboxSiap();
    $rekam = FX::palsukan([function (Request $r) {
        // Permintaan pertama "memakan" 50 detik.
        test()->travelTo(now()->addSeconds(50));

        return Http::response(FX::sukses()[1], 201);
    }]);

    kirimJalankan(['--detik' => 40]);

    expect($rekam)->toHaveCount(1)
        ->and(FmsOutbox::query()->where('status_sinkron', FmsOutbox::SENT)->count())->toBe(1)
        ->and(FmsOutbox::query()->where('status_sinkron', FmsOutbox::PENDING)->count())->toBe(1);

    kirimJalankan(['--detik' => 40]);
    expect($rekam)->toHaveCount(2)->and(FmsOutbox::query()->where('status_sinkron', FmsOutbox::SENT)->count())->toBe(2);
});

it('fitur mati (bawaan): tidak ada HTTP, tidak ada perubahan, keluaran menyebut nonaktif', function () {
    $baris = FX::outboxSiap();
    config(['fms.enabled' => false]);
    $rekam = FX::palsukan([FX::sukses()]);

    $this->artisan('fms:kirim-outbox')->expectsOutputToContain('nonaktif')->assertSuccessful();

    expect($rekam)->toHaveCount(0)->and(kirimSegar($baris)->status_sinkron)->toBe(FmsOutbox::PENDING)->and(kirimSegar($baris)->percobaan)->toBe(0);
});

it('konfigurasi tidak lengkap saat sakelar menyala: tidak ada HTTP (kredensial kosong = fitur mati)', function () {
    $baris = FX::outboxSiap();
    config(['fms.secret' => '']);
    $rekam = FX::palsukan([FX::sukses()]);

    kirimJalankan();

    expect($rekam)->toHaveCount(0)->and(kirimSegar($baris)->status_sinkron)->toBe(FmsOutbox::PENDING);
});

it('SENT: status email PENDING hanya bila FMS_EMAIL_ENABLED menyala; mati (bawaan) = tetap kosong', function (bool $emailAktif, ?string $diharapkan) {
    $baris = FX::outboxSiap();
    config(['fms.email_enabled' => $emailAktif]);
    FX::palsukan([FX::sukses()]);

    kirimJalankan();

    $segar = kirimSegar($baris);
    expect($segar->status_sinkron)->toBe(FmsOutbox::SENT)
        ->and($segar->status_email)->toBe($diharapkan)
        ->and($diharapkan === null ? $segar->email_next_attempt_at : $segar->email_next_attempt_at->equalTo(now()))->toBe($diharapkan === null ? null : true);
})->with([
    'email menyala' => [true, FmsOutbox::PENDING],
    'email mati (bawaan)' => [false, null],
]);

it('baris susulan (status_email DILEWATI) tidak pernah menjadi PENDING walau email menyala', function () {
    $baris = FX::outboxSiap();
    DB::table('fms_outbox')->where('id', $baris->id)->update(['status_email' => FmsOutbox::EMAIL_DILEWATI]);
    config(['fms.email_enabled' => true]);
    FX::palsukan([FX::sukses()]);

    kirimJalankan();

    expect(kirimSegar($baris)->status_email)->toBe(FmsOutbox::EMAIL_DILEWATI);
});

it('uang tidak tersentuh: pengiriman tidak mengubah pesanan maupun buku pembayaran', function () {
    $baris = FX::outboxSiap('DP');
    $sebelum = [DB::table('pesan_programs')->where('id', $baris->pesan_program_id)->first(), DB::table('pembayaran_pesanan')->where('id', $baris->pembayaran_pesanan_id)->first()];
    FX::palsukan([FX::sukses()]);

    kirimJalankan();

    $sesudah = [DB::table('pesan_programs')->where('id', $baris->pesan_program_id)->first(), DB::table('pembayaran_pesanan')->where('id', $baris->pembayaran_pesanan_id)->first()];
    expect($sesudah)->toEqual($sebelum);
});

it('log dan riwayat tidak memuat rahasia, kunci, badan, nama, email, telepon, maupun pesan bebas FMS', function () {
    $sukses = FX::outboxSiap();
    $ditolak = FX::outboxSiap();
    $galat = FX::outboxSiap();
    DB::table('fms_outbox')->where('id', $ditolak->id)->update(['next_attempt_at' => now()->addMinute()]);
    DB::table('fms_outbox')->where('id', $galat->id)->update(['next_attempt_at' => now()->addMinute()]);
    $log = kirimLogUji();

    FX::palsukan([FX::sukses()]);
    kirimJalankan();
    $this->travelTo(now()->addMinutes(2));
    FX::palsukan([FX::galat(422, 'VALIDATION', 'PRICE_MISMATCH')]);
    DB::table('fms_outbox')->where('id', $galat->id)->update(['next_attempt_at' => now()->addYear()]);
    kirimJalankan();
    DB::table('fms_outbox')->where('id', $galat->id)->update(['next_attempt_at' => now()->subMinute()]);
    FX::palsukan([new ConnectionException('cURL error 28 untuk budi@example.com')]);
    kirimJalankan();

    $teks = kirimTeksLog($log).json_encode(FmsOutboxPercobaan::query()->get()->toArray());

    expect($teks)->not->toContain(FX::RAHASIA)->not->toContain(FX::KEY_ID)
        ->and($teks)->not->toContain('Budi Santoso')->not->toContain('budi@example.com')->not->toContain('081234567890')->not->toContain('PT Maju Jaya')
        ->and($teks)->not->toContain('Pesan bebas FMS')->not->toContain('cURL')
        ->and($teks)->not->toContain('registration')
        ->and($teks)->toContain($sukses->order_uuid)->toContain('req-sukses-1');
});

/** Pasang penangkap log Monolog dan kembalikan penanganya. */
function kirimLogUji(): TestHandler
{
    $handler = new TestHandler;
    Log::getLogger()->pushHandler($handler);

    return $handler;
}

function kirimTeksLog(TestHandler $handler): string
{
    return json_encode(array_map(fn ($r) => [$r->message, $r->context], $handler->getRecords())) ?: '';
}
