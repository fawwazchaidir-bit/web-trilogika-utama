<?php

namespace Tests\Feature\Security;

use App\Models\DataSertifikasi;
use App\Models\FbMessage;
use App\Models\Notification;
use App\Models\PesanProgram;
use App\Models\Program;
use App\Models\ProgramSchedule;
use App\Models\PromoCode;
use App\Models\ReferralCode;
use App\Models\SocialAccount;
use App\Models\User;
use App\Services\Payment\MidtransPaymentService;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Validator as BaseValidator;
use Midtrans\Config as MidtransConfig;
use Midtrans\MT_Tests;
use Mockery\MockInterface;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

require_once __DIR__.'/../../Support/MT_Tests.php';

/**
 * TUGAS 2.10 — W10: $fillable eksplisit di model sensitif.
 *
 * Guard test (Model::preventSilentlyDiscardingAttributes, lihat tests/TestCase)
 * membuat setiap kode yang masih mengisi kolom sensitif lewat mass assignment
 * GAGAL dengan MassAssignmentException, bukan kehilangan data diam-diam.
 */
class MassAssignmentTest extends TestCase
{
    use RefreshDatabase;

    /** Kolom sensitif PesanProgram yang tidak boleh bisa diisi lewat mass assignment. */
    private const SENSITIF = [
        'uuid' => 'bukan-uuid',
        'status' => 'paid_full',
        'harga' => 1,
        'admin_fee' => 0,
        'discount_amount' => 999999,
        'cashback_amount' => 999999,
        'cashback_transferred' => true,
        'cashback_transferred_at' => '2026-01-01 00:00:00',
        'is_alumni' => true,
        'alumni_user_id' => 1,
        'promo_code_id' => 1,
        'referral_code_id' => 1,
        'snap_token' => 'token-palsu',
        'order_id' => 'order-palsu',
        'midtrans_status' => 'settlement',
        'payment_synced_at' => '2026-01-01 00:00:00',
        'paid_at' => '2026-01-01 00:00:00',
        'code_usage_counted_at' => '2026-01-01 00:00:00',
        'lms_enrolled_at' => '2026-01-01 00:00:00',
    ];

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

    private function dataPublik(array $extra = []): array
    {
        return array_merge([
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
        ], $extra);
    }

    /** Mode produksi: atribut non-fillable DIABAIKAN senyap (tanpa guard test). */
    private function matikanGuard(): void
    {
        Model::handleDiscardedAttributeViolationUsing(fn () => null);
    }

    private function admin(): User
    {
        Role::findOrCreate('admin');
        Role::findOrCreate('super-admin');
        $admin = User::factory()->create();
        $admin->assignRole(['admin', 'super-admin']);

        return $admin;
    }

    private function pesanan(array $server = []): PesanProgram
    {
        $order = new PesanProgram($this->dataPublik());
        $order->forceFill(array_merge(['harga' => 1000000, 'admin_fee' => 4440, 'status' => 'process_full'], $server))->save();

        return $order->fresh();
    }

    // ------------------------------------------------------------------
    // Daftar $fillable (kontrak): kolom sensitif tidak boleh masuk
    // ------------------------------------------------------------------

    public function test_kolom_sensitif_pesan_program_tidak_fillable(): void
    {
        $model = new PesanProgram;

        foreach (array_keys(self::SENSITIF) as $kolom) {
            $this->assertFalse($model->isFillable($kolom), "Kolom {$kolom} tidak boleh fillable");
        }
        $this->assertFalse($model->isFillable('id'));
        $this->assertSame(['*'], $model->getGuarded(), 'Harus pakai $fillable, bukan $guarded parsial');

        // Kolom dari formulir publik tetap fillable
        foreach (['nama', 'email', 'no_hp', 'id_program', 'program_schedule_id', 'payment_method', 'tgl_lahir'] as $kolom) {
            $this->assertTrue($model->isFillable($kolom), "Kolom {$kolom} harus fillable");
        }
    }

    public function test_model_lain_memakai_fillable_eksplisit(): void
    {
        foreach ([DataSertifikasi::class, FbMessage::class, Notification::class, SocialAccount::class] as $class) {
            $model = new $class;
            $this->assertNotEmpty($model->getFillable(), "{$class} harus punya \$fillable");
            $this->assertSame(['*'], $model->getGuarded(), "{$class} tidak boleh \$guarded = [] / ['id']");
        }

        $this->assertFalse((new DataSertifikasi)->isFillable('user_id'));
        $this->assertFalse((new DataSertifikasi)->isFillable('status'));
        $this->assertFalse((new FbMessage)->isFillable('status'));
        $this->assertFalse((new Notification)->isFillable('status'));
        $this->assertFalse((new SocialAccount)->isFillable('user_id'));
    }

    // ------------------------------------------------------------------
    // Mass assignment kolom sensitif: ditolak (test) / diabaikan (produksi)
    // ------------------------------------------------------------------

    public function test_create_dengan_kolom_sensitif_ditolak_guard(): void
    {
        $this->expectException(MassAssignmentException::class);

        PesanProgram::create($this->dataPublik(['status' => 'paid_full', 'harga' => 1]));
    }

    public function test_fill_dengan_kolom_sensitif_ditolak_guard(): void
    {
        $order = $this->pesanan();

        $this->expectException(MassAssignmentException::class);
        $order->fill(['status' => 'paid_full']);
    }

    public function test_update_dengan_kolom_sensitif_ditolak_guard(): void
    {
        $order = $this->pesanan();

        $this->expectException(MassAssignmentException::class);
        $order->update(['harga' => 1]);
    }

    public function test_create_mengabaikan_kolom_sensitif_di_mode_produksi(): void
    {
        $this->matikanGuard();

        $order = PesanProgram::create($this->dataPublik(self::SENSITIF))->fresh();

        // Semua berada di nilai default DB, bukan nilai kiriman penyerang
        $this->assertSame('pending', $order->status);
        $this->assertNull($order->harga);
        $this->assertNull($order->admin_fee);
        $this->assertEquals(0, $order->discount_amount);
        $this->assertEquals(0, $order->cashback_amount);
        $this->assertFalse((bool) $order->cashback_transferred);
        $this->assertFalse((bool) $order->is_alumni);
        $this->assertNull($order->alumni_user_id);
        $this->assertNull($order->promo_code_id);
        $this->assertNull($order->referral_code_id);
        $this->assertNull($order->snap_token);
        $this->assertNull($order->order_id);
        $this->assertNull($order->midtrans_status);
        $this->assertNull($order->payment_synced_at);
        $this->assertNull($order->paid_at);
        $this->assertNull($order->code_usage_counted_at);
        $this->assertNull($order->lms_enrolled_at);
        $this->assertNotSame('bukan-uuid', $order->uuid);
        // Kolom publik tetap tersimpan
        $this->assertSame('Peserta Uji', $order->nama);
    }

    public function test_fill_pesanan_yang_ada_tidak_mengubah_kolom_sensitif_di_mode_produksi(): void
    {
        $order = $this->pesanan();
        $this->matikanGuard();

        $order->update(['nama' => 'Nama Baru', 'status' => 'paid_full', 'harga' => 1, 'is_alumni' => true]);

        $order = $order->fresh();
        $this->assertSame('Nama Baru', $order->nama);
        $this->assertSame('process_full', $order->status);
        $this->assertEquals(1000000, $order->harga);
        $this->assertFalse((bool) $order->is_alumni);
    }

    public function test_forcefill_server_side_tetap_bisa_mengisi_kolom_sensitif(): void
    {
        $order = $this->pesanan();

        $order->forceFill(['status' => 'paid_full', 'is_alumni' => true, 'cashback_amount' => 5000])->save();

        $order = $order->fresh();
        $this->assertSame('paid_full', $order->status);
        $this->assertTrue((bool) $order->is_alumni);
        $this->assertEquals(5000, $order->cashback_amount);
    }

    public function test_model_lain_mengabaikan_kolom_sensitif_di_mode_produksi(): void
    {
        $this->matikanGuard();

        $sertif = (new DataSertifikasi)->fill(['tujuan' => 'Baru', 'schema_id' => 3, 'user_id' => 99, 'status' => 'lulus', 'catatan' => 'x']);
        $this->assertEquals(['tujuan' => 'Baru', 'schema_id' => 3], $sertif->getAttributes());

        $fb = (new FbMessage)->fill(['fbads_id' => 1, 'name' => 'A', 'no_tlp' => '1', 'instansi' => 'B', 'status' => 'check']);
        $this->assertArrayNotHasKey('status', $fb->getAttributes());
        $this->assertSame('A', $fb->name);

        $notif = (new Notification)->fill(['title' => 't', 'type' => 'x', 'content' => 'c', 'link' => '/', 'status' => 'read']);
        $this->assertArrayNotHasKey('status', $notif->getAttributes());

        $akun = (new SocialAccount)->fill(['provider_id' => 'p', 'provider_name' => 'google', 'user_id' => 99]);
        $this->assertArrayNotHasKey('user_id', $akun->getAttributes());
    }

    public function test_model_lain_ditolak_guard_saat_kolom_sensitif_di_mass_assign(): void
    {
        foreach ([
            [DataSertifikasi::class, ['tujuan' => 'a', 'status' => 'lulus']],
            [FbMessage::class, ['name' => 'a', 'status' => 'check']],
            [Notification::class, ['title' => 'a', 'status' => 'read']],
            [SocialAccount::class, ['provider_id' => 'a', 'user_id' => 1]],
        ] as [$class, $data]) {
            try {
                (new $class)->fill($data);
                $this->fail("{$class} harus menolak kolom sensitif");
            } catch (MassAssignmentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    // ------------------------------------------------------------------
    // Alur pendaftaran -> pembayaran (Snap di-stub) tetap benar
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

    private function stubSnap(): void
    {
        MT_Tests::$stubHttp = true;
        MT_Tests::$stubHttpResponse = json_encode(['token' => 'snap-token-uji', 'redirect_url' => 'https://example.test/pay']);
    }

    private function payloadDaftar(Program $program, ProgramSchedule $schedule, array $extra = []): array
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

    public function test_pendaftaran_menyimpan_harga_dan_status_dari_server_bukan_dari_input(): void
    {
        [$program, $schedule] = $this->siapkanProgram();
        $this->stubSnap();

        // Penyerang menyisipkan kolom sensitif ke request pendaftaran
        $response = $this->postJson(route('pesan.program.store'), $this->payloadDaftar($program, $schedule, [
            'status' => 'paid_full',
            'admin_fee' => 0,
            'discount_amount' => 999999,
            'cashback_amount' => 999999,
            'is_alumni' => 1,
            'cashback_transferred' => 1,
            'paid_at' => '2026-01-01 00:00:00',
            'midtrans_status' => 'settlement',
        ]));

        $response->assertOk()->assertJson(['success' => true]);

        $order = PesanProgram::firstOrFail();
        $this->assertSame('process_full', $order->status);
        $this->assertEquals(1000000, $order->harga);
        $this->assertEquals(4440, $order->admin_fee);
        $this->assertEquals(0, $order->discount_amount);
        $this->assertEquals(0, $order->cashback_amount);
        $this->assertFalse((bool) $order->is_alumni);
        $this->assertFalse((bool) $order->cashback_transferred);
        $this->assertNull($order->paid_at);
        $this->assertNull($order->midtrans_status);
        $this->assertNull($order->promo_code_id);
        $this->assertSame('snap-token-uji', $order->snap_token);
        $this->assertSame($order->uuid, $order->order_id);
        $this->assertSame('bank_transfer', $order->payment_method);
        $this->assertSame($schedule->id, $order->program_schedule_id);
    }

    public function test_pendaftaran_dengan_promo_tersimpan_lewat_forcefill(): void
    {
        [$program, $schedule] = $this->siapkanProgram();
        $this->stubSnap();

        $promo = PromoCode::create([
            'code' => 'HEMAT10', 'name' => 'Hemat', 'value' => 10, 'is_percentage' => true,
            'is_active' => true, 'max_usage' => 5, 'used_count' => 0,
            'created_by' => $this->admin()->id,
        ]);

        $this->postJson(route('pesan.program.store'), $this->payloadDaftar($program, $schedule, [
            'promo_code' => 'HEMAT10',
            'promo_code_id' => $promo->id,
        ]))->assertOk();

        $order = PesanProgram::firstOrFail();
        $this->assertSame($promo->id, $order->promo_code_id);
        $this->assertEquals(100000, $order->discount_amount);
        $this->assertEquals(900000, $order->harga);
        $this->assertSame('process_full', $order->status);
    }

    public function test_alur_daftar_lalu_bayar_menjadi_lunas(): void
    {
        [$program, $schedule] = $this->siapkanProgram();
        $this->stubSnap();

        $this->postJson(route('pesan.program.store'), $this->payloadDaftar($program, $schedule))->assertOk();
        $order = PesanProgram::firstOrFail();

        $this->partialMock(MidtransPaymentService::class, function (MockInterface $mock) use ($order) {
            $mock->shouldReceive('fetchStatus')->andReturn((object) [
                'transaction_status' => 'settlement',
                'fraud_status' => 'accept',
                'order_id' => $order->order_id,
                'gross_amount' => '1004440.00',
                'settlement_time' => '2026-12-03 10:00:00',
            ]);
        });

        $this->postJson(route('pay.success', $order->uuid))
            ->assertOk()
            ->assertJson(['result' => MidtransPaymentService::RESULT_PAID, 'status' => 'paid_full', 'paid' => true]);

        $order = $order->fresh();
        $this->assertSame('paid_full', $order->status);
        $this->assertSame('settlement', $order->midtrans_status);
        $this->assertNotNull($order->paid_at);
        $this->assertNotNull($order->payment_synced_at);
    }

    // ------------------------------------------------------------------
    // Pemanggil sah di sisi server tetap menulis kolom sensitifnya
    // ------------------------------------------------------------------

    public function test_admin_ubah_status_pendaftaran_tetap_tersimpan(): void
    {
        $order = $this->pesanan();

        $this->actingAs($this->admin())
            // Kontrak Riwayat Pembayaran: Paid Full mencatat pembayaran (nominal, tanggal bayar, metode wajib); status
            // paid_full diturunkan dari total pembayaran yang menutup tagihan Rp1.000.000.
            ->put(route('admin.pesan-program.update', $order->id), [
                'status' => 'paid_full', 'nominal' => 1000000, 'dibayar_at' => '2026-12-02', 'metode' => 'tunai',
            ])
            ->assertRedirect(route('admin.pesan-program.index'));

        $this->assertSame('paid_full', $order->fresh()->status);
    }

    public function test_promote_to_alumni_tetap_menandai_pendaftar(): void
    {
        Role::findOrCreate('alumni');
        $order = $this->pesanan(['status' => 'paid_full']);

        $this->actingAs($this->admin())
            ->postJson(route('admin.pesan-program.promote-to-alumni', $order->id))
            ->assertOk()
            ->assertJson(['success' => true]);

        $order = $order->fresh();
        $this->assertTrue((bool) $order->is_alumni);
        $this->assertNotNull($order->alumni_user_id);
    }

    public function test_tandai_cashback_ditransfer_tetap_tersimpan(): void
    {
        $referral = ReferralCode::create([
            'code' => 'ALUMNI1', 'type' => 'cashback', 'name' => 'Alumni', 'value' => 10,
            'is_percentage' => true, 'is_active' => true, 'used_count' => 0,
            'created_by' => $this->admin()->id,
        ]);
        $order = $this->pesanan(['referral_code_id' => $referral->id, 'cashback_amount' => 5000]);

        $this->actingAs($this->admin())
            ->postJson(route('admin.cashback-report.mark-transferred', $order->id))
            ->assertOk()
            ->assertJson(['success' => true]);

        $order = $order->fresh();
        $this->assertTrue((bool) $order->cashback_transferred);
        $this->assertNotNull($order->cashback_transferred_at);
    }

    public function test_lead_fb_tersimpan_dan_admin_bisa_toggle_status(): void
    {
        // fbads_id harus iklan yang ada (R16: exists:fb_ads,id).
        $iklan = \App\Models\FbAds::create([
            'title' => 'Iklan Uji', 'price' => 1000, 'image' => 'x.jpg', 'pixels' => '123', 'link' => 'iklan-uji',
        ]);
        $this->postJson(route('meta.store'), [
            'phone' => '+628123456789', 'fbads_id' => $iklan->id, 'name' => 'Lead Uji',
            'institution' => 'PT Uji', 'status' => 'check',
        ])->assertOk()->assertJson(['success' => true]);

        $lead = FbMessage::firstOrFail();
        $this->assertSame('uncheck', $lead->status);
        $this->assertSame('+628123456789', $lead->no_tlp);

        $this->actingAs($this->admin())
            ->postJson(route('admin.fbMessage.update-status', $lead->id))
            ->assertOk();
        $this->assertSame('check', $lead->fresh()->status);
    }

    public function test_daftar_sertifikasi_memakai_user_dan_status_dari_server(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $schemaId = DB::table('schemas')->insertGetId([
            'jenis' => 'KKNI', 'nomor' => '1', 'judul' => 'Skema Uji',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($user)->post(route('daftar.sertifikasi'), [
            'schema_id' => $schemaId,
            'tujuan' => 'Sertifikasi',
            'user_id' => $other->id,
            'status' => 'lulus',
        ])->assertRedirect('dashboard');

        $data = DataSertifikasi::firstOrFail();
        $this->assertSame($user->id, $data->user_id);
        $this->assertSame('daftar', $data->status);
        $this->assertSame('Sertifikasi', $data->tujuan);
    }

    public function test_social_account_dibuat_lewat_relasi_dengan_user_id_dari_relasi(): void
    {
        $user = User::factory()->create();

        $akun = $user->socialAccounts()->create(['provider_id' => 'g-123', 'provider_name' => 'google']);

        $this->assertSame($user->id, $akun->fresh()->user_id);
        $this->assertSame('g-123', $akun->provider_id);
    }
}
