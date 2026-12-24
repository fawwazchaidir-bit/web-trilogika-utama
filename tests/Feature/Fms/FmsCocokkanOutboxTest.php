<?php

use App\Models\FmsOutbox;
use App\Models\PembayaranPesanan;
use App\Models\PesanProgram;
use App\Services\Fms\FmsBackoff;
use App\Services\Payment\MidtransPaymentService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Mockery\MockInterface;
use Tests\Support\FmsFixtures as FX;
use Tests\Support\PembayaranFixtures as F;

/**
 * fms:cocokkan-outbox (jaring pengaman hook): membuat baris outbox untuk pembayaran Midtrans yang terlewat (hook gagal,
 * migrasi belum jalan, jendela deploy), TANPA email otomatis untuk baris susulan dan tanpa menyentuh pembayaran sebelum
 * go-live. --dry-run tidak menulis apa pun; --sejak hanya mempersempit. Tidak ada jaringan nyata.
 */
beforeEach(function () {
    F::siapkanPeran();
    Cache::flush();
    config(['midtrans.server_key' => 'SB-Mid-server-TEST']);
    app()->instance(FmsBackoff::class, new FmsBackoff(fn () => 0.5));
    $this->travelTo(Carbon::parse('2026-12-08 10:00:00', 'Asia/Jakarta'));
});

/**
 * Pembayaran Midtrans yang tercatat SAAT FITUR MATI (hook tidak menulis outbox): meniru celah sebelum deploy atau hook gagal.
 *
 * @param  array<string, mixed>  $transaksi
 * @param  array<string, mixed>  $atribut
 */
function celahBayar(array $transaksi = [], array $atribut = [], string $jenis = 'FULL'): PembayaranPesanan
{
    config(['fms.enabled' => false]);
    $pesanan = F::pesanan($jenis, $atribut + ['admin_fee' => 4440, 'nama' => 'Budi Santoso', 'email' => 'budi@example.com', 'no_hp' => '081234567890', 'instansi' => 'PT Maju Jaya']);

    return FX::catat($pesanan, $transaksi);
}

/** Nyalakan FMS dan majukan jam supaya baris buku berumur lebih dari 5 menit. */
function celahNyalakan(int $menit = 10): void
{
    FX::aktifkan();
    test()->travelTo(now()->addMinutes($menit));
}

function celahCocokkan(array $opsi = []): int
{
    return Artisan::call('fms:cocokkan-outbox', $opsi);
}

it('membuat baris outbox untuk pembayaran yang terlewat; baris susulan PENDING dan TIDAK menerima email otomatis (DILEWATI)', function () {
    $buku = celahBayar(jenis: 'DP');
    celahNyalakan();
    expect(FmsOutbox::query()->count())->toBe(0);

    celahCocokkan();

    $baris = FmsOutbox::query()->sole();
    $payload = json_decode($baris->payload, true);

    expect($baris->pembayaran_pesanan_id)->toBe($buku->id)
        ->and($baris->status_sinkron)->toBe(FmsOutbox::PENDING)
        ->and($baris->event_id)->toBe('midtrans:'.$buku->midtrans_order_id)
        ->and($baris->idempotency_key)->toBe('wp:midtrans:'.$buku->midtrans_order_id)
        ->and($baris->status_email)->toBe(FmsOutbox::EMAIL_DILEWATI)
        ->and($baris->email_pesan_terakhir)->toContain('susulan')
        ->and($baris->next_attempt_at->equalTo(now()))->toBeTrue()
        ->and($payload['payment']['kind'])->toBe('dp')
        ->and($payload['payment']['midtrans']['transactionId'])->toBe($buku->midtrans_transaction_id);
});

it('baris susulan tetap dikirim ke FMS tetapi TIDAK PERNAH diemail, walau FMS_EMAIL_ENABLED menyala', function () {
    celahBayar();
    celahNyalakan();
    config(['fms.email_enabled' => true]);
    Mail::fake();
    Notification::fake();

    celahCocokkan();
    $rekam = FX::palsukan([FX::sukses()]);
    Artisan::call('fms:kirim-outbox');

    $baris = FmsOutbox::query()->sole();
    expect($rekam)->toHaveCount(1)
        ->and($baris->status_sinkron)->toBe(FmsOutbox::SENT)
        ->and($baris->status_email)->toBe(FmsOutbox::EMAIL_DILEWATI)
        ->and($baris->email_sent_at)->toBeNull();

    Mail::assertNothingSent();
    Mail::assertNothingQueued();
    Notification::assertNothingSent();
});

it('pembayaran SEBELUM go-live tidak pernah dibuatkan baris (tidak dikirim, tidak diemail)', function () {
    celahBayar(['settlement_time' => '2026-11-30 23:59:00']);
    $sesudah = celahBayar(['settlement_time' => '2026-12-01 00:00:00']);
    celahNyalakan();

    celahCocokkan();

    expect(FmsOutbox::query()->count())->toBe(1)
        ->and(FmsOutbox::query()->sole()->pembayaran_pesanan_id)->toBe($sesudah->id);
});

it('--sejak mempersempit jendela (tanggal WIB), tetapi tidak pernah lebih awal dari go-live', function () {
    $awal = celahBayar(['settlement_time' => '2026-12-02 10:00:00']);
    $tengah = celahBayar(['settlement_time' => '2026-12-05 10:00:00']);
    $praGoLive = celahBayar(['settlement_time' => '2026-11-20 10:00:00']);
    celahNyalakan();

    celahCocokkan(['--sejak' => '2026-12-04']);
    expect(FmsOutbox::query()->pluck('pembayaran_pesanan_id')->all())->toBe([$tengah->id]);

    celahCocokkan(['--sejak' => '2026-01-01']);
    $dibuat = FmsOutbox::query()->pluck('pembayaran_pesanan_id')->sort()->values()->all();
    expect($dibuat)->toBe(collect([$awal->id, $tengah->id])->sort()->values()->all())
        ->and($dibuat)->not->toContain($praGoLive->id);
});

it('--sejak yang bukan tanggal sah ditolak dan tidak menulis apa pun', function (string $nilai) {
    celahBayar();
    celahNyalakan();

    $this->artisan('fms:cocokkan-outbox', ['--sejak' => $nilai])->expectsOutputToContain('--sejak')->assertFailed();

    expect(FmsOutbox::query()->count())->toBe(0);
})->with(['kemarin', '2026-13-40', '08-12-2026', '2026-02-31']);

it('--dry-run mendaftar kandidat tanpa menulis, tanpa memanggil FMS, dan tanpa memanggil Midtrans', function () {
    $buku = celahBayar();
    celahNyalakan();
    $this->partialMock(MidtransPaymentService::class, fn (MockInterface $m) => $m->shouldNotReceive('fetchStatus'));
    Http::fake();

    $this->artisan('fms:cocokkan-outbox', ['--dry-run' => true])
        ->expectsOutputToContain((string) PesanProgram::query()->findOrFail($buku->pesan_program_id)->uuid)
        ->expectsOutputToContain('kandidat=1')
        ->assertSuccessful();

    expect(FmsOutbox::query()->count())->toBe(0);
    Http::assertNothingSent();
});

it('idempoten: dijalankan berulang (dan bersamaan dengan hook) tetap satu baris per pembayaran', function () {
    celahBayar();
    celahNyalakan();

    celahCocokkan();
    celahCocokkan();
    celahCocokkan();

    expect(FmsOutbox::query()->count())->toBe(1);
});

it('baris yang sudah dibuat hook tidak disentuh dan tidak ditandai susulan', function () {
    FX::outboxSiap();
    $awal = FmsOutbox::query()->sole();
    $this->travelTo(now()->addMinutes(10));

    celahCocokkan();

    $segar = FmsOutbox::query()->sole();
    expect($segar->id)->toBe($awal->id)->and($segar->status_email)->toBeNull()->and($segar->updated_at->equalTo($awal->updated_at))->toBeTrue();
});

it('baris buku yang di-void, bersumber manual, atau berumur kurang dari 5 menit tidak dicocokkan', function () {
    $void = celahBayar();
    F::layanan()->batalkan($void, 'Salah catat', F::superAdmin());

    $manual = F::pesanan('FULL', ['payment_type' => 'manual']);
    F::layanan()->catat($manual, F::data(['jenis' => 'penuh', 'nominal' => 1500000, 'dibayar_at' => '2026-12-08 09:00:00']), F::admin());

    $muda = celahBayar();
    celahNyalakan(1);

    // Baru satu menit berlalu: yang muda belum layak, yang void dan manual tidak pernah layak.
    celahCocokkan();
    expect(FmsOutbox::query()->count())->toBe(0);

    $this->travelTo(now()->addMinutes(10));
    celahCocokkan();

    expect(FmsOutbox::query()->pluck('pembayaran_pesanan_id')->all())->toBe([$muda->id]);
});

it('pesanan inputan admin tidak dilaporkan walau buku bersumber midtrans', function () {
    $admin = F::admin();
    celahBayar(atribut: ['dibuat_oleh' => $admin->id]);
    celahNyalakan();

    $this->artisan('fms:cocokkan-outbox')->expectsOutputToContain('dilewati=1')->assertSuccessful();

    expect(FmsOutbox::query()->count())->toBe(0);
});

it('buku lama tanpa id transaksi: id diambil dari Midtrans (hanya jalur susulan), payload memakainya', function () {
    $buku = celahBayar();
    DB::table('pembayaran_pesanan')->where('id', $buku->id)->update(['midtrans_transaction_id' => null, 'midtrans_transaction_status' => null]);
    celahNyalakan();
    $this->partialMock(MidtransPaymentService::class, function (MockInterface $mock) use ($buku) {
        $mock->shouldReceive('fetchStatus')->once()->with($buku->midtrans_order_id)
            ->andReturn((object) ['transaction_id' => 'trx-susulan-001', 'transaction_status' => 'capture', 'fraud_status' => 'accept', 'payment_type' => 'credit_card']);
    });

    celahCocokkan();

    $baris = FmsOutbox::query()->sole();
    $payload = json_decode($baris->payload, true);
    expect($baris->status_sinkron)->toBe(FmsOutbox::PENDING)
        ->and($payload['payment']['midtrans']['transactionId'])->toBe('trx-susulan-001')
        ->and($payload['payment']['midtrans']['transactionStatus'])->toBe('capture')
        ->and($payload['payment']['midtrans']['fraudStatus'])->toBe('accept');
});

it('id transaksi tidak dapat diambil dari Midtrans: baris NEEDS_ADMIN (DATA_TIDAK_LENGKAP), tidak dikirim dan tidak mengarang id', function () {
    $buku = celahBayar();
    DB::table('pembayaran_pesanan')->where('id', $buku->id)->update(['midtrans_transaction_id' => null]);
    celahNyalakan();
    $this->partialMock(MidtransPaymentService::class, fn (MockInterface $m) => $m->shouldReceive('fetchStatus')->once()->andThrow(new RuntimeException('Midtrans mati')));
    $rekam = FX::palsukan([FX::sukses()]);

    $this->artisan('fms:cocokkan-outbox')->expectsOutputToContain('perlu_admin=1')->assertSuccessful();
    Artisan::call('fms:kirim-outbox');

    $baris = FmsOutbox::query()->sole();
    expect($baris->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN)
        ->and($baris->alasan)->toBe('DATA_TIDAK_LENGKAP')
        ->and($baris->payload)->toBeNull()
        ->and($rekam)->toHaveCount(0);
});

it('hook yang gagal lalu pulih: pembayaran yang terlewat ditutup oleh pencocokan tanpa menahan uang', function () {
    FX::aktifkan();
    $pesanan = F::pesanan('FULL', ['admin_fee' => 4440, 'nama' => 'Budi Santoso', 'email' => 'budi@example.com']);
    // Tabel outbox "belum ada" saat pembayaran terjadi (migrasi belum jalan): hook menelan galat, uang tetap tercatat.
    Schema::drop('fms_outbox_percobaan');
    Schema::drop('fms_outbox');
    $buku = FX::catat($pesanan);

    expect($buku->nominal)->toBe(1500000);

    // Migrasi dijalankan belakangan (berkasnya idempoten): tabel dibuat ulang.
    (require base_path('database/migrations/2026_12_20_100100_create_fms_outbox_tables.php'))->up();
    $this->travelTo(now()->addMinutes(10));

    celahCocokkan();

    expect(FmsOutbox::query()->sole()->pembayaran_pesanan_id)->toBe($buku->id);
});

it('fitur mati: tidak membuat apa pun walau ada celah', function () {
    celahBayar();
    $this->travelTo(now()->addMinutes(10));

    $this->artisan('fms:cocokkan-outbox')->expectsOutputToContain('nonaktif')->assertSuccessful();

    expect(FmsOutbox::query()->count())->toBe(0);
});

it('--limit membatasi jumlah baris buku yang diperiksa per putaran', function () {
    celahBayar();
    celahBayar();
    celahBayar();
    celahNyalakan();

    celahCocokkan(['--limit' => 2]);
    expect(FmsOutbox::query()->count())->toBe(2);

    celahCocokkan(['--limit' => 2]);
    expect(FmsOutbox::query()->count())->toBe(3);
});

it('pencocokan tidak mengubah buku pembayaran maupun pesanan', function () {
    celahBayar();
    celahNyalakan();
    $sebelum = [DB::table('pesan_programs')->get()->toArray(), DB::table('pembayaran_pesanan')->get()->toArray()];

    celahCocokkan();

    expect([DB::table('pesan_programs')->get()->toArray(), DB::table('pembayaran_pesanan')->get()->toArray()])->toEqual($sebelum);
});
