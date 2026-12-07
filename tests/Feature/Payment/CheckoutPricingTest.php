<?php

namespace Tests\Feature\Payment;

use App\Models\PesanProgram;
use App\Models\Program;
use App\Models\ProgramSchedule;
use App\Models\PromoCode;
use App\Models\ReferralCode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Validator as BaseValidator;
use Midtrans\Config as MidtransConfig;
use Midtrans\MT_Tests;
use Tests\TestCase;

require_once __DIR__.'/../../Support/MT_Tests.php';

/**
 * TUGAS S1-a — karakterisasi alur checkout (POST pesan.program.store).
 *
 * Nilai yang diharapkan DIHITUNG TANGAN dari aturan bisnis, bukan disalin dari
 * keluaran kode. Test ini ditulis dan dijalankan terhadap kode LAMA (PageController)
 * sebelum refactor, lalu dijalankan lagi tanpa diubah setelah refactor.
 *
 * Aturan yang dikunci:
 *  - FULL = harga program; DP = harga_dp bila > 100, selain itu jatuh ke harga penuh.
 *  - Biaya admin dihitung dari harga SETELAH diskon: flat (bank_transfer) atau persen dari total bayar (qris).
 *  - Kode promo/referral hanya berlaku untuk FULL; di DP diabaikan.
 *  - Promo = diskon (harga turun); referral = cashback (harga tetap, cashback_amount terisi).
 *  - Total ke Midtrans = harga setelah diskon + biaya admin.
 */
class CheckoutPricingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['tracking.meta_pixel.enabled' => false]); // kontrak: meta = null saat pixel mati, tak bergantung env shell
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

        MT_Tests::$stubHttp = true;
        MT_Tests::$stubHttpStatus = 201;
        MT_Tests::$stubHttpResponse = json_encode(['token' => 'snap-token-uji', 'redirect_url' => 'https://example.test/pay']);
    }

    protected function tearDown(): void
    {
        MT_Tests::reset();
        parent::tearDown();
    }

    // ---- helpers -----------------------------------------------------------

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
            'code' => 'HEMAT10', 'name' => 'Hemat', 'value' => 10, 'is_percentage' => true,
            'is_active' => true, 'max_usage' => null, 'used_count' => 0,
            'created_by' => User::factory()->create()->id,
        ], $atribut));
    }

    private function referral(array $atribut = []): ReferralCode
    {
        return ReferralCode::create(array_merge([
            'code' => 'REFA', 'type' => 'cashback', 'name' => 'Ref', 'value' => 5, 'is_percentage' => true,
            'is_active' => true, 'max_usage' => null, 'used_count' => 0,
            'created_by' => User::factory()->create()->id,
        ], $atribut));
    }

    /** Kirim pesanan lalu kembalikan [pesanan, parameter yang dikirim ke Midtrans Snap]. */
    private function pesan(array $data): array
    {
        $this->postJson(route('pesan.program.store'), $data)->assertOk()->assertJson(['success' => true, 'snap_token' => 'snap-token-uji']);

        $order = PesanProgram::firstOrFail();
        $snap = MT_Tests::$lastHttpRequest['data_hash'];

        return [$order, $snap];
    }

    private function assertTagihan(PesanProgram $order, array $snap, $harga, $adminFee, $total, string $status): void
    {
        $this->assertEquals($harga, $order->harga, 'harga');
        $this->assertEquals($adminFee, $order->admin_fee, 'admin_fee');
        $this->assertSame($status, $order->status);
        $this->assertEquals($total, $snap['transaction_details']['gross_amount'], 'gross_amount Midtrans');
        $this->assertSame((string) $order->uuid, (string) $snap['transaction_details']['order_id']);
        $this->assertSame((string) $order->uuid, (string) $order->order_id);
        $this->assertEquals($harga, $snap['item_details'][0]['price']);
        $this->assertEquals($adminFee, $snap['item_details'][1]['price']);
        $this->assertSame('ADMIN_FEE', $snap['item_details'][1]['id']);
    }

    // ---- harga, DP, biaya admin ---------------------------------------------

    public function test_full_bank_transfer(): void
    {
        [$program, $schedule] = $this->program();
        [$order, $snap] = $this->pesan($this->payload($program, $schedule));

        $this->assertTagihan($order, $snap, 1000000, 4440, 1004440, 'process_full');
        $this->assertSame(['bank_transfer'], $snap['enabled_payments']);
        $this->assertEquals(0, $order->discount_amount);
        $this->assertEquals(0, $order->cashback_amount);
        $this->assertNull($order->promo_code_id);
        $this->assertNull($order->referral_code_id);
        $this->assertSame('bank_transfer', $order->payment_method);
    }

    public function test_full_qris_biaya_admin_persen_dibulatkan_ke_atas(): void
    {
        [$program, $schedule] = $this->program();
        [$order, $snap] = $this->pesan($this->payload($program, $schedule, ['payment_method' => 'qris']));

        // r = 0,007 x 1,11 = 0,00777; ceil(1.000.000 x r / (1 - r)) = ceil(7.830,85) = 7.831
        $this->assertTagihan($order, $snap, 1000000, 7831, 1007831, 'process_full');
        $this->assertSame(['other_qris'], $snap['enabled_payments']);
    }

    public function test_biaya_admin_persen_pecahan_dibulatkan_ke_atas(): void
    {
        [$program, $schedule] = $this->program(['harga' => 1000001]);
        [$order, $snap] = $this->pesan($this->payload($program, $schedule, ['payment_method' => 'qris']));

        // ceil(1.000.001 x r / (1 - r)) = ceil(7.830,85) = 7.831
        $this->assertTagihan($order, $snap, 1000001, 7831, 1007832, 'process_full');
    }

    public function test_dp_bank_transfer(): void
    {
        [$program, $schedule] = $this->program();
        [$order, $snap] = $this->pesan($this->payload($program, $schedule, ['harga' => 'DP']));

        $this->assertTagihan($order, $snap, 300000, 4440, 304440, 'process_dp');
    }

    public function test_dp_qris_biaya_admin_dari_nominal_dp(): void
    {
        [$program, $schedule] = $this->program();
        [$order, $snap] = $this->pesan($this->payload($program, $schedule, ['harga' => 'DP', 'payment_method' => 'qris']));

        // ceil(300.000 x r / (1 - r)) = ceil(2.349,26) = 2.350
        $this->assertTagihan($order, $snap, 300000, 2350, 302350, 'process_dp');
    }

    public function test_dp_tidak_tersedia_bila_harga_dp_100_atau_kurang_maka_jadi_full(): void
    {
        foreach ([0, 100] as $dp) {
            PesanProgram::query()->delete();
            [$program, $schedule] = $this->program(['harga_dp' => $dp, 'slug' => "p-$dp", 'link' => "p-$dp"]);
            [$order, $snap] = $this->pesan($this->payload($program, $schedule, ['harga' => 'DP']));

            $this->assertTagihan($order, $snap, 1000000, 4440, 1004440, 'process_full');
        }
    }

    public function test_dp_dengan_harga_dp_101_tetap_dp(): void
    {
        [$program, $schedule] = $this->program(['harga_dp' => 101]);
        [$order, $snap] = $this->pesan($this->payload($program, $schedule, ['harga' => 'DP']));

        $this->assertTagihan($order, $snap, 101, 4440, 4541, 'process_dp');
    }

    // ---- kode promo (diskon) -----------------------------------------------

    public function test_promo_persen_menurunkan_harga(): void
    {
        [$program, $schedule] = $this->program();
        $promo = $this->promo();
        [$order, $snap] = $this->pesan($this->payload($program, $schedule, ['promo_code' => 'HEMAT10', 'promo_code_id' => $promo->id]));

        $this->assertTagihan($order, $snap, 900000, 4440, 904440, 'process_full');
        $this->assertEquals(100000, $order->discount_amount);
        $this->assertSame($promo->id, $order->promo_code_id);
        $this->assertNull($order->referral_code_id);
        $this->assertEquals(0, $order->cashback_amount);
    }

    public function test_promo_nominal_menurunkan_harga(): void
    {
        [$program, $schedule] = $this->program();
        $promo = $this->promo(['value' => 150000, 'is_percentage' => false]);
        [$order, $snap] = $this->pesan($this->payload($program, $schedule, ['promo_code' => 'HEMAT10', 'promo_code_id' => $promo->id]));

        $this->assertTagihan($order, $snap, 850000, 4440, 854440, 'process_full');
        $this->assertEquals(150000, $order->discount_amount);
    }

    public function test_promo_nominal_melebihi_harga_dibatasi_sampai_harga_nol(): void
    {
        [$program, $schedule] = $this->program();
        $promo = $this->promo(['value' => 2000000, 'is_percentage' => false]);

        $this->postJson(route('pesan.program.store'), $this->payload($program, $schedule, ['promo_code' => 'HEMAT10', 'promo_code_id' => $promo->id]))
            ->assertOk()->assertJson(['success' => true, 'free' => true]);

        // diskon dibatasi sebesar harga; total Rp0 -> tanpa biaya admin, langsung lunas, tanpa Snap
        // (alur lengkapnya dikunci di Checkout\FreeRegistrationTest)
        $order = PesanProgram::firstOrFail();
        $this->assertEquals(0, $order->harga);
        $this->assertEquals(0, $order->admin_fee);
        $this->assertSame('paid_full', $order->status);
        $this->assertEquals(1000000, $order->discount_amount);
        $this->assertNull(MT_Tests::$lastHttpRequest);
    }

    public function test_biaya_admin_qris_dihitung_dari_harga_setelah_diskon(): void
    {
        [$program, $schedule] = $this->program();
        $promo = $this->promo();
        [$order, $snap] = $this->pesan($this->payload($program, $schedule, [
            'payment_method' => 'qris', 'promo_code' => 'HEMAT10', 'promo_code_id' => $promo->id,
        ]));

        // admin dihitung dari 900.000 (setelah diskon): ceil(7.047,76) = 7.048, sama dengan form;
        // total = 900.000 + 7.048 = gross_amount Snap
        $this->assertTagihan($order, $snap, 900000, 7048, 907048, 'process_full');
    }

    public function test_diskon_persen_pecahan_dibulatkan_ke_atas(): void
    {
        [$program, $schedule] = $this->program(['harga' => 999999]);
        $promo = $this->promo(['value' => 12.5]);
        [$order, $snap] = $this->pesan($this->payload($program, $schedule, ['promo_code' => 'HEMAT10', 'promo_code_id' => $promo->id]));

        // diskon = ceil(124.999,875) = 125.000; harga = 874.999
        $this->assertEquals(125000, $order->discount_amount);
        $this->assertTagihan($order, $snap, 874999, 4440, 879439, 'process_full');
    }

    public function test_promo_diabaikan_pada_pembayaran_dp(): void
    {
        [$program, $schedule] = $this->program();
        $promo = $this->promo();
        [$order, $snap] = $this->pesan($this->payload($program, $schedule, [
            'harga' => 'DP', 'promo_code' => 'HEMAT10', 'promo_code_id' => $promo->id,
        ]));

        $this->assertTagihan($order, $snap, 300000, 4440, 304440, 'process_dp');
        $this->assertNull($order->promo_code_id);
        $this->assertEquals(0, $order->discount_amount);
    }

    public function test_promo_dp_yang_jatuh_ke_full_karena_harga_dp_kecil_tetap_berlaku(): void
    {
        [$program, $schedule] = $this->program(['harga_dp' => 50]);
        $promo = $this->promo();
        [$order, $snap] = $this->pesan($this->payload($program, $schedule, [
            'harga' => 'DP', 'promo_code' => 'HEMAT10', 'promo_code_id' => $promo->id,
        ]));

        $this->assertTagihan($order, $snap, 900000, 4440, 904440, 'process_full');
        $this->assertSame($promo->id, $order->promo_code_id);
    }

    public function test_promo_global_berlaku_untuk_semua_program(): void
    {
        [$program, $schedule] = $this->program();
        $promo = $this->promo(); // tidak di-link ke program mana pun = global
        $this->assertSame(0, $promo->programs()->count());
        [$order] = $this->pesan($this->payload($program, $schedule, ['promo_code' => 'HEMAT10', 'promo_code_id' => $promo->id]));

        $this->assertSame($promo->id, $order->promo_code_id);
    }

    public function test_promo_khusus_program_lain_ditolak(): void
    {
        [$program, $schedule] = $this->program();
        [$lain] = $this->program(['slug' => 'lain', 'link' => 'lain']);
        $promo = $this->promo();
        $promo->programs()->attach($lain->id);

        $this->postJson(route('pesan.program.store'), $this->payload($program, $schedule, ['promo_code' => 'HEMAT10', 'promo_code_id' => $promo->id]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['promo_code' => 'Kode ini tidak berlaku untuk program ini.']);
        $this->assertSame(0, PesanProgram::count());
    }

    public function test_promo_khusus_program_ini_diterima(): void
    {
        [$program, $schedule] = $this->program();
        $promo = $this->promo();
        $promo->programs()->attach($program->id);
        [$order] = $this->pesan($this->payload($program, $schedule, ['promo_code' => 'HEMAT10', 'promo_code_id' => $promo->id]));

        $this->assertSame($promo->id, $order->promo_code_id);
    }

    public function test_teks_kode_tidak_cocok_dengan_id_ditolak(): void
    {
        [$program, $schedule] = $this->program();
        $promo = $this->promo();

        $this->postJson(route('pesan.program.store'), $this->payload($program, $schedule, ['promo_code' => 'SALAH', 'promo_code_id' => $promo->id]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['promo_code' => 'Kode promo tidak valid, silakan terapkan ulang.']);
        $this->assertSame(0, PesanProgram::count());
    }

    public function test_teks_kode_tidak_peka_huruf_besar_kecil_dan_spasi(): void
    {
        [$program, $schedule] = $this->program();
        $promo = $this->promo();
        [$order] = $this->pesan($this->payload($program, $schedule, ['promo_code' => '  hemat10 ', 'promo_code_id' => $promo->id]));

        $this->assertSame($promo->id, $order->promo_code_id);
    }

    public function test_promo_kedaluwarsa_ditolak(): void
    {
        [$program, $schedule] = $this->program();
        $promo = $this->promo(['expired_at' => now()->subDay()]);

        $this->postJson(route('pesan.program.store'), $this->payload($program, $schedule, ['promo_code' => 'HEMAT10', 'promo_code_id' => $promo->id]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['promo_code']);
        $this->assertSame(0, PesanProgram::count());
    }

    // ---- referral (cashback) -------------------------------------------------

    public function test_referral_memberi_cashback_tanpa_mengubah_harga(): void
    {
        [$program, $schedule] = $this->program();
        $referral = $this->referral();
        [$order, $snap] = $this->pesan($this->payload($program, $schedule, ['promo_code' => 'REFA', 'referral_code_id' => $referral->id]));

        $this->assertTagihan($order, $snap, 1000000, 4440, 1004440, 'process_full');
        $this->assertEquals(50000, $order->cashback_amount);
        $this->assertEquals(0, $order->discount_amount);
        $this->assertSame($referral->id, $order->referral_code_id);
        $this->assertNull($order->promo_code_id);
    }

    public function test_referral_nominal_cashback_dibatasi_sebesar_harga(): void
    {
        [$program, $schedule] = $this->program();
        $referral = $this->referral(['value' => 2000000, 'is_percentage' => false]);
        [$order] = $this->pesan($this->payload($program, $schedule, ['promo_code' => 'REFA', 'referral_code_id' => $referral->id]));

        $this->assertEquals(1000000, $order->cashback_amount);
    }

    public function test_referral_diabaikan_pada_dp(): void
    {
        [$program, $schedule] = $this->program();
        $referral = $this->referral();
        [$order] = $this->pesan($this->payload($program, $schedule, ['harga' => 'DP', 'promo_code' => 'REFA', 'referral_code_id' => $referral->id]));

        $this->assertNull($order->referral_code_id);
        $this->assertEquals(0, $order->cashback_amount);
    }

    public function test_referral_dengan_teks_salah_ditolak(): void
    {
        [$program, $schedule] = $this->program();
        $referral = $this->referral();

        $this->postJson(route('pesan.program.store'), $this->payload($program, $schedule, ['promo_code' => 'SALAH', 'referral_code_id' => $referral->id]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['promo_code' => 'Kode referral tidak valid, silakan terapkan ulang.']);
    }

    public function test_id_kode_tidak_ada_ditolak(): void
    {
        [$program, $schedule] = $this->program();

        $this->postJson(route('pesan.program.store'), $this->payload($program, $schedule, ['promo_code' => 'HEMAT10', 'promo_code_id' => 9999]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['promo_code' => 'Kode promo tidak valid, silakan terapkan ulang.']);
    }

    // ---- payload Midtrans & data pendaftar -----------------------------------

    public function test_parameter_snap_memuat_data_pendaftar_dan_item(): void
    {
        [$program, $schedule] = $this->program(['title' => 'Pelatihan Panjang Sekali Untuk Menguji Pemotongan Nama Item']);
        [$order, $snap] = $this->pesan($this->payload($program, $schedule));

        $this->assertSame('Peserta Uji', $snap['customer_details']['first_name']);
        $this->assertSame('081234567890', $snap['customer_details']['phone']);
        $this->assertSame('peserta@gmail.com', $snap['customer_details']['email']);
        $this->assertSame('Jl. Uji KTP', $snap['customer_details']['billing_address']['address']);
        $this->assertEquals($program->id, $snap['item_details'][0]['id']);
        $this->assertEquals(1, $snap['item_details'][0]['quantity']);
        $this->assertSame('Biaya Layanan', $snap['item_details'][1]['name']);
        // nama item = judul + tanggal mulai, dipotong 50 karakter
        $this->assertSame(substr('Pelatihan Panjang Sekali Untuk Menguji Pemotongan Nama Item - 15 Mar 2027', 0, 50), $snap['item_details'][0]['name']);
        $this->assertSame(50, strlen($snap['item_details'][0]['name']));
    }

    public function test_pesanan_tersimpan_dengan_data_pendaftar_dan_snap_token(): void
    {
        [$program, $schedule] = $this->program();
        [$order] = $this->pesan($this->payload($program, $schedule));

        $this->assertSame('Peserta Uji', $order->nama);
        $this->assertSame('peserta@gmail.com', $order->email);
        $this->assertSame($program->id, (int) $order->id_program);
        $this->assertSame($schedule->id, (int) $order->program_schedule_id);
        $this->assertSame('snap-token-uji', $order->snap_token);
    }

    public function test_respons_ajax_berisi_url_pembayaran(): void
    {
        [$program, $schedule] = $this->program();
        $res = $this->postJson(route('pesan.program.store'), $this->payload($program, $schedule))->assertOk();

        $order = PesanProgram::firstOrFail();
        $res->assertExactJson([
            'success' => true,
            'snap_token' => 'snap-token-uji',
            'redirect_url' => route('pay.program', $order->uuid),
            'order_id' => $order->uuid,
            'meta' => null, // pixel Meta mati di test (META_PIXEL_ENABLED=false)
        ]);
    }

    public function test_tanpa_ajax_redirect_ke_halaman_pembayaran(): void
    {
        [$program, $schedule] = $this->program();

        $res = $this->post(route('pesan.program.store'), $this->payload($program, $schedule));

        $order = PesanProgram::firstOrFail();
        $res->assertRedirect(route('pay.program', $order->uuid))->assertSessionHas('status', 'success');
    }

    // ---- validasi & 404 -----------------------------------------------------

    public function test_field_wajib_dan_nilai_tidak_valid_ditolak(): void
    {
        [$program, $schedule] = $this->program();
        $valid = $this->payload($program, $schedule);

        foreach (['nama', 'email', 'no_hp', 'tempat_lahir', 'tgl_lahir', 'jenis_kelamin', 'profesi', 'instansi',
            'alamat_ktp', 'alamat_domisili', 'pendidikan', 'nama_sekolah', 'id_program', 'program_schedule_id', 'harga', 'payment_method'] as $field) {
            $data = $valid;
            unset($data[$field]);
            $this->postJson(route('pesan.program.store'), $data)->assertStatus(422)->assertJsonValidationErrors([$field]);
        }

        $this->postJson(route('pesan.program.store'), array_merge($valid, ['harga' => 'SEPARUH']))->assertStatus(422)->assertJsonValidationErrors(['harga']);
        $this->postJson(route('pesan.program.store'), array_merge($valid, ['payment_method' => 'kartu_kredit']))->assertStatus(422)->assertJsonValidationErrors(['payment_method']);
        $this->postJson(route('pesan.program.store'), array_merge($valid, ['email' => 'bukan-email']))->assertStatus(422)->assertJsonValidationErrors(['email']);
        $this->postJson(route('pesan.program.store'), array_merge($valid, ['id_program' => 9999]))->assertStatus(422)->assertJsonValidationErrors(['id_program']);
        $this->assertSame(0, PesanProgram::count());
    }

    public function test_jadwal_tidak_open_atau_bukan_milik_program_menghasilkan_404(): void
    {
        [$program, $schedule] = $this->program();
        [$lain, $jadwalLain] = $this->program(['slug' => 'lain', 'link' => 'lain']);

        $schedule->update(['status' => 'closed']);
        $this->postJson(route('pesan.program.store'), $this->payload($program, $schedule))->assertNotFound();

        $schedule->update(['status' => 'open']);
        $this->postJson(route('pesan.program.store'), $this->payload($program, $jadwalLain))->assertNotFound();
        $this->assertSame(0, PesanProgram::count());
    }

    public function test_kolom_sensitif_dari_request_tidak_dipercaya(): void
    {
        [$program, $schedule] = $this->program();
        [$order] = $this->pesan($this->payload($program, $schedule, [
            'status' => 'paid_full', 'harga_final' => 1, 'admin_fee' => 0, 'discount_amount' => 999999, 'cashback_amount' => 999999, 'snap_token' => 'palsu',
        ]));

        $this->assertSame('process_full', $order->status);
        $this->assertEquals(4440, $order->admin_fee);
        $this->assertEquals(0, $order->discount_amount);
        $this->assertEquals(0, $order->cashback_amount);
        $this->assertSame('snap-token-uji', $order->snap_token);
    }
}
