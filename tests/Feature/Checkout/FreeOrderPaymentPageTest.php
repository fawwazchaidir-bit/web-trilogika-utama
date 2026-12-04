<?php

namespace Tests\Feature\Checkout;

use App\Models\PesanProgram;
use App\Models\Program;
use App\Models\ProgramSchedule;
use App\Models\PromoCode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Validator as BaseValidator;
use Midtrans\Config as MidtransConfig;
use Midtrans\MT_Tests;
use Tests\TestCase;

require_once __DIR__.'/../../Support/MT_Tests.php';

/**
 * PR #20: halaman bayar pesanan gratis (lunas Rp0) tidak boleh mengirim event Meta Pixel bernilai nol
 * (InitiateCheckout value 0 merusak optimasi iklan). Halaman pesanan berbayar tetap mengirimnya.
 */
class FreeOrderPaymentPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['midtrans.server_key' => 'SB-Mid-server-TEST']);
        MidtransConfig::$serverKey = 'SB-Mid-server-TEST';

        Validator::resolver(fn ($translator, $data, $rules, $messages, $attributes) => new class($translator, $data, $rules, $messages, $attributes) extends BaseValidator
        {
            public function validateEmail($attribute, $value, $parameters)
            {
                return parent::validateEmail($attribute, $value, ['rfc']);
            }
        });

        MT_Tests::reset();
        MT_Tests::$stubHttp = true;
        MT_Tests::$stubHttpStatus = 201;
        MT_Tests::$stubHttpResponse = json_encode(['token' => 'snap-token-uji', 'redirect_url' => 'https://example.test/pay']);

        // Saklar utama Meta Pixel menyala (pixel program ikut tunduk padanya sejak MP-1.6).
        config(['tracking.meta_pixel.enabled' => true]);
    }

    protected function tearDown(): void
    {
        MT_Tests::reset();
        parent::tearDown();
    }

    private function daftar(array $extra = []): PesanProgram
    {
        $program = Program::create([
            'title' => 'Program Uji', 'slug' => 'program-uji', 'link' => 'program-uji',
            'harga' => 1000000, 'harga_dp' => 300000, 'content' => 'c',
            'image' => 'i.jpg', 'rundown' => 'r.jpg', 'status' => 'active',
            'meta_pixel_id' => '123456789012345',
        ]);
        $schedule = ProgramSchedule::create([
            'program_id' => $program->id,
            'start_time' => '2099-03-15 08:00:00', 'end_time' => '2099-03-16 16:00:00',
            'quota' => 10, 'status' => 'open',
        ]);

        $this->postJson(route('pesan.program.store'), array_merge([
            'nama' => 'Peserta Uji', 'email' => 'peserta@gmail.com', 'no_hp' => '081234567890',
            'tempat_lahir' => 'Yogyakarta', 'tgl_lahir' => '1995-01-01', 'jenis_kelamin' => 'L',
            'profesi' => 'Guru', 'instansi' => 'SMA 1', 'alamat_ktp' => 'Jl. Uji KTP', 'alamat_domisili' => 'Jl. Uji',
            'pendidikan' => 'S1', 'nama_sekolah' => 'UGM',
            'id_program' => $program->id, 'program_schedule_id' => $schedule->id,
            'harga' => 'FULL', 'payment_method' => 'bank_transfer',
        ], $extra))->assertOk();

        return PesanProgram::firstOrFail();
    }

    public function test_halaman_pesanan_gratis_tidak_mengirim_initiate_checkout(): void
    {
        $promo = PromoCode::create([
            'code' => 'GRATIS', 'name' => 'Gratis', 'value' => 100, 'is_percentage' => true,
            'is_active' => true, 'max_usage' => 5, 'used_count' => 0,
            'created_by' => User::factory()->create()->id,
        ]);
        $order = $this->daftar(['promo_code' => $promo->code, 'promo_code_id' => $promo->id]);
        $this->assertSame('free', $order->payment_type);

        $res = $this->get(route('pay.program', $order->uuid))->assertOk();

        $res->assertSee('fbq(\'init\', "123456789012345");', false)
            ->assertDontSee('InitiateCheckout')
            ->assertSee("fbq('track', 'PageView')", false);
        $this->assertStringNotContainsString("'value':0", str_replace(' ', '', $res->getContent()));
    }

    public function test_halaman_pesanan_berbayar_tetap_mengirim_initiate_checkout_dengan_nilai(): void
    {
        $order = $this->daftar();
        $this->assertNotSame('free', $order->payment_type);

        $res = $this->get(route('pay.program', $order->uuid))->assertOk();

        // InitiateCheckout dikirim dari JS lewat metaTrack dengan payload rakitan server (eventID memakai ID numerik, bukan uuid).
        $res->assertSee('"eventName":"InitiateCheckout"', false)
            ->assertSee('"eventID":"InitiateCheckout:'.$order->id.'"', false)
            ->assertSee('"value":1000000,', false)
            ->assertSee('"content_ids":["'.$order->id_program.'"]', false);

        // uuid (kunci akses halaman bayar) tidak boleh ikut ke payload yang dikirim ke Meta.
        $this->assertSame(1, preg_match('/window\.metaTrack\(\{[^\n]*\}\)/', $res->getContent(), $payload));
        $this->assertStringNotContainsString($order->uuid, $payload[0]);
        $this->assertStringNotContainsString('"value":"1000000', $res->getContent());
    }
}
