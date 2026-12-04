<?php

namespace Tests\Feature\Checkout;

use App\Models\PesanProgram;
use App\Models\Program;
use App\Models\ProgramSchedule;
use App\Models\PromoCode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Validator as BaseValidator;
use Midtrans\Config as MidtransConfig;
use Midtrans\MT_Tests;
use Tests\TestCase;

require_once __DIR__.'/../../Support/MT_Tests.php';

/**
 * PR #20: server menegakkan aturan jadwal. Pendaftaran ditolak bila jadwal yang dipilih tidak
 * berstatus 'open' atau end_time-nya sudah lewat (end_time NULL = tanpa batas akhir; end_time ==
 * sekarang masih terbuka). Halaman publik memakai aturan yang sama (Program::isScheduleOpenForRegistration).
 */
class ClosedScheduleRegistrationTest extends TestCase
{
    use RefreshDatabase;

    private const SEKARANG = '2027-03-16 12:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::SEKARANG);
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
        Carbon::setTestNow();
        MT_Tests::reset();
        parent::tearDown();
    }

    private function program(array $atribut = []): Program
    {
        return Program::create(array_merge([
            'title' => 'Program Uji', 'slug' => 'program-uji', 'link' => 'program-uji',
            'harga' => 1000000, 'harga_dp' => 300000, 'content' => 'c',
            'image' => 'i.jpg', 'rundown' => 'r.jpg', 'status' => 'active',
        ], $atribut));
    }

    private function jadwal(Program $program, ?string $selesai, string $status = 'open', string $mulai = '2027-03-01 08:00:00'): ProgramSchedule
    {
        return ProgramSchedule::create([
            'program_id' => $program->id,
            'start_time' => $mulai,
            'end_time' => $selesai,
            'quota' => 10, 'status' => $status,
        ]);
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

    private function promo(): PromoCode
    {
        return PromoCode::create([
            'code' => 'GRATIS', 'name' => 'Gratis', 'value' => 100, 'is_percentage' => true,
            'is_active' => true, 'max_usage' => 5, 'used_count' => 0,
            'created_by' => User::factory()->create()->id,
        ]);
    }

    private function assertTidakAdaEfekSamping(): void
    {
        $this->assertSame(0, PesanProgram::count(), 'Tidak boleh ada pesanan baru');
        $this->assertNull(MT_Tests::$lastHttpRequest, 'Snap tidak boleh dipanggil');
    }

    // ---- server menolak ----------------------------------------------------

    public function test_jadwal_lewat_end_time_ditolak_json_tanpa_pesanan_dan_tanpa_snap(): void
    {
        $program = $this->program();
        $jadwal = $this->jadwal($program, '2027-03-16 11:59:59');

        $this->postJson(route('pesan.program.store'), $this->payload($program, $jadwal))->assertNotFound();

        $this->assertTidakAdaEfekSamping();
    }

    public function test_jadwal_lewat_end_time_ditolak_non_ajax(): void
    {
        $program = $this->program();
        $jadwal = $this->jadwal($program, '2027-03-10 16:00:00');

        $this->post(route('pesan.program.store'), $this->payload($program, $jadwal))->assertNotFound();

        $this->assertTidakAdaEfekSamping();
    }

    public function test_jadwal_lewat_ditolak_untuk_semua_metode_dan_tipe_pembayaran(): void
    {
        $program = $this->program();
        $jadwal = $this->jadwal($program, '2027-03-10 16:00:00');

        foreach (['bank_transfer', 'qris'] as $metode) {
            foreach (['FULL', 'DP'] as $tipe) {
                $this->postJson(route('pesan.program.store'), $this->payload($program, $jadwal, ['payment_method' => $metode, 'harga' => $tipe]))
                    ->assertNotFound();
            }
        }

        $this->assertTidakAdaEfekSamping();
    }

    public function test_jadwal_berstatus_closed_ditolak_walau_end_time_belum_lewat(): void
    {
        $program = $this->program();
        $jadwal = $this->jadwal($program, '2027-04-01 16:00:00', 'closed');

        $this->postJson(route('pesan.program.store'), $this->payload($program, $jadwal))->assertNotFound();

        $this->assertTidakAdaEfekSamping();
    }

    public function test_promo_100_persen_pada_jadwal_lewat_ditolak_dan_kuota_tidak_berubah(): void
    {
        $program = $this->program();
        $jadwal = $this->jadwal($program, '2027-03-10 16:00:00');
        $promo = $this->promo();

        // Eksploit: promo 100% pada jadwal lewat sebelumnya langsung menghasilkan pesanan "paid_full".
        $this->postJson(route('pesan.program.store'), $this->payload($program, $jadwal, [
            'promo_code' => $promo->code, 'promo_code_id' => $promo->id,
        ]))->assertNotFound();

        $this->assertTidakAdaEfekSamping();
        $this->assertSame(0, (int) $promo->fresh()->used_count);
    }

    public function test_dua_jadwal_memilih_yang_lewat_ditolak_memilih_yang_terbuka_berhasil(): void
    {
        $program = $this->program();
        $lewat = $this->jadwal($program, '2027-03-10 16:00:00');
        $terbuka = $this->jadwal($program, '2027-04-10 16:00:00', mulai: '2027-04-01 08:00:00');

        $this->postJson(route('pesan.program.store'), $this->payload($program, $lewat))->assertNotFound();
        $this->assertTidakAdaEfekSamping();

        $this->postJson(route('pesan.program.store'), $this->payload($program, $terbuka))
            ->assertOk()->assertJson(['success' => true, 'snap_token' => 'snap-token-uji']);

        $order = PesanProgram::firstOrFail();
        $this->assertSame($terbuka->id, $order->program_schedule_id);
    }

    // ---- server menerima ---------------------------------------------------

    public function test_jadwal_belum_lewat_berhasil(): void
    {
        $program = $this->program();
        $jadwal = $this->jadwal($program, '2027-03-16 12:00:01');

        $this->postJson(route('pesan.program.store'), $this->payload($program, $jadwal))
            ->assertOk()->assertJson(['success' => true, 'snap_token' => 'snap-token-uji']);

        $this->assertSame(1, PesanProgram::count());
    }

    public function test_end_time_tepat_sekarang_masih_terbuka_dan_satu_detik_kemudian_tutup(): void
    {
        $program = $this->program();
        $jadwal = $this->jadwal($program, self::SEKARANG);

        $this->postJson(route('pesan.program.store'), $this->payload($program, $jadwal))->assertOk();
        $this->assertSame(1, PesanProgram::count());

        Carbon::setTestNow('2027-03-16 12:00:01');
        $this->postJson(route('pesan.program.store'), $this->payload($program, $jadwal))->assertNotFound();
        $this->assertSame(1, PesanProgram::count());
    }

    public function test_end_time_null_berarti_tanpa_batas_akhir_dan_bisa_didaftar(): void
    {
        $program = $this->program();
        $jadwal = $this->jadwal($program, null);

        $this->postJson(route('pesan.program.store'), $this->payload($program, $jadwal))
            ->assertOk()->assertJson(['success' => true]);

        $this->assertSame(1, PesanProgram::count());
    }

    public function test_promo_100_persen_pada_jadwal_terbuka_tetap_lunas_tanpa_midtrans(): void
    {
        $program = $this->program();
        $jadwal = $this->jadwal($program, '2027-04-10 16:00:00');
        $promo = $this->promo();

        $this->postJson(route('pesan.program.store'), $this->payload($program, $jadwal, [
            'promo_code' => $promo->code, 'promo_code_id' => $promo->id,
        ]))->assertOk()->assertJson(['success' => true, 'free' => true]);

        $this->assertSame('paid_full', PesanProgram::firstOrFail()->status);
        $this->assertNull(MT_Tests::$lastHttpRequest);
        $this->assertSame(1, (int) $promo->fresh()->used_count);
    }

    public function test_dp_pada_jadwal_terbuka_tetap_berjalan(): void
    {
        $program = $this->program();
        $jadwal = $this->jadwal($program, '2027-04-10 16:00:00');

        $this->postJson(route('pesan.program.store'), $this->payload($program, $jadwal, ['harga' => 'DP']))
            ->assertOk()->assertJson(['success' => true]);

        $this->assertSame('process_dp', PesanProgram::firstOrFail()->status);
    }

    // ---- halaman publik ----------------------------------------------------

    public function test_form_hanya_menawarkan_jadwal_yang_masih_terbuka(): void
    {
        $program = $this->program();
        $lewat = $this->jadwal($program, '2027-03-10 16:00:00');
        $closed = $this->jadwal($program, '2027-05-10 16:00:00', 'closed', '2027-05-01 08:00:00');
        $terbuka = $this->jadwal($program, '2027-04-10 16:00:00', mulai: '2027-04-01 08:00:00');
        $tanpaBatas = $this->jadwal($program, null, mulai: '2027-06-01 08:00:00');

        $res = $this->get(route('mendaftar.program', $program->link))->assertOk();

        $res->assertSee('<option value="'.$terbuka->id.'"', false)
            ->assertSee('<option value="'.$tanpaBatas->id.'"', false)
            ->assertDontSee('<option value="'.$lewat->id.'"', false)
            ->assertDontSee('<option value="'.$closed->id.'"', false)
            ->assertDontSee('Pendaftaran Ditutup!');
    }

    public function test_form_menampilkan_pendaftaran_ditutup_bila_semua_jadwal_lewat(): void
    {
        $program = $this->program();
        $lewat = $this->jadwal($program, '2027-03-10 16:00:00');

        $this->get(route('mendaftar.program', $program->link))
            ->assertOk()
            ->assertSee('Pendaftaran Ditutup!')
            ->assertDontSee('<option value="'.$lewat->id.'"', false);
    }

    public function test_form_program_aktif_dengan_jadwal_terbuka_tidak_ditutup(): void
    {
        $program = $this->program();
        $this->jadwal($program, '2027-04-10 16:00:00');

        $this->get(route('mendaftar.program', $program->link))
            ->assertOk()
            ->assertDontSee('Pendaftaran Ditutup!');
    }

    public function test_show_program_memakai_aturan_yang_sama_untuk_jadwal_tanpa_batas_akhir(): void
    {
        $program = $this->program();
        $tanpaBatas = $this->jadwal($program, null);
        $closed = $this->jadwal($program, null, 'closed');

        $this->assertTrue($program->fresh()->isScheduleOpenForRegistration($tanpaBatas));
        $this->assertTrue($tanpaBatas->isOpenForRegistration());
        $this->assertFalse($program->fresh()->isScheduleOpenForRegistration($closed));
    }
}
