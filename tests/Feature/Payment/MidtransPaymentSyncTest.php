<?php

namespace Tests\Feature\Payment;

use App\Models\PesanProgram;
use App\Models\Program;
use App\Models\PromoCode;
use App\Models\ReferralCode;
use App\Models\User;
use App\Services\Payment\MidtransPaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;
use Tests\TestCase;

class MidtransPaymentSyncTest extends TestCase
{
    use RefreshDatabase;

    private const SERVER_KEY = 'SB-Mid-server-TEST';

    protected function setUp(): void
    {
        parent::setUp();
        config(['midtrans.server_key' => self::SERVER_KEY]);
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function makeOrder(array $attributes = []): PesanProgram
    {
        // Kolom sensitif (harga, biaya, promo/referral, status) bukan $fillable,
        // jadi fixture meniru pemanggil server dengan forceFill.
        $order = new PesanProgram([
            'id_program' => 1,
            'nama' => 'Peserta Uji',
            'email' => 'peserta@example.com',
            'no_hp' => '081234567890',
            'tempat_lahir' => 'Yogyakarta',
            'tgl_lahir' => '1995-01-01',
            'jenis_kelamin' => 'L',
            'alamat_ktp' => 'Jl. Uji',
            'alamat_domisili' => 'Jl. Uji',
            'pendidikan' => 'S1',
        ]);
        $order->forceFill(array_merge([
            'harga' => 1000000,
            'admin_fee' => 4440,
        ], $attributes))->save();

        // Meniru PageController::pesanProgramStore setelah Snap token dibuat
        $order->forceFill([
            'status' => $attributes['status'] ?? 'process_full',
            'order_id' => $order->uuid,
        ])->save();

        return $order->fresh();
    }

    /** Palsukan jawaban API Midtrans (Transaction::status). */
    private function fakeMidtrans(?array $transaction): void
    {
        $this->partialMock(MidtransPaymentService::class, function (MockInterface $mock) use ($transaction) {
            $mock->shouldReceive('fetchStatus')->andReturn($transaction === null ? null : (object) $transaction);
        });
    }

    private function settlement(PesanProgram $order, array $override = []): array
    {
        return array_merge([
            'order_id' => $order->order_id,
            'transaction_status' => 'settlement',
            'fraud_status' => 'accept',
            'status_code' => '200',
            'gross_amount' => '1004440.00',
            'settlement_time' => '2026-12-02 10:00:00',
        ], $override);
    }

    private function signedPayload(PesanProgram $order, array $override = []): array
    {
        $payload = $this->settlement($order, $override);
        $payload['signature_key'] = hash('sha512',
            $payload['order_id'].$payload['status_code'].$payload['gross_amount'].self::SERVER_KEY);

        return $payload;
    }

    private function admin(): User
    {
        return User::create([
            'name' => 'Admin Uji',
            'email' => 'admin'.uniqid().'@example.com',
            'password' => 'password-uji',
        ]);
    }

    private function promo(array $attributes = []): PromoCode
    {
        return PromoCode::create(array_merge([
            'code' => 'HEMAT50',
            'name' => 'Hemat',
            'value' => 50000,
            'is_percentage' => false,
            'is_active' => true,
            'max_usage' => null,
            'used_count' => 0,
            'created_by' => $this->admin()->id,
        ], $attributes));
    }

    // ------------------------------------------------------------------
    // C1: status pembayaran tidak lagi dipercaya dari browser
    // ------------------------------------------------------------------

    public function test_pay_success_tidak_menandai_lunas_jika_midtrans_belum_settlement(): void
    {
        $order = $this->makeOrder();
        $this->fakeMidtrans($this->settlement($order, ['transaction_status' => 'pending']));

        $this->postJson(route('pay.success', $order->uuid))
            ->assertOk()
            ->assertJson(['paid' => false, 'status' => 'process_full']);

        $this->assertSame('process_full', $order->fresh()->status);
        $this->assertSame('pending', $order->fresh()->midtrans_status);
    }

    public function test_pay_success_tidak_bisa_dipanggil_dengan_id_berurutan(): void
    {
        $order = $this->makeOrder();

        $this->postJson('/pay-success/'.$order->id)->assertNotFound();
    }

    public function test_pay_success_menandai_lunas_otomatis_jika_midtrans_settlement(): void
    {
        $order = $this->makeOrder();
        $this->fakeMidtrans($this->settlement($order));

        $this->postJson(route('pay.success', $order->uuid))
            ->assertOk()
            ->assertJson(['paid' => true, 'status' => 'paid_full']);

        $fresh = $order->fresh();
        $this->assertSame('paid_full', $fresh->status);
        $this->assertNotNull($fresh->paid_at);
    }

    public function test_dp_menjadi_paid_dp(): void
    {
        // Kontrak Riwayat Pembayaran: tagihan pesanan DP = harga program (bukan nominal DP), sehingga fixture butuh
        // program sungguhan. Tanpa itu total_tagihan jatuh ke nominal DP dan pesanan terbaca lunas.
        $program = Program::query()->create(['title' => 'Program DP', 'harga' => 1500000, 'harga_dp' => 500000, 'content' => 'x', 'status' => 'active']);
        $order = $this->makeOrder([
            'id_program' => $program->id,
            'status' => 'process_dp',
            'harga' => 500000,
            'admin_fee' => 4440,
            'total_tagihan' => 1500000,
        ]);
        $this->fakeMidtrans($this->settlement($order, ['gross_amount' => '504440.00']));

        app(MidtransPaymentService::class)->sync($order);

        $this->assertSame('paid_dp', $order->fresh()->status);
    }

    public function test_nominal_tidak_sesuai_tidak_ditandai_lunas(): void
    {
        $order = $this->makeOrder();
        $this->fakeMidtrans($this->settlement($order, ['gross_amount' => '1000.00']));

        $result = app(MidtransPaymentService::class)->sync($order);

        $this->assertSame(MidtransPaymentService::RESULT_AMOUNT_MISMATCH, $result);
        $this->assertSame('process_full', $order->fresh()->status);
    }

    public function test_transaksi_expire_menjadi_canceled(): void
    {
        $order = $this->makeOrder();
        $this->fakeMidtrans($this->settlement($order, ['transaction_status' => 'expire']));

        app(MidtransPaymentService::class)->sync($order);

        $this->assertSame('canceled', $order->fresh()->status);
    }

    public function test_transaksi_belum_ada_di_midtrans_tidak_mengubah_status(): void
    {
        $order = $this->makeOrder();
        $this->fakeMidtrans(null);

        $result = app(MidtransPaymentService::class)->sync($order);

        $this->assertSame(MidtransPaymentService::RESULT_NOT_FOUND, $result);
        $this->assertSame('process_full', $order->fresh()->status);
        $this->assertNotNull($order->fresh()->payment_synced_at);
    }

    // ------------------------------------------------------------------
    // Webhook Midtrans
    // ------------------------------------------------------------------

    public function test_webhook_dengan_signature_palsu_ditolak(): void
    {
        $order = $this->makeOrder();
        $payload = $this->signedPayload($order);
        $payload['signature_key'] = str_repeat('a', 128);

        $this->postJson(route('midtrans.notification'), $payload)->assertForbidden();

        $this->assertSame('process_full', $order->fresh()->status);
    }

    public function test_webhook_valid_menandai_lunas_berdasarkan_data_api_midtrans(): void
    {
        $order = $this->makeOrder();
        $this->fakeMidtrans($this->settlement($order));

        $this->postJson(route('midtrans.notification'), $this->signedPayload($order))
            ->assertOk()
            ->assertJson(['result' => 'paid']);

        $this->assertSame('paid_full', $order->fresh()->status);
    }

    public function test_webhook_tidak_percaya_isi_payload_jika_api_midtrans_berkata_lain(): void
    {
        $order = $this->makeOrder();
        // Payload bertanda tangan bilang settlement, tetapi API Midtrans bilang pending
        $this->fakeMidtrans($this->settlement($order, ['transaction_status' => 'pending']));

        $this->postJson(route('midtrans.notification'), $this->signedPayload($order))->assertOk();

        $this->assertSame('process_full', $order->fresh()->status);
    }

    public function test_command_sync_pending_memproses_pesanan_yang_tertinggal(): void
    {
        $order = $this->makeOrder();
        $this->fakeMidtrans($this->settlement($order));

        $this->artisan('payments:sync-pending')->assertSuccessful();

        $this->assertSame('paid_full', $order->fresh()->status);
    }

    // ------------------------------------------------------------------
    // C2: kuota kode promo dihitung saat lunas, bukan saat daftar
    // ------------------------------------------------------------------

    public function test_kuota_promo_tidak_berkurang_sebelum_bayar(): void
    {
        $promo = $this->promo();
        $this->makeOrder(['promo_code_id' => $promo->id]);

        $this->assertSame(0, $promo->fresh()->used_count);
    }

    public function test_kuota_promo_bertambah_sekali_saat_lunas_walau_sync_berulang(): void
    {
        $promo = $this->promo();
        $order = $this->makeOrder(['promo_code_id' => $promo->id]);
        $this->fakeMidtrans($this->settlement($order));

        $service = app(MidtransPaymentService::class);
        $service->sync($order);
        $service->sync($order);
        $this->postJson(route('pay.success', $order->uuid));

        $this->assertSame(1, $promo->fresh()->used_count);
    }

    public function test_kuota_referral_bertambah_saat_lunas(): void
    {
        $referral = ReferralCode::create([
            'code' => 'ALUMNI1',
            'type' => 'cashback',
            'name' => 'Alumni',
            'value' => 10,
            'is_percentage' => true,
            'is_active' => true,
            'used_count' => 0,
            'created_by' => $this->admin()->id,
        ]);
        $order = $this->makeOrder(['referral_code_id' => $referral->id]);
        $this->fakeMidtrans($this->settlement($order));

        app(MidtransPaymentService::class)->sync($order);

        $this->assertSame(1, $referral->fresh()->used_count);
    }

    public function test_kuota_promo_dihitung_saat_admin_ubah_status_manual(): void
    {
        $promo = $this->promo();
        $order = $this->makeOrder(['promo_code_id' => $promo->id]);

        $order->forceFill(['status' => 'paid_full'])->save();
        $order->forceFill(['status' => 'process_full'])->save();
        $order->forceFill(['status' => 'paid_full'])->save();

        $this->assertSame(1, $promo->fresh()->used_count);
    }

    public function test_pesanan_pending_mereservasi_kuota_dan_dilepas_saat_expire(): void
    {
        $promo = $this->promo(['max_usage' => 1]);
        $order = $this->makeOrder(['promo_code_id' => $promo->id]);

        // Slot terakhir sedang dipesan oleh pesanan yang belum dibayar
        $this->assertTrue($promo->fresh()->isUsageLimitReached());

        $this->fakeMidtrans($this->settlement($order, ['transaction_status' => 'expire']));
        app(MidtransPaymentService::class)->sync($order);

        // Pembayaran kadaluarsa: slot kembali tersedia, used_count tetap 0
        $this->assertFalse($promo->fresh()->isUsageLimitReached());
        $this->assertSame(0, $promo->fresh()->used_count);
    }

    public function test_reservasi_kadaluarsa_tidak_menahan_kuota(): void
    {
        config(['payment.promo_reservation_hours' => 24]);
        $promo = $this->promo(['max_usage' => 1]);
        $order = $this->makeOrder(['promo_code_id' => $promo->id]);
        PesanProgram::query()->whereKey($order->id)->update(['created_at' => now()->subHours(25)]);

        $this->assertFalse($promo->fresh()->isUsageLimitReached());
    }
}
