<?php

use App\Models\FmsOutbox;
use App\Models\FmsOutboxPercobaan;
use App\Services\Fms\FmsBackoff;
use App\Services\Fms\FmsPemeriksaStatus;
use App\Services\Fms\FmsSigner;
use App\Services\Fms\FmsSirkuit;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Support\FmsFixtures as FX;
use Tests\Support\PembayaranFixtures as F;

/**
 * fms:periksa-status: FMS tidak memanggil balik web, jadi baris NEEDS_ADMIN ditanyakan lewat GET status. Pembayaran yang
 * sudah tercatat di FMS (Finance menekan "Proses ulang") membuat baris otomatis SENT; selain itu tidak ada yang berubah.
 * Buku pembayaran web tidak pernah disentuh. Tidak ada jaringan nyata.
 */
beforeEach(function () {
    F::siapkanPeran();
    Cache::flush();
    config(['midtrans.server_key' => 'SB-Mid-server-TEST']);
    app()->instance(FmsBackoff::class, new FmsBackoff(fn () => 0.5));
    $this->travelTo(Carbon::parse('2026-12-08 10:00:00', 'Asia/Jakarta'));
});

function statusPeriksa(array $opsi = []): int
{
    return Artisan::call('fms:periksa-status', $opsi);
}

function statusSegar(FmsOutbox $baris): FmsOutbox
{
    return FmsOutbox::query()->findOrFail($baris->id);
}

/** Baris yang dikirim lalu ditolak FMS (NEEDS_ADMIN dengan payload dan status HTTP terakhir), lewat jalur kirim yang nyata. */
function statusPerluAdmin(string $reason = 'ACCOUNT_NOT_CONFIGURED', array $atribut = []): FmsOutbox
{
    $baris = FX::outboxSiap('FULL', $atribut);
    FX::palsukan([FX::galat(409, 'CONFLICT', $reason)]);
    Artisan::call('fms:kirim-outbox');

    return statusSegar($baris);
}

/** Balasan GET status (kontrak §5.2). */
function statusBalasan(FmsOutbox $baris, array $pembayaran = [], array $invoice = [], int $status = 200): array
{
    return [$status, ['data' => [
        'invoice' => $invoice + FX::sukses()[1]['data']['invoice'],
        'payments' => $pembayaran,
        'lastChangedAt' => '2026-12-08T03:00:00.000Z',
    ]], ['X-Request-Id' => 'req-status-1']];
}

function statusPembayaran(string $externalId, bool $reversed = false): array
{
    return ['id' => 'a1b2c3d4-0000-4000-8000-000000000009', 'externalId' => $externalId, 'amount' => 1500000, 'paymentDate' => '2026-12-08', 'paidAt' => '2026-12-08T09:30:00+07:00', 'reversed' => $reversed, 'refunded' => 0];
}

it('Finance sudah Proses ulang: payments[] memuat externalId -> baris otomatis SENT dengan data invoice dari FMS', function () {
    $baris = statusPerluAdmin();
    $rekam = FX::palsukan([statusBalasan($baris, [statusPembayaran($baris->event_id)], ['number' => '00460', 'documentType' => 'KWITANSI', 'paymentStatus' => 'PAID'])]);

    statusPeriksa();

    $segar = statusSegar($baris);
    expect($rekam)->toHaveCount(1)
        ->and($segar->status_sinkron)->toBe(FmsOutbox::SENT)
        ->and($segar->fms_invoice_number)->toBe('00460')
        ->and($segar->fms_document_type)->toBe('KWITANSI')
        ->and($segar->fms_payment_status)->toBe('PAID')
        ->and($segar->fms_request_id)->toBe('req-status-1')
        ->and($segar->alasan)->toBeNull()
        ->and($segar->pesan_terakhir)->toBeNull()
        ->and($segar->sent_at->equalTo(now()))->toBeTrue()
        ->and($segar->next_attempt_at)->toBeNull();
});

it('permintaan GET: metode, path memuat orderId, tanpa Idempotency-Key, badan kosong, tanda tangan sah', function () {
    $baris = statusPerluAdmin();
    $rekam = FX::palsukan([statusBalasan($baris)]);

    statusPeriksa();

    /** @var Request $r */
    $r = $rekam[0];
    $hitung = FmsSigner::tandaTangan(FX::RAHASIA, 'GET', '/api/integration/v1/participant-payments/'.$baris->order_uuid, '', $r->header('X-FMS-Timestamp')[0], $r->header('X-FMS-Nonce')[0], '');

    expect($r->method())->toBe('GET')
        ->and($r->url())->toBe('https://keuangan.example.id/api/integration/v1/participant-payments/'.$baris->order_uuid)
        ->and($r->header('Idempotency-Key'))->toBe([])
        ->and($r->body())->toBe('')
        ->and($r->header('X-FMS-Signature'))->toBe([$hitung]);
});

it('status email PENDING setelah ditemukan hanya bila email menyala (sama dengan jalur kirim)', function (bool $emailAktif, ?string $diharapkan) {
    $baris = statusPerluAdmin();
    config(['fms.email_enabled' => $emailAktif]);
    FX::palsukan([statusBalasan($baris, [statusPembayaran($baris->event_id)])]);

    statusPeriksa();

    expect(statusSegar($baris)->status_email)->toBe($diharapkan);
})->with([[true, FmsOutbox::PENDING], [false, null]]);

it('pembayaran belum ada di FMS (payments kosong atau externalId lain): tetap NEEDS_ADMIN, riwayat STATUS tercatat, diperiksa lagi 25 menit kemudian', function (array $pembayaran) {
    $baris = statusPerluAdmin();
    $rekam = FX::palsukan([statusBalasan($baris, $pembayaran)]);

    statusPeriksa();
    $segar = statusSegar($baris);
    $riwayat = FmsOutboxPercobaan::query()->where('tipe', 'STATUS')->sole();

    expect($segar->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN)
        ->and($segar->alasan)->toBe('ACCOUNT_NOT_CONFIGURED')
        ->and($segar->next_attempt_at->equalTo(now()->addMinutes(25)))->toBeTrue()
        ->and($riwayat->http_status)->toBe(200)
        ->and($riwayat->ringkasan)->toContain('pembayaran belum ada di FMS');

    // Belum jatuh tempo: tidak ditanya lagi pada putaran berikut; sesudah 25 menit ditanya lagi.
    statusPeriksa();
    expect($rekam)->toHaveCount(1);

    $this->travelTo(now()->addMinutes(26));
    statusPeriksa();
    expect($rekam)->toHaveCount(2);
})->with([
    'payments kosong' => [[]],
    'pembayaran manual Finance (externalId null)' => [[['id' => 'x', 'externalId' => null, 'amount' => 1500000, 'paidAt' => null, 'reversed' => false, 'refunded' => 0]]],
    'externalId pesanan lain' => [[['id' => 'x', 'externalId' => 'midtrans:lain', 'amount' => 1, 'paidAt' => null, 'reversed' => false, 'refunded' => 0]]],
]);

it('pembayaran yang sudah dibalikkan (reversed) di FMS TIDAK dianggap tercatat', function () {
    $baris = statusPerluAdmin();
    FX::palsukan([statusBalasan($baris, [statusPembayaran($baris->event_id, reversed: true)])]);

    statusPeriksa();

    expect(statusSegar($baris)->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN);
});

it('404 INVOICE_NOT_FOUND adalah keadaan normal: tidak membuka sirkuit, baris tetap, diperiksa lagi nanti', function () {
    $baris = statusPerluAdmin();
    FX::palsukan([FX::galat(404, 'NOT_FOUND', 'INVOICE_NOT_FOUND')]);

    statusPeriksa();

    expect(statusSegar($baris)->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN)
        ->and((new FmsSirkuit)->terbuka())->toBeFalse()
        ->and(statusSegar($baris)->next_attempt_at->equalTo(now()->addMinutes(25)))->toBeTrue();
});

it('invoice selesai oleh nota kredit tanpa memuat pembayaran ini: BUKAN SENT, tercatat di riwayat (pakai payable/settledByCreditNote)', function () {
    $baris = statusPerluAdmin('SETTLED_BY_CREDIT_NOTE');
    FX::palsukan([statusBalasan($baris, [], ['status' => 'ISSUED', 'paymentStatus' => 'UNPAID', 'balance' => 1500000, 'credited' => 1500000, 'payable' => 0, 'settledByCreditNote' => true])]);

    statusPeriksa();

    $riwayat = FmsOutboxPercobaan::query()->where('tipe', 'STATUS')->sole();
    expect(statusSegar($baris)->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN)
        ->and($riwayat->ringkasan)->toContain('selesai=ya')->toContain('nota_kredit_melunasi=ya')->toContain('payable=0');
});

it('"selesai" dihitung dari payable dan settledByCreditNote, bukan balance atau paymentStatus', function (array $invoice, bool $diharapkan) {
    expect(app(FmsPemeriksaStatus::class)->invoiceSelesai($invoice))->toBe($diharapkan);
})->with([
    'nota kredit melunasi' => [['status' => 'ISSUED', 'settledByCreditNote' => true, 'payable' => 0, 'balance' => 900, 'paymentStatus' => 'UNPAID'], true],
    'payable nol pada invoice terbit' => [['status' => 'ISSUED', 'settledByCreditNote' => false, 'payable' => 0, 'balance' => 900, 'paymentStatus' => 'UNPAID'], true],
    'masih ada sisa yang dapat dibayar' => [['status' => 'ISSUED', 'settledByCreditNote' => false, 'payable' => 500, 'balance' => 0, 'paymentStatus' => 'PAID'], false],
    'balance nol tetapi payable tidak diketahui' => [['status' => 'ISSUED', 'balance' => 0, 'paymentStatus' => 'PAID'], false],
    'invoice dibatalkan bukan "selesai" menurut payable' => [['status' => 'CANCELLED', 'payable' => 0, 'settledByCreditNote' => false], false],
]);

it('hanya baris NEEDS_ADMIN yang pernah dikirim dan berpayload yang ditanya; yang lain tidak memicu HTTP', function () {
    $sent = FX::outboxSiap();
    $pending = FX::outboxSiap();
    $emailSalah = FX::outboxSiap('FULL', ['email' => 'bukan-email']);
    DB::table('fms_outbox')->where('id', $sent->id)->update(['status_sinkron' => FmsOutbox::SENT]);
    $rekam = FX::palsukan([statusBalasan($sent)]);

    statusPeriksa();

    expect($rekam)->toHaveCount(0)
        ->and(statusSegar($emailSalah)->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN)
        ->and(statusSegar($pending)->status_sinkron)->toBe(FmsOutbox::PENDING);
});

it('401 membuka sirkuit bersama pengirim dan menghentikan pemeriksaan; selama terbuka tidak ada HTTP', function () {
    $a = statusPerluAdmin();
    $b = statusPerluAdmin();
    $rekam = FX::palsukan([FX::galat(401, 'AUTH_FAILED')]);

    statusPeriksa();

    expect($rekam)->toHaveCount(1)->and((new FmsSirkuit)->terbuka())->toBeTrue()->and((new FmsSirkuit)->sebab())->toBe('AUTH_FAILED');

    statusPeriksa();
    expect($rekam)->toHaveCount(1);

    // Pengirim juga berhenti selama sirkuit terbuka (satu sakelar untuk semua panggilan ke FMS).
    DB::table('fms_outbox')->where('id', $a->id)->update(['status_sinkron' => FmsOutbox::PENDING, 'next_attempt_at' => now()]);
    Artisan::call('fms:kirim-outbox');
    expect($rekam)->toHaveCount(1);
});

it('tiga kegagalan koneksi beruntun saat memeriksa membuka sirkuit', function () {
    statusPerluAdmin();
    statusPerluAdmin();
    statusPerluAdmin();
    statusPerluAdmin();
    $rekam = FX::palsukan([new ConnectionException('timeout')]);

    statusPeriksa();

    expect($rekam)->toHaveCount(3)->and((new FmsSirkuit)->sebab())->toBe('KONEKSI_GAGAL_BERUNTUN');
});

it('jadwal pemeriksaan melambat untuk baris yang lama dibiarkan (3 jam setelah 2 hari, 12 jam setelah 14 hari)', function (int $umurHari, int $menit) {
    $baris = statusPerluAdmin();
    DB::table('fms_outbox')->where('id', $baris->id)->update(['created_at' => now()->subDays($umurHari)]);
    FX::palsukan([statusBalasan($baris)]);

    statusPeriksa();

    expect(statusSegar($baris)->next_attempt_at->equalTo(now()->addMinutes($menit)))->toBeTrue();
})->with([[0, 25], [1, 25], [3, 180], [13, 180], [20, 720]]);

it('--limit membatasi jumlah pemeriksaan per putaran', function () {
    statusPerluAdmin();
    statusPerluAdmin();
    statusPerluAdmin();
    $rekam = FX::palsukan([statusBalasan(statusPerluAdmin())]);

    statusPeriksa(['--limit' => 2]);

    expect($rekam)->toHaveCount(2);
});

it('TIDAK PERNAH mengubah buku pembayaran atau pesanan web, juga saat pembayaran ditemukan', function () {
    $baris = statusPerluAdmin();
    $sebelum = [DB::table('pesan_programs')->where('id', $baris->pesan_program_id)->first(), DB::table('pembayaran_pesanan')->get()->toArray()];
    FX::palsukan([statusBalasan($baris, [statusPembayaran($baris->event_id)])]);

    statusPeriksa();

    $sesudah = [DB::table('pesan_programs')->where('id', $baris->pesan_program_id)->first(), DB::table('pembayaran_pesanan')->get()->toArray()];
    expect(statusSegar($baris)->status_sinkron)->toBe(FmsOutbox::SENT)->and($sesudah)->toEqual($sebelum);
});

it('fitur mati: tidak ada HTTP dan tidak ada perubahan', function () {
    $baris = statusPerluAdmin();
    config(['fms.enabled' => false]);
    $rekam = FX::palsukan([statusBalasan($baris, [statusPembayaran($baris->event_id)])]);

    $this->artisan('fms:periksa-status')->expectsOutputToContain('nonaktif')->assertSuccessful();

    expect($rekam)->toHaveCount(0)->and(statusSegar($baris)->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN);
});

it('riwayat dan log pemeriksaan tidak memuat data pribadi maupun rahasia', function () {
    $baris = statusPerluAdmin();
    FX::palsukan([statusBalasan($baris, [statusPembayaran($baris->event_id)])]);

    statusPeriksa();

    $teks = json_encode(FmsOutboxPercobaan::query()->where('tipe', 'STATUS')->get()->toArray());
    expect($teks)->not->toContain('budi@example.com')->not->toContain('Budi Santoso')->not->toContain(FX::RAHASIA);
});
