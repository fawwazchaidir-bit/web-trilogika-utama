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
 * PR #20: program nonaktif tidak boleh bisa didaftar lewat request langsung ke server.
 * Halaman publik (/daftar/{link}) menutup pendaftaran bila status program bukan 'active';
 * server harus menegakkan aturan yang sama.
 */
class InactiveProgramRegistrationTest extends TestCase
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
            'is_active' => true, 'max_usage' => 5, 'used_count' => 0,
            'created_by' => User::factory()->create()->id,
        ], $atribut));
    }

    private function assertTidakAdaEfekSamping(): void
    {
        $this->assertSame(0, PesanProgram::count(), 'Tidak boleh ada pesanan baru');
        $this->assertNull(MT_Tests::$lastHttpRequest, 'Snap tidak boleh dipanggil');
    }

    public function test_program_nonaktif_ditolak_json_tanpa_pesanan_dan_tanpa_snap(): void
    {
        [$program, $schedule] = $this->program(['status' => 'inactive']);

        $this->postJson(route('pesan.program.store'), $this->payload($program, $schedule))->assertNotFound();

        $this->assertTidakAdaEfekSamping();
    }

    public function test_program_nonaktif_ditolak_untuk_semua_metode_dan_tipe_pembayaran(): void
    {
        [$program, $schedule] = $this->program(['status' => 'inactive']);

        foreach (['bank_transfer', 'qris'] as $metode) {
            foreach (['FULL', 'DP'] as $tipe) {
                $this->postJson(route('pesan.program.store'), $this->payload($program, $schedule, ['payment_method' => $metode, 'harga' => $tipe]))
                    ->assertNotFound();
            }
        }

        $this->assertTidakAdaEfekSamping();
    }

    public function test_program_nonaktif_ditolak_non_ajax(): void
    {
        [$program, $schedule] = $this->program(['status' => 'inactive']);

        $this->post(route('pesan.program.store'), $this->payload($program, $schedule))->assertNotFound();

        $this->assertTidakAdaEfekSamping();
    }

    public function test_program_nonaktif_dengan_promo_100_persen_tidak_lunas_gratis_dan_kuota_tidak_berubah(): void
    {
        [$program, $schedule] = $this->program(['status' => 'inactive']);
        $promo = $this->promo();

        // Eksploit: promo 100% pada program nonaktif sebelumnya langsung menghasilkan pesanan "paid_full".
        $this->postJson(route('pesan.program.store'), $this->payload($program, $schedule, [
            'promo_code' => $promo->code, 'promo_code_id' => $promo->id,
        ]))->assertNotFound();

        $this->assertTidakAdaEfekSamping();
        $this->assertSame(0, (int) $promo->fresh()->used_count);
    }

    public function test_program_nonaktif_berharga_nol_tidak_bisa_didaftar_gratis(): void
    {
        [$program, $schedule] = $this->program(['status' => 'inactive', 'harga' => 0, 'harga_dp' => 0]);

        $this->postJson(route('pesan.program.store'), $this->payload($program, $schedule))->assertNotFound();

        $this->assertTidakAdaEfekSamping();
    }

    public function test_status_selain_active_dianggap_nonaktif_seperti_halaman_publik(): void
    {
        foreach (['publish', 'draft', '', 'ACTIVE'] as $i => $status) {
            [$program, $schedule] = $this->program(['status' => $status, 'slug' => "p-$i", 'link' => "p-$i"]);

            $this->postJson(route('pesan.program.store'), $this->payload($program, $schedule))->assertNotFound();
        }

        $this->assertTidakAdaEfekSamping();
    }

    public function test_program_aktif_tetap_bisa_didaftar(): void
    {
        [$program, $schedule] = $this->program();

        $this->postJson(route('pesan.program.store'), $this->payload($program, $schedule))
            ->assertOk()->assertJson(['success' => true, 'snap_token' => 'snap-token-uji']);

        $this->assertSame(1, PesanProgram::count());
    }

    public function test_program_aktif_dengan_promo_100_persen_tetap_lunas_tanpa_midtrans(): void
    {
        [$program, $schedule] = $this->program();
        $promo = $this->promo();

        $this->postJson(route('pesan.program.store'), $this->payload($program, $schedule, [
            'promo_code' => $promo->code, 'promo_code_id' => $promo->id,
        ]))->assertOk()->assertJson(['success' => true, 'free' => true]);

        $order = PesanProgram::firstOrFail();
        $this->assertSame('paid_full', $order->status);
        $this->assertNull(MT_Tests::$lastHttpRequest);
        $this->assertSame(1, (int) $promo->fresh()->used_count);
    }
}
