<?php

namespace Tests\Feature\Checkout;

use App\Models\PesanProgram;
use App\Models\Program;
use App\Models\ProgramSchedule;
use App\Models\PromoCode;
use App\Models\User;
use App\Services\Payment\MidtransPaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Validator as BaseValidator;
use Midtrans\Config as MidtransConfig;
use Midtrans\MT_Tests;
use Mockery\MockInterface;
use Tests\TestCase;

require_once __DIR__.'/../../Support/MT_Tests.php';

/**
 * Keputusan manajemen: pesanan dengan total bayar Rp0 (promo 100%, promo nominal >= harga,
 * atau program gratis) langsung lunas tanpa Midtrans (payment_type = 'free').
 */
class FreeRegistrationTest extends TestCase
{
    use RefreshDatabase;

    private const SERVER_KEY = 'SB-Mid-server-TEST';

    protected function setUp(): void
    {
        parent::setUp();
        config(['tracking.meta_pixel.enabled' => false]); // kontrak: meta = null saat pixel mati, tak bergantung env shell
        config(['midtrans.server_key' => self::SERVER_KEY]);
        MidtransConfig::$serverKey = self::SERVER_KEY;

        // Rule email:rfc,dns butuh jaringan; di test cukup cek format RFC.
        Validator::resolver(fn ($translator, $data, $rules, $messages, $attributes) => new class($translator, $data, $rules, $messages, $attributes) extends BaseValidator
        {
            public function validateEmail($attribute, $value, $parameters)
            {
                return parent::validateEmail($attribute, $value, ['rfc']);
            }
        });

        // Snap diganti stub; bila ada yang memanggilnya, lastHttpRequest terisi.
        MT_Tests::reset();
        MT_Tests::$stubHttp = true;
        MT_Tests::$stubHttpStatus = 201;
        MT_Tests::$stubHttpResponse = json_encode(['token' => 'snap-token-uji', 'redirect_url' => 'https://example.test/pay']);
    }

    protected function tearDown(): void
    {
        MT_Tests::reset();
        parent::tearDown();
    }

    private function program(array $atribut = []): array
    {
        $program = Program::create(array_merge([
            'title' => 'Program Uji', 'slug' => 'program-uji', 'link' => 'program-uji',
            'harga' => 1000000, 'harga_dp' => 300000, 'content' => 'c',
            'image' => 'i.jpg', 'rundown' => 'r.jpg', 'status' => 'active',
        ], $atribut));
        $schedule = ProgramSchedule::create([
            'program_id' => $program->id,
            'start_time' => '2027-03-15 08:00:00',
            'end_time' => '2027-03-16 16:00:00',
            'quota' => 10, 'status' => 'open',
        ]);

        return [$program, $schedule];
    }

    private function payload(Program $program, ProgramSchedule $schedule, array $extra = []): array
    {
        return array_merge([
            'nama' => 'Peserta Uji', 'email' => 'peserta@gmail.com', 'no_hp' => '081234567890',
            'tempat_lahir' => 'Yogyakarta', 'tgl_lahir' => '1995-01-01', 'jenis_kelamin' => 'L',
            'profesi' => 'Guru', 'instansi' => 'SMA 1', 'alamat_ktp' => 'Jl. Uji KTP', 'alamat_domisili' => 'Jl. Uji',
            'pendidikan' => 'S1', 'nama_sekolah' => 'UGM',
            'id_program' => $program->id, 'program_schedule_id' => $schedule->id,
            'harga' => 'FULL', 'payment_method' => 'bank_transfer',
        ], $extra);
    }

    private function promo(array $atribut = []): PromoCode
    {
        return PromoCode::create(array_merge([
            'code' => 'GRATIS', 'name' => 'Gratis', 'value' => 100, 'is_percentage' => true,
            'is_active' => true, 'max_usage' => null, 'used_count' => 0,
            'created_by' => User::factory()->create()->id,
        ], $atribut));
    }

    private function kirimKode(PromoCode $promo, array $extra = []): array
    {
        return ['promo_code' => $promo->code, 'promo_code_id' => $promo->id] + $extra;
    }

    private function assertLunasGratis(PesanProgram $order): void
    {
        $this->assertSame('paid_full', $order->status);
        $this->assertSame('free', $order->payment_type);
        $this->assertSame('free', $order->midtrans_status);
        $this->assertEquals(0, $order->admin_fee);
        $this->assertEquals(0, $order->harga);
        $this->assertNotNull($order->paid_at);
        $this->assertNull($order->snap_token);
        $this->assertSame($order->uuid, $order->order_id);
        $this->assertNull(MT_Tests::$lastHttpRequest, 'Snap tidak boleh dipanggil untuk pesanan gratis');
    }

    // ---- pesanan gratis langsung lunas ---------------------------------------

    public function test_promo_100_persen_dengan_qris_langsung_lunas_tanpa_snap(): void
    {
        [$program, $schedule] = $this->program();
        $promo = $this->promo();

        $res = $this->postJson(route('pesan.program.store'), $this->payload($program, $schedule, $this->kirimKode($promo, ['payment_method' => 'qris'])));

        $order = PesanProgram::firstOrFail();
        $res->assertOk()->assertExactJson([
            'success' => true,
            'free' => true,
            'redirect_url' => route('pay.program', $order->uuid),
            'meta' => null, // pixel Meta mati di test (META_PIXEL_ENABLED=false)
        ]);
        $this->assertLunasGratis($order);
        $this->assertEquals(1000000, $order->discount_amount);
        $this->assertSame($promo->id, $order->promo_code_id);
    }

    public function test_promo_100_persen_dengan_transfer_bank_langsung_lunas_tanpa_biaya_layanan(): void
    {
        [$program, $schedule] = $this->program();
        $promo = $this->promo();

        $this->postJson(route('pesan.program.store'), $this->payload($program, $schedule, $this->kirimKode($promo)))
            ->assertOk()->assertJson(['success' => true, 'free' => true]);

        $this->assertLunasGratis(PesanProgram::firstOrFail());
    }

    public function test_promo_nominal_melebihi_harga_total_nol_lunas(): void
    {
        [$program, $schedule] = $this->program();
        $promo = $this->promo(['value' => 2000000, 'is_percentage' => false]);

        $this->postJson(route('pesan.program.store'), $this->payload($program, $schedule, $this->kirimKode($promo, ['payment_method' => 'qris'])))
            ->assertOk()->assertJson(['free' => true]);

        $order = PesanProgram::firstOrFail();
        $this->assertLunasGratis($order);
        $this->assertEquals(1000000, $order->discount_amount);
    }

    public function test_program_gratis_tanpa_kode_langsung_lunas(): void
    {
        [$program, $schedule] = $this->program(['harga' => 0, 'harga_dp' => 0]);

        $this->postJson(route('pesan.program.store'), $this->payload($program, $schedule))
            ->assertOk()->assertJson(['success' => true, 'free' => true]);

        $order = PesanProgram::firstOrFail();
        $this->assertLunasGratis($order);
        $this->assertNull($order->promo_code_id);
    }

    public function test_program_tanpa_harga_null_ditolak_dan_tidak_pernah_lunas_gratis(): void
    {
        [$program, $schedule] = $this->program(['harga' => null]);

        $res = $this->postJson(route('pesan.program.store'), $this->payload($program, $schedule, ['payment_method' => 'qris']));

        $res->assertStatus(422)->assertJsonValidationErrors(['harga']);
        $this->assertSame(0, PesanProgram::count());
        $this->assertNull(MT_Tests::$lastHttpRequest, 'Snap tidak boleh dipanggil');
    }

    public function test_program_harga_null_dengan_promo_100_persen_tidak_jadi_gratis(): void
    {
        [$program, $schedule] = $this->program(['harga' => null]);
        $promo = $this->promo();

        $this->postJson(route('pesan.program.store'), $this->payload($program, $schedule, $this->kirimKode($promo)))
            ->assertStatus(422)->assertJsonValidationErrors(['harga']);

        $this->assertSame(0, PesanProgram::count());
        $this->assertNull(MT_Tests::$lastHttpRequest, 'Snap tidak boleh dipanggil');
    }

    public function test_tanpa_ajax_redirect_ke_halaman_yang_sama_dengan_status_sukses(): void
    {
        [$program, $schedule] = $this->program();
        $promo = $this->promo();

        $res = $this->post(route('pesan.program.store'), $this->payload($program, $schedule, $this->kirimKode($promo)));

        $order = PesanProgram::firstOrFail();
        $res->assertRedirect(route('pay.program', $order->uuid))->assertSessionHas('status', 'success');
        $this->assertLunasGratis($order);
    }

    public function test_pesanan_berbayar_tetap_memakai_snap(): void
    {
        [$program, $schedule] = $this->program();
        $promo = $this->promo(['value' => 10]);

        $this->postJson(route('pesan.program.store'), $this->payload($program, $schedule, $this->kirimKode($promo)))
            ->assertOk()->assertJson(['success' => true, 'snap_token' => 'snap-token-uji'])
            ->assertJsonMissing(['free' => true]);

        $order = PesanProgram::firstOrFail();
        $this->assertSame('process_full', $order->status);
        $this->assertNull($order->payment_type);
        $this->assertNotNull(MT_Tests::$lastHttpRequest);
    }

    public function test_promo_diabaikan_pada_dp_sehingga_tidak_pernah_gratis(): void
    {
        [$program, $schedule] = $this->program();
        $promo = $this->promo();

        $this->postJson(route('pesan.program.store'), $this->payload($program, $schedule, $this->kirimKode($promo, ['harga' => 'DP'])))
            ->assertOk()->assertJson(['snap_token' => 'snap-token-uji']);

        $order = PesanProgram::firstOrFail();
        $this->assertSame('process_dp', $order->status);
        $this->assertNull($order->promo_code_id);
        $this->assertEquals(300000, $order->harga);
    }

    // ---- kuota dan validasi kode tetap berlaku --------------------------------

    public function test_kuota_promo_bertambah_tepat_satu_kali(): void
    {
        [$program, $schedule] = $this->program();
        $promo = $this->promo(['max_usage' => 5]);

        $this->postJson(route('pesan.program.store'), $this->payload($program, $schedule, $this->kirimKode($promo)))->assertOk();

        $order = PesanProgram::firstOrFail();
        $this->assertSame(1, (int) $promo->fresh()->used_count);
        $this->assertNotNull($order->code_usage_counted_at);

        // Simpan ulang (mis. admin mengubah data) tidak menghitung lagi
        $order->forceFill(['status' => 'paid_full'])->save();
        $order->fresh()->forceFill(['nama' => 'Ganti'])->save();
        $this->assertSame(1, (int) $promo->fresh()->used_count);
    }

    public function test_kuota_penuh_menolak_pesanan_gratis(): void
    {
        [$program, $schedule] = $this->program();
        $promo = $this->promo(['max_usage' => 1, 'used_count' => 1]);

        $this->postJson(route('pesan.program.store'), $this->payload($program, $schedule, $this->kirimKode($promo)))
            ->assertStatus(422)->assertJsonValidationErrors('promo_code');

        $this->assertSame(0, PesanProgram::count());
        $this->assertSame(1, (int) $promo->fresh()->used_count);
    }

    public function test_kuota_terakhir_hanya_untuk_satu_pendaftar_gratis(): void
    {
        [$program, $schedule] = $this->program();
        $promo = $this->promo(['max_usage' => 1]);
        $data = $this->payload($program, $schedule, $this->kirimKode($promo));

        $this->postJson(route('pesan.program.store'), $data)->assertOk()->assertJson(['free' => true]);
        $this->postJson(route('pesan.program.store'), $data)->assertStatus(422)->assertJsonValidationErrors('promo_code');

        $this->assertSame(1, PesanProgram::count());
        $this->assertSame(1, (int) $promo->fresh()->used_count);
    }

    public function test_kode_tidak_valid_tidak_membuat_pesanan_gratis(): void
    {
        [$program, $schedule] = $this->program();
        $promo = $this->promo();

        $this->postJson(route('pesan.program.store'), $this->payload($program, $schedule, [
            'promo_code' => 'SALAHKODE', 'promo_code_id' => $promo->id,
        ]))->assertStatus(422)->assertJsonValidationErrors('promo_code');

        $this->assertSame(0, PesanProgram::count());
    }

    public function test_kode_kedaluwarsa_tidak_membuat_pesanan_gratis(): void
    {
        [$program, $schedule] = $this->program();
        $promo = $this->promo(['expired_at' => now()->subDay()]);

        $this->postJson(route('pesan.program.store'), $this->payload($program, $schedule, $this->kirimKode($promo)))
            ->assertStatus(422);

        $this->assertSame(0, PesanProgram::count());
    }

    // ---- sinkronisasi Midtrans tidak menyentuh pesanan gratis ------------------

    private function buatPesananGratis(): PesanProgram
    {
        [$program, $schedule] = $this->program();
        $promo = $this->promo();
        $this->postJson(route('pesan.program.store'), $this->payload($program, $schedule, $this->kirimKode($promo)))->assertOk();

        return PesanProgram::firstOrFail();
    }

    private function tidakBolehTanyaMidtrans(): void
    {
        $this->partialMock(MidtransPaymentService::class, function (MockInterface $mock) {
            $mock->shouldNotReceive('fetchStatus');
        });
    }

    public function test_pesanan_gratis_tidak_ikut_payments_sync_pending(): void
    {
        $order = $this->buatPesananGratis();
        // Pertahanan berlapis: walau status terubah kembali ke menunggu (mis. salah klik admin),
        // pesanan gratis tetap tidak dicek ke Midtrans.
        $order->forceFill(['status' => 'process_full'])->save();
        $this->tidakBolehTanyaMidtrans();

        $this->artisan('payments:sync-pending')->expectsOutputToContain('Dicek: 0 pesanan')->assertSuccessful();

        $fresh = $order->fresh();
        $this->assertSame('process_full', $fresh->status);
        $this->assertNull($fresh->payment_synced_at);
        $this->assertSame('free', $fresh->payment_type);
    }

    public function test_webhook_midtrans_tidak_memproses_pesanan_gratis(): void
    {
        $order = $this->buatPesananGratis();
        $this->tidakBolehTanyaMidtrans();

        $payload = ['order_id' => $order->order_id, 'status_code' => '200', 'gross_amount' => '0.00', 'transaction_status' => 'expire'];
        $payload['signature_key'] = hash('sha512', $payload['order_id'].$payload['status_code'].$payload['gross_amount'].self::SERVER_KEY);

        $this->postJson(route('midtrans.notification'), $payload)
            ->assertOk()->assertJson(['result' => MidtransPaymentService::RESULT_FREE]);

        $fresh = $order->fresh();
        $this->assertSame('paid_full', $fresh->status);
        $this->assertSame('free', $fresh->payment_type);
        $this->assertSame('free', $fresh->midtrans_status);
    }

    public function test_callback_pay_success_tidak_menyentuh_pesanan_gratis(): void
    {
        $order = $this->buatPesananGratis();
        $this->tidakBolehTanyaMidtrans();

        $this->postJson(route('pay.success', $order->uuid))
            ->assertOk()->assertJson(['status' => 'paid_full', 'paid' => true]);

        $this->assertSame('free', $order->fresh()->payment_type);
    }

    public function test_halaman_pembayaran_pesanan_gratis_tanpa_tombol_bayar(): void
    {
        $order = $this->buatPesananGratis();

        $this->get(route('pay.program', $order->uuid))
            ->assertOk()
            ->assertSee('Pendaftaran berhasil')
            ->assertDontSee('Bayar sekarang')
            ->assertDontSee('snap.pay');
    }
}
