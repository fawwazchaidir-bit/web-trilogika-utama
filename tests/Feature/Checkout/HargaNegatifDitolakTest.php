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
 * BL-1a: harga program NEGATIF (salah ketik admin atau data lama) tidak boleh menjadi akses gratis.
 * Harga <= 0 membuat total Rp0 dan pesanan langsung lunas; gratis harus eksplisit (harga 0),
 * sama seperti harga NULL yang sudah ditolak.
 */
class HargaNegatifDitolakTest extends TestCase
{
    use RefreshDatabase;

    private const SERVER_KEY = 'SB-Mid-server-TEST';

    protected function setUp(): void
    {
        parent::setUp();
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

    private function assertDitolakTanpaPesanan(\Illuminate\Testing\TestResponse $res): void
    {
        $res->assertStatus(422)->assertJsonValidationErrors(['harga']);
        $this->assertSame(0, PesanProgram::count(), 'Tidak boleh ada pesanan dari harga negatif');
        $this->assertNull(MT_Tests::$lastHttpRequest, 'Snap tidak boleh dipanggil');
    }

    public function test_harga_negatif_ditolak_dan_tidak_pernah_lunas_gratis(): void
    {
        [$program, $schedule] = $this->program(['harga' => -500000]);

        $this->assertDitolakTanpaPesanan(
            $this->postJson(route('pesan.program.store'), $this->payload($program, $schedule, ['payment_method' => 'qris']))
        );
    }

    public function test_harga_negatif_dengan_pilihan_dp_juga_ditolak(): void
    {
        [$program, $schedule] = $this->program(['harga' => -1, 'harga_dp' => 50]);

        $this->assertDitolakTanpaPesanan(
            $this->postJson(route('pesan.program.store'), $this->payload($program, $schedule, ['harga' => 'DP']))
        );
    }

    public function test_harga_negatif_dengan_promo_100_persen_tidak_jadi_gratis(): void
    {
        [$program, $schedule] = $this->program(['harga' => -250000]);
        $promo = PromoCode::create([
            'code' => 'GRATIS', 'name' => 'Gratis', 'value' => 100, 'is_percentage' => true,
            'is_active' => true, 'max_usage' => null, 'used_count' => 0,
            'created_by' => User::factory()->create()->id,
        ]);

        $this->assertDitolakTanpaPesanan(
            $this->postJson(route('pesan.program.store'), $this->payload($program, $schedule, ['promo_code' => $promo->code, 'promo_code_id' => $promo->id]))
        );
    }

    public function test_pesan_penolakan_sama_dengan_harga_belum_ditetapkan(): void
    {
        [$program, $schedule] = $this->program(['harga' => -10]);

        $this->postJson(route('pesan.program.store'), $this->payload($program, $schedule))
            ->assertStatus(422)
            ->assertJsonPath('errors.harga.0', 'Harga program ini belum ditetapkan. Silakan hubungi admin.');
    }

    public function test_harga_nol_eksplisit_tetap_gratis_dan_harga_positif_tetap_normal(): void
    {
        [$gratis, $jadwalGratis] = $this->program(['harga' => 0, 'harga_dp' => 0]);

        $this->postJson(route('pesan.program.store'), $this->payload($gratis, $jadwalGratis))
            ->assertOk()->assertJson(['free' => true]);

        $this->assertSame('paid_full', PesanProgram::firstOrFail()->status);
    }
}
