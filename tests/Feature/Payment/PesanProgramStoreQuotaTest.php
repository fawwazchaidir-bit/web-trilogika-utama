<?php

namespace Tests\Feature\Payment;

use App\Models\PesanProgram;
use App\Models\Program;
use App\Models\ProgramSchedule;
use App\Models\PromoCode;
use App\Models\ReferralCode;
use App\Models\User;
use App\Services\Payment\MidtransPaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Validator as BaseValidator;
use Midtrans\Config as MidtransConfig;
use Midtrans\MT_Tests;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

require_once __DIR__.'/../../Support/MT_Tests.php';

/**
 * Review PR Fase 1 (poin 4 & 5): kuota kode promo/referral aman dari race, dan
 * halaman detail admin tidak memanggil Midtrans untuk pesanan yang sudah final.
 *
 * Catatan: SQLite mengabaikan lockForUpdate(), jadi KUNCI BARIS itu sendiri
 * diuji manual di MySQL (lihat docs/CHECKLIST-TIM.md). Di sini yang diuji
 * adalah perilaku yang membuat kunci itu efektif: pesanan langsung berstatus
 * process_* saat insert (menahan slot kuota), dan pesanan yang gagal di Snap
 * dibatalkan sehingga slotnya dilepas.
 */
class PesanProgramStoreQuotaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['midtrans.server_key' => 'SB-Mid-server-TEST']);
        MidtransConfig::$serverKey = 'SB-Mid-server-TEST';

        // Rule email:rfc,dns butuh jaringan; di test cukup cek format RFC.
        Validator::resolver(fn ($translator, $data, $rules, $messages, $attributes) => new class($translator, $data, $rules, $messages, $attributes) extends BaseValidator
        {
            public function validateEmail($attribute, $value, $parameters)
            {
                return parent::validateEmail($attribute, $value, ['rfc']);
            }
        });
    }

    protected function tearDown(): void
    {
        MT_Tests::reset();
        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function siapkanProgram(): array
    {
        $program = Program::create([
            'title' => 'Program Uji', 'slug' => 'program-uji', 'link' => 'program-uji',
            'harga' => 1000000, 'harga_dp' => 300000, 'content' => 'c',
            'image' => 'i.jpg', 'rundown' => 'r.jpg', 'status' => 'active',
        ]);
        $schedule = ProgramSchedule::create([
            'program_id' => $program->id,
            'start_time' => now()->addDays(10)->format('Y-m-d H:i:s'),
            'end_time' => now()->addDays(11)->format('Y-m-d H:i:s'),
            'quota' => 10, 'status' => 'open',
        ]);

        return [$program, $schedule];
    }

    private function stubSnapBerhasil(): void
    {
        MT_Tests::$stubHttp = true;
        MT_Tests::$stubHttpStatus = 201;
        MT_Tests::$stubHttpResponse = json_encode(['token' => 'snap-token-uji', 'redirect_url' => 'https://example.test/pay']);
    }

    private function stubSnapGagal(): void
    {
        MT_Tests::$stubHttp = true;
        MT_Tests::$stubHttpStatus = 500;
        MT_Tests::$stubHttpResponse = json_encode(['error_messages' => ['Midtrans sedang gangguan']]);
    }

    private function payload(Program $program, ProgramSchedule $schedule, array $extra = []): array
    {
        return array_merge([
            'nama' => 'Peserta Uji',
            'email' => 'peserta@gmail.com',
            'no_hp' => '081234567890',
            'tempat_lahir' => 'Yogyakarta',
            'tgl_lahir' => '1995-01-01',
            'jenis_kelamin' => 'L',
            'profesi' => 'Guru',
            'instansi' => 'SMA 1',
            'alamat_ktp' => 'Jl. Uji',
            'alamat_domisili' => 'Jl. Uji',
            'pendidikan' => 'S1',
            'nama_sekolah' => 'UGM',
            'id_program' => $program->id,
            'program_schedule_id' => $schedule->id,
            'harga' => 'FULL',
            'payment_method' => 'bank_transfer',
        ], $extra);
    }

    private function promo(int $maxUsage = 1): PromoCode
    {
        return PromoCode::create([
            'code' => 'HEMAT10', 'name' => 'Hemat', 'value' => 10, 'is_percentage' => true,
            'is_active' => true, 'max_usage' => $maxUsage, 'used_count' => 0,
            'created_by' => User::factory()->create()->id,
        ]);
    }

    private function admin(): User
    {
        Role::findOrCreate('admin');
        Role::findOrCreate('super-admin');
        $admin = User::factory()->create();
        $admin->assignRole(['admin', 'super-admin']);

        return $admin;
    }

    // ------------------------------------------------------------------
    // Poin 5 — kuota promo/referral
    // ------------------------------------------------------------------

    public function test_pesanan_sudah_berstatus_process_saat_insert_sehingga_menahan_kuota(): void
    {
        [$program, $schedule] = $this->siapkanProgram();
        $this->stubSnapBerhasil();
        $promo = $this->promo();

        $statusSaatInsert = null;
        PesanProgram::created(function (PesanProgram $order) use (&$statusSaatInsert) {
            $statusSaatInsert = $order->status;
        });

        $this->postJson(route('pesan.program.store'), $this->payload($program, $schedule, [
            'promo_code' => 'HEMAT10', 'promo_code_id' => $promo->id,
        ]))->assertOk();

        // Sebelumnya disimpan 'pending' dulu, baru diubah setelah Snap selesai:
        // slot kuota belum tertahan selama panggilan jaringan ke Midtrans.
        $this->assertSame('process_full', $statusSaatInsert);
        $this->assertSame(1, $promo->fresh()->reservedUsageCount());
    }

    public function test_kuota_terakhir_hanya_untuk_satu_pendaftar(): void
    {
        [$program, $schedule] = $this->siapkanProgram();
        $this->stubSnapBerhasil();
        $promo = $this->promo(maxUsage: 1);
        $data = $this->payload($program, $schedule, ['promo_code' => 'HEMAT10', 'promo_code_id' => $promo->id]);

        $this->postJson(route('pesan.program.store'), $data)->assertOk();
        $this->postJson(route('pesan.program.store'), $data)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['promo_code' => 'Kuota kode ini sedang penuh. Coba lagi nanti atau gunakan kode lain.']);

        $this->assertSame(1, PesanProgram::count());
    }

    public function test_kuota_referral_terakhir_hanya_untuk_satu_pendaftar(): void
    {
        [$program, $schedule] = $this->siapkanProgram();
        $this->stubSnapBerhasil();
        $referral = ReferralCode::create([
            'code' => 'REFA', 'type' => 'cashback', 'name' => 'Ref',
            'value' => 5, 'is_percentage' => true, 'is_active' => true, 'max_usage' => 1, 'used_count' => 0,
            'created_by' => User::factory()->create()->id,
        ]);
        $data = $this->payload($program, $schedule, ['promo_code' => 'REFA', 'referral_code_id' => $referral->id]);

        $this->postJson(route('pesan.program.store'), $data)->assertOk();
        $this->postJson(route('pesan.program.store'), $data)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['promo_code' => 'Kuota kode ini sedang penuh. Coba lagi nanti atau gunakan kode lain.']);

        $this->assertSame(1, PesanProgram::count());
    }

    public function test_snap_gagal_membatalkan_pesanan_dan_melepas_kuota(): void
    {
        [$program, $schedule] = $this->siapkanProgram();
        $promo = $this->promo(maxUsage: 1);
        $data = $this->payload($program, $schedule, ['promo_code' => 'HEMAT10', 'promo_code_id' => $promo->id]);

        $this->stubSnapGagal();
        $this->postJson(route('pesan.program.store'), $data)
            ->assertStatus(502)
            ->assertJson(['success' => false]);

        $order = PesanProgram::firstOrFail();
        $this->assertSame(MidtransPaymentService::STATUS_CANCELED, $order->status);
        $this->assertNull($order->snap_token);
        $this->assertSame(0, $promo->fresh()->reservedUsageCount());

        // Slot sudah lepas: pendaftar berikutnya bisa memakai kode yang sama.
        $this->stubSnapBerhasil();
        $this->postJson(route('pesan.program.store'), $data)->assertOk();
        $this->assertSame(1, $promo->fresh()->reservedUsageCount());
    }

    public function test_snap_gagal_tanpa_ajax_kembali_ke_form_dengan_pesan_error(): void
    {
        [$program, $schedule] = $this->siapkanProgram();
        $this->stubSnapGagal();

        $this->from('/')
            ->post(route('pesan.program.store'), $this->payload($program, $schedule))
            ->assertRedirect('/')
            ->assertSessionHasErrors('payment');

        $this->assertSame(MidtransPaymentService::STATUS_CANCELED, PesanProgram::firstOrFail()->status);
    }

    public function test_kode_tidak_ber_kuota_tetap_bisa_dipakai_berulang(): void
    {
        [$program, $schedule] = $this->siapkanProgram();
        $this->stubSnapBerhasil();
        $promo = PromoCode::create([
            'code' => 'HEMAT10', 'name' => 'Hemat', 'value' => 10, 'is_percentage' => true,
            'is_active' => true, 'max_usage' => null, 'used_count' => 0,
            'created_by' => User::factory()->create()->id,
        ]);
        $data = $this->payload($program, $schedule, ['promo_code' => 'HEMAT10', 'promo_code_id' => $promo->id]);

        $this->postJson(route('pesan.program.store'), $data)->assertOk();
        $this->postJson(route('pesan.program.store'), $data)->assertOk();

        $this->assertSame(2, PesanProgram::where('promo_code_id', $promo->id)->count());
        $this->assertEquals(900000, PesanProgram::first()->harga);
    }

    public function test_pendaftaran_tanpa_kode_tetap_berjalan_dan_harga_penuh(): void
    {
        [$program, $schedule] = $this->siapkanProgram();
        $this->stubSnapBerhasil();

        $this->postJson(route('pesan.program.store'), $this->payload($program, $schedule))->assertOk();

        $order = PesanProgram::firstOrFail();
        $this->assertSame('process_full', $order->status);
        $this->assertEquals(1000000, $order->harga);
        $this->assertSame($order->uuid, $order->order_id);
        $this->assertSame('snap-token-uji', $order->snap_token);
    }

    // ------------------------------------------------------------------
    // Poin 4 — sync di halaman detail admin hanya untuk pesanan pending
    // ------------------------------------------------------------------

    private function pesanan(string $status): PesanProgram
    {
        [$program, $schedule] = $this->siapkanProgram();
        $order = new PesanProgram([
            'id_program' => $program->id, 'program_schedule_id' => $schedule->id, 'nama' => 'Peserta Uji', 'email' => 'p@example.com', 'no_hp' => '0812',
            'tempat_lahir' => 'Yogyakarta', 'tgl_lahir' => '1995-01-01', 'jenis_kelamin' => 'L',
            'alamat_ktp' => 'Jl. Uji', 'alamat_domisili' => 'Jl. Uji', 'pendidikan' => 'S1',
        ]);
        $order->forceFill(['harga' => 1000000, 'admin_fee' => 4440, 'status' => $status])->save();
        $order->forceFill(['order_id' => $order->uuid])->save();

        return $order->fresh();
    }

    /** @dataProvider statusFinal */
    public function test_detail_admin_tidak_sync_ke_midtrans_untuk_pesanan_final(string $status): void
    {
        $order = $this->pesanan($status);
        $this->mock(MidtransPaymentService::class)->shouldReceive('sync')->never();

        $this->actingAs($this->admin())
            ->get(route('admin.pesan-program.show', $order->id))
            ->assertOk();
    }

    /** @dataProvider statusPending */
    public function test_detail_admin_sync_ke_midtrans_untuk_pesanan_pending(string $status): void
    {
        $order = $this->pesanan($status);
        $this->mock(MidtransPaymentService::class)->shouldReceive('sync')->once()->andReturn('pending');

        $this->actingAs($this->admin())
            ->get(route('admin.pesan-program.show', $order->id))
            ->assertOk();
    }

    public static function statusFinal(): array
    {
        return ['paid_full' => ['paid_full'], 'paid_dp' => ['paid_dp'], 'canceled' => ['canceled'], 'pending lama' => ['pending']];
    }

    public static function statusPending(): array
    {
        return ['process_full' => ['process_full'], 'process_dp' => ['process_dp']];
    }
}
