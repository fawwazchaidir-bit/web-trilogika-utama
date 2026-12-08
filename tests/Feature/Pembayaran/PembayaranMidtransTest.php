<?php

use App\Models\PembayaranPesanan;
use App\Models\PromoCode;
use App\Models\User;
use App\Services\Payment\MidtransPaymentService;
use App\Support\DashboardMetrics;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\PembayaranFixtures as F;

/**
 * Integrasi Midtrans dengan Riwayat Pembayaran (spesifikasi 4.3; test 2, 3, 4).
 * API Midtrans selalu dipalsukan lewat fetchStatus; tidak ada jaringan nyata.
 */
const KUNCI_SERVER_MTB = 'SB-Mid-server-TEST';

beforeEach(function () {
    F::siapkanPeran();
    config(['midtrans.server_key' => KUNCI_SERVER_MTB]);
    $this->travelTo(Carbon::parse('2026-12-08 10:00:00', 'Asia/Jakarta'));
    Activity::query()->delete();
});

/** Palsukan jawaban API Midtrans (Transaction::status) untuk semua order. */
function mtbPalsukan(?array $transaksi): void
{
    test()->partialMock(MidtransPaymentService::class, function (MockInterface $mock) use ($transaksi) {
        $mock->shouldReceive('fetchStatus')->andReturn($transaksi === null ? null : (object) $transaksi);
    });
}

/** Transaksi settlement yang cocok dengan pesanan (gross = harga + biaya admin). */
function mtbSettlement($pesanan, array $ubah = []): array
{
    $gross = (int) round((float) $pesanan->harga + (float) $pesanan->admin_fee);

    return $ubah + [
        'order_id' => $pesanan->order_id,
        'transaction_status' => 'settlement',
        'fraud_status' => 'accept',
        'status_code' => '200',
        'gross_amount' => number_format($gross, 2, '.', ''),
        'payment_type' => 'qris',
        'settlement_time' => '2026-12-02 10:00:00',
    ];
}

function mtbWebhook($pesanan, array $transaksi): TestResponse
{
    $payload = $transaksi + ['order_id' => $pesanan->order_id];
    $payload['signature_key'] = hash('sha512', $payload['order_id'].$payload['status_code'].$payload['gross_amount'].KUNCI_SERVER_MTB);

    return test()->postJson(route('midtrans.notification'), $payload);
}

it('mencatat settlement DP sebagai satu baris dp bersumber midtrans (test 2)', function () {
    $pesanan = F::pesanan('DP', ['admin_fee' => 4440]);
    mtbPalsukan(mtbSettlement($pesanan));

    $hasil = app(MidtransPaymentService::class)->sync($pesanan);

    $baris = PembayaranPesanan::query()->where('pesan_program_id', $pesanan->id)->get();
    $segar = $pesanan->fresh();

    expect($hasil)->toBe(MidtransPaymentService::RESULT_PAID)
        ->and($baris)->toHaveCount(1)
        ->and($baris[0]->jenis)->toBe('dp')
        ->and($baris[0]->sumber)->toBe('midtrans')
        ->and($baris[0]->nominal)->toBe(500000)
        ->and($baris[0]->admin_fee)->toBe(4440)
        ->and($baris[0]->metode)->toBe('qris')
        ->and($baris[0]->midtrans_order_id)->toBe($pesanan->order_id)
        ->and($baris[0]->dicatat_oleh)->toBeNull()
        ->and($baris[0]->dibayar_at->format('Y-m-d H:i:s'))->toBe('2026-12-02 10:00:00')
        ->and($segar->total_dibayar)->toBe(500000)
        ->and($segar->status)->toBe('paid_dp')
        ->and($segar->paid_at)->toBe('2026-12-02 10:00:00')
        ->and($segar->lunas_at)->toBeNull()
        ->and($segar->midtrans_status)->toBe('settlement')
        ->and($segar->payment_type)->toBe('qris')
        ->and($segar->sisaTagihan())->toBe(1000000);

    expect(F::log('pembayaran_dicatat'))->toHaveCount(1);
});

it('mencatat settlement pesanan FULL sebagai satu baris penuh dan langsung lunas', function () {
    $pesanan = F::pesanan('FULL', ['admin_fee' => 4440]);
    mtbPalsukan(mtbSettlement($pesanan, ['payment_type' => 'bank_transfer']));

    app(MidtransPaymentService::class)->sync($pesanan);

    $baris = PembayaranPesanan::query()->where('pesan_program_id', $pesanan->id)->sole();
    $segar = $pesanan->fresh();

    expect($baris->jenis)->toBe('penuh')
        ->and($baris->nominal)->toBe(1500000)
        ->and($baris->metode)->toBe('bank_transfer')
        ->and($segar->status)->toBe('paid_full')
        ->and($segar->total_dibayar)->toBe(1500000)
        ->and($segar->lunas_at->format('Y-m-d H:i:s'))->toBe('2026-12-02 10:00:00')
        ->and($segar->paid_at)->toBe('2026-12-02 10:00:00');
});

it('tetap satu baris bila webhook datang dua kali lalu sinkron manual menyusul (test 3)', function () {
    $pesanan = F::pesanan('DP', ['admin_fee' => 4440]);
    $transaksi = mtbSettlement($pesanan);
    mtbPalsukan($transaksi);

    mtbWebhook($pesanan, $transaksi)->assertOk();
    mtbWebhook($pesanan, $transaksi)->assertOk();
    $sinkron = app(MidtransPaymentService::class)->sync($pesanan->fresh());

    $segar = $pesanan->fresh();
    expect(PembayaranPesanan::query()->where('pesan_program_id', $pesanan->id)->count())->toBe(1)
        ->and($sinkron)->toBe(MidtransPaymentService::RESULT_ALREADY_PAID)
        ->and($segar->total_dibayar)->toBe(500000)
        ->and($segar->status)->toBe('paid_dp')
        ->and(F::log('pembayaran_dicatat'))->toHaveCount(1);
});

it('tidak membuat baris kedua walau markPaid dipanggil langsung dua kali untuk transaksi yang sama (kunci unik)', function () {
    $pesanan = F::pesanan('FULL', ['admin_fee' => 0]);
    $transaksi = (object) mtbSettlement($pesanan);

    $pertama = F::layanan()->catatDariMidtrans($pesanan, $transaksi);
    $kedua = F::layanan()->catatDariMidtrans($pesanan->fresh(), $transaksi);

    expect($kedua->getKey())->toBe($pertama->getKey())
        ->and(PembayaranPesanan::query()->count())->toBe(1)
        ->and($pesanan->fresh()->total_dibayar)->toBe(1500000);
});

it('tidak membuat baris dan melaporkan amount_mismatch bila nominal Midtrans tidak cocok (test 4)', function () {
    $pesanan = F::pesanan('FULL', ['admin_fee' => 4440]);
    mtbPalsukan(mtbSettlement($pesanan, ['gross_amount' => '1000.00']));

    $hasil = app(MidtransPaymentService::class)->sync($pesanan);

    $segar = $pesanan->fresh();
    expect($hasil)->toBe(MidtransPaymentService::RESULT_AMOUNT_MISMATCH)
        ->and(PembayaranPesanan::query()->count())->toBe(0)
        ->and($segar->status)->toBe('process_full')
        ->and($segar->total_dibayar)->toBe(0)
        ->and($segar->paid_at)->toBeNull();
});

it('tetap memakai rumus pengecekan nominal lama: harga + biaya admin, bukan total_tagihan', function () {
    // DP: gross harus 500.000 + 4.440, bukan tagihan penuh 1.500.000
    $pesanan = F::pesanan('DP', ['admin_fee' => 4440]);
    mtbPalsukan(mtbSettlement($pesanan, ['gross_amount' => '1504440.00']));

    expect(app(MidtransPaymentService::class)->sync($pesanan))->toBe(MidtransPaymentService::RESULT_AMOUNT_MISMATCH)
        ->and(PembayaranPesanan::query()->count())->toBe(0);
});

it('tidak mencatat pembayaran untuk pesanan canceled yang ternyata dibayar, hasilnya needs_review', function () {
    $pesanan = F::pesanan('FULL', ['status' => 'canceled']);
    mtbPalsukan(mtbSettlement($pesanan));

    $hasil = app(MidtransPaymentService::class)->sync($pesanan);

    expect($hasil)->toBe(MidtransPaymentService::RESULT_NEEDS_REVIEW)
        ->and(PembayaranPesanan::query()->count())->toBe(0)
        ->and($pesanan->fresh()->status)->toBe('canceled');
});

it('tidak menghidupkan lagi pembayaran Midtrans yang sudah di-void super-admin, hasilnya needs_review', function () {
    $pesanan = F::pesanan('FULL');
    $transaksi = mtbSettlement($pesanan);
    mtbPalsukan($transaksi);
    app(MidtransPaymentService::class)->sync($pesanan);
    $baris = PembayaranPesanan::query()->sole();

    F::layanan()->batalkan($baris, 'Dana dikembalikan oleh Midtrans', F::superAdmin());
    expect($pesanan->fresh()->status)->toBe('process_full');

    $hasil = app(MidtransPaymentService::class)->sync($pesanan->fresh());

    expect($hasil)->toBe(MidtransPaymentService::RESULT_NEEDS_REVIEW)
        ->and(PembayaranPesanan::query()->count())->toBe(1)
        ->and($pesanan->fresh()->status)->toBe('process_full')
        ->and($pesanan->fresh()->total_dibayar)->toBe(0);
});

it('mencatat nominal 0 sebagai pesanan lunas tanpa baris (kasus lama: hanya biaya layanan yang dibayar)', function () {
    $pesanan = F::pesanan('FULL', ['harga' => 0, 'admin_fee' => 4440, 'total_tagihan' => 0]);
    mtbPalsukan(mtbSettlement($pesanan));

    $hasil = app(MidtransPaymentService::class)->sync($pesanan);

    $segar = $pesanan->fresh();
    expect($hasil)->toBe(MidtransPaymentService::RESULT_PAID)
        ->and(PembayaranPesanan::query()->count())->toBe(0)
        ->and($segar->status)->toBe('paid_full')
        ->and($segar->paid_at)->toBe('2026-12-02 10:00:00');
});

it('memakai transaction_time bila settlement_time kosong, dan sekarang bila keduanya kosong atau di masa depan', function () {
    $a = F::pesanan('FULL');
    mtbPalsukan(mtbSettlement($a, ['settlement_time' => null, 'transaction_time' => '2026-12-03 08:15:00']));
    app(MidtransPaymentService::class)->sync($a);

    $b = F::pesanan('FULL');
    mtbPalsukan(mtbSettlement($b, ['settlement_time' => null]));
    app(MidtransPaymentService::class)->sync($b);

    // jam server Midtrans bisa lebih cepat: tidak boleh melewati sekarang (basis kas tidak boleh bocor ke besok)
    $c = F::pesanan('FULL');
    mtbPalsukan(mtbSettlement($c, ['settlement_time' => '2026-12-09 10:00:00']));
    app(MidtransPaymentService::class)->sync($c);

    $tanggal = fn ($p) => PembayaranPesanan::query()->where('pesan_program_id', $p->id)->sole()->dibayar_at->format('Y-m-d H:i:s');
    expect($tanggal($a))->toBe('2026-12-03 08:15:00')
        ->and($tanggal($b))->toBe('2026-12-08 10:00:00')
        ->and($tanggal($c))->toBe('2026-12-08 10:00:00');
});

it('membaca waktu Midtrans sebagai Asia/Jakarta lalu menyimpannya dalam zona aplikasi', function () {
    config(['app.timezone' => 'UTC']);
    $pesanan = F::pesanan('FULL');
    mtbPalsukan(mtbSettlement($pesanan, ['settlement_time' => '2026-12-02 10:00:00']));

    app(MidtransPaymentService::class)->sync($pesanan);

    // 10:00 WIB = 03:00 UTC
    expect(PembayaranPesanan::query()->sole()->dibayar_at->format('Y-m-d H:i:s'))->toBe('2026-12-02 03:00:00');
});

it('mencatat metode sebenarnya dari Midtrans (bukan metode pilihan saat pendaftaran)', function (string $tipe) {
    $pesanan = F::pesanan('FULL', ['payment_method' => 'bank_transfer']);
    mtbPalsukan(mtbSettlement($pesanan, ['payment_type' => $tipe]));

    app(MidtransPaymentService::class)->sync($pesanan);

    expect(PembayaranPesanan::query()->sole()->metode)->toBe($tipe);
})->with(['qris', 'gopay', 'bank_transfer', 'echannel']);

it('menghitung kuota kode promo tepat sekali pada alur Midtrans (webhook ganda)', function () {
    $promo = PromoCode::create([
        'code' => 'MTB', 'name' => 'Uji', 'value' => 10, 'is_percentage' => true,
        'is_active' => true, 'max_usage' => null, 'used_count' => 0,
        'created_by' => User::factory()->create()->id,
    ]);
    $pesanan = F::pesanan('FULL', ['promo_code_id' => $promo->id]);
    $transaksi = mtbSettlement($pesanan);
    mtbPalsukan($transaksi);

    mtbWebhook($pesanan, $transaksi)->assertOk();
    mtbWebhook($pesanan, $transaksi)->assertOk();

    expect($promo->fresh()->used_count)->toBe(1)
        ->and($pesanan->fresh()->code_usage_counted_at)->not->toBeNull();
});

it('memigrasikan pesanan lama (total_tagihan NULL) dulu, lalu mencatat settlement Midtrans di atasnya', function () {
    $program = F::program(1500000, 500000);
    $lama = F::lama([
        'id_program' => $program->id, 'status' => 'process_dp', 'harga' => 500000, 'admin_fee' => 4440, 'paid_at' => null,
    ]);
    mtbPalsukan(mtbSettlement($lama));

    app(MidtransPaymentService::class)->sync($lama);

    $segar = $lama->fresh();
    expect($segar->total_tagihan)->toBe(1500000)
        ->and($segar->status)->toBe('paid_dp')
        ->and($segar->total_dibayar)->toBe(500000)
        ->and(PembayaranPesanan::query()->where('pesan_program_id', $lama->id)->count())->toBe(1);
});

it('mencatat pembayaran bila Tandai batal massal (#50) menemukan pesanan yang ternyata sudah dibayar', function () {
    $pelaku = F::superAdmin();
    $dibayar = F::pesanan('FULL', ['created_at' => now()->subDays(10), 'updated_at' => now()->subDays(10)]);
    mtbPalsukan(mtbSettlement($dibayar));

    DashboardMetrics::tandaiBatalMenggantung($pelaku);

    $segar = $dibayar->fresh();
    expect($segar->status)->toBe('paid_full')
        ->and($segar->total_dibayar)->toBe(1500000)
        ->and(PembayaranPesanan::query()->where('pesan_program_id', $dibayar->id)->where('sumber', 'midtrans')->count())->toBe(1);
});
