<?php

namespace Tests\Feature\Programs;

use App\Models\PesanProgram;
use App\Models\Program;
use App\Models\ProgramSchedule;
use App\Models\User;
use App\Services\Checkout\PricingService;
use App\Services\Payment\MidtransPaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Validator as BaseValidator;
use Midtrans\Config as MidtransConfig;
use Midtrans\MT_Tests;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

require_once __DIR__.'/../../Support/MT_Tests.php';

/**
 * BL-1b: program gratis (harga 0) tampil sebagai "Gratis", tidak menawarkan DP (form dan server),
 * harga_dp otomatis 0 saat admin menyimpan harga 0; harga yang dibulatkan jadi 0.00 ditolak; program
 * berharga negatif di database ditampilkan sebagai "Belum ditetapkan" dan form daftarnya dikunci.
 */
class ProgramGratisTest extends TestCase
{
    use RefreshDatabase;

    private const SERVER_KEY = 'SB-Mid-server-TEST';

    private User $admin;

    private string $publicDir;

    protected function setUp(): void
    {
        parent::setUp();
        config(['midtrans.server_key' => self::SERVER_KEY, 'services.lms.url' => null, 'services.lms.api_key' => null]);
        MidtransConfig::$serverKey = self::SERVER_KEY;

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

        $this->publicDir = sys_get_temp_dir().'/program-gratis-test-'.bin2hex(random_bytes(6));
        File::makeDirectory($this->publicDir, 0755, true);
        $this->app->usePublicPath($this->publicDir);
        Storage::fake('public');

        foreach (['super-admin', 'admin'] as $nama) {
            Role::findOrCreate($nama);
        }
        $this->admin = User::factory()->create();
        $this->admin->assignRole('admin');
    }

    protected function tearDown(): void
    {
        MT_Tests::reset();
        File::deleteDirectory($this->publicDir);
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

    // ---- label harga ------------------------------------------------------------

    public static function labelHarga(): array
    {
        return [
            'nol eksplisit = Gratis' => [0, 'Gratis'],
            'nol desimal = Gratis' => ['0.00', 'Gratis'],
            'positif' => [150000, 'Rp 150.000'],
            'NULL = belum ditetapkan' => [null, 'Belum ditetapkan'],
            'negatif = belum ditetapkan' => [-100000, 'Belum ditetapkan'],
        ];
    }

    #[DataProvider('labelHarga')]
    public function test_label_harga_program(mixed $harga, string $label): void
    {
        $this->assertSame($label, (new Program(['harga' => $harga]))->harga_label);
    }

    public function test_harga_js_negatif_menjadi_nol(): void
    {
        $this->assertEquals(0, (new Program(['harga' => -5]))->harga_js);
        $this->assertEquals(0, (new Program(['harga' => null]))->harga_js);
        $this->assertEquals(250000, (new Program(['harga' => 250000]))->harga_js);
    }

    // ---- halaman publik -----------------------------------------------------------

    public function test_detail_dan_katalog_menampilkan_gratis_bukan_rp_0(): void
    {
        $this->program(['harga' => 0, 'harga_dp' => 0]);

        $this->get(route('program.slug', 'program-uji'))->assertOk()->assertSee('Gratis')->assertDontSee('Rp 0');
        $this->get(route('page.programs'))->assertOk()->assertSee('Gratis')->assertDontSee('Rp 0');
    }

    public function test_form_daftar_program_gratis_tanpa_opsi_dp_dan_berlabel_gratis(): void
    {
        [$program] = $this->program(['harga' => 0, 'harga_dp' => 500000]);

        $this->get(route('mendaftar.program', $program->link))
            ->assertOk()
            ->assertSee('Gratis')
            ->assertDontSee('DP Down payment')
            ->assertDontSee('danger-outlined');
    }

    public function test_form_daftar_program_berbayar_tetap_menawarkan_dp(): void
    {
        [$program] = $this->program(['harga' => 1000000, 'harga_dp' => 300000]);

        $this->get(route('mendaftar.program', $program->link))
            ->assertOk()
            ->assertSee('DP Down payment')
            ->assertSee('Rp 1.000.000');
    }

    public function test_form_daftar_program_harga_negatif_dikunci_seperti_harga_null(): void
    {
        // Pixel aktif supaya nilai event Lead ikut tercetak di halaman
        config(['tracking.meta_pixel.enabled' => true, 'tracking.meta_pixel.pixel_id' => '1234567890']);
        [$negatif] = $this->program(['harga' => -100000, 'link' => 'negatif', 'slug' => 'negatif']);

        $this->get(route('mendaftar.program', $negatif->link))
            ->assertOk()
            ->assertSee('Belum ditetapkan')
            ->assertDontSee('Rp -100.000')
            ->assertDontSee('-100000', false)
            ->assertSee('pointer-events: none', false);
    }

    // ---- server: program gratis tidak pernah menagih DP ----------------------------

    public function test_server_program_gratis_dengan_pilihan_dp_tetap_lunas_gratis_bukan_tagihan_dp(): void
    {
        [$program, $schedule] = $this->program(['harga' => 0, 'harga_dp' => 500000]);

        $this->postJson(route('pesan.program.store'), $this->payload($program, $schedule, ['harga' => 'DP']))
            ->assertOk()->assertJson(['success' => true, 'free' => true]);

        $order = PesanProgram::firstOrFail();
        $this->assertSame('paid_full', $order->status);
        $this->assertEquals(0, $order->harga);
        $this->assertEquals(0, $order->admin_fee);
        $this->assertNull(MT_Tests::$lastHttpRequest, 'Snap tidak boleh dipanggil');
    }

    public function test_pricing_dp_pada_program_gratis_diperlakukan_full(): void
    {
        [$program] = $this->program(['harga' => 0, 'harga_dp' => 500000]);

        $quote = app(PricingService::class)->quote($program, 'DP', 'bank_transfer');

        $this->assertEquals(0, $quote->harga);
        $this->assertSame(MidtransPaymentService::STATUS_PROCESS_FULL, $quote->status);
    }

    public function test_pricing_dp_pada_program_berbayar_tidak_berubah(): void
    {
        [$program] = $this->program(['harga' => 1000000, 'harga_dp' => 300000]);

        $quote = app(PricingService::class)->quote($program, 'DP', 'bank_transfer');

        $this->assertEquals(300000, $quote->harga);
        $this->assertSame(MidtransPaymentService::STATUS_PROCESS_DP, $quote->status);
    }

    // ---- admin: harga 0 -> harga_dp 0, petunjuk, pembulatan ------------------------

    private function dataTambah(array $override = []): array
    {
        return array_merge([
            'title' => 'Pelatihan Gratis', 'harga' => 0, 'harga_dp' => 500000,
            'content' => '<p>Deskripsi</p>', 'status' => 'active',
            'image' => UploadedFile::fake()->image('sampul.jpg'),
        ], $override);
    }

    public function test_tambah_program_harga_nol_menyimpan_harga_dp_nol_walau_form_mengirim_default(): void
    {
        $this->actingAs($this->admin)
            ->post(route('admin.program.store'), $this->dataTambah())
            ->assertSessionHasNoErrors();

        $program = Program::firstOrFail();
        $this->assertEquals(0, $program->harga);
        $this->assertEquals(0, $program->harga_dp);
    }

    public function test_ubah_program_jadi_gratis_menyimpan_harga_dp_nol(): void
    {
        [$program] = $this->program(['harga' => 1000000, 'harga_dp' => 300000]);

        $this->actingAs($this->admin)
            ->put(route('admin.program.update', $program->id), [
                'title' => 'Judul Baru', 'harga' => 0, 'harga_dp' => 500000, 'content' => '<p>Baru</p>', 'status' => 'active',
            ])
            ->assertSessionHasNoErrors();

        $program->refresh();
        $this->assertEquals(0, $program->harga);
        $this->assertEquals(0, $program->harga_dp);
    }

    public function test_harga_berbayar_dengan_harga_dp_melebihi_harga_tetap_ditolak(): void
    {
        $this->actingAs($this->admin)
            ->post(route('admin.program.store'), $this->dataTambah(['harga' => 300000, 'harga_dp' => 500000]))
            ->assertSessionHasErrors('harga_dp');
    }

    public static function hargaPembulatanNol(): array
    {
        return [['0.001'], ['0.004'], [0.0049]];
    }

    #[DataProvider('hargaPembulatanNol')]
    public function test_harga_positif_yang_dibulatkan_jadi_nol_ditolak(mixed $harga): void
    {
        $this->actingAs($this->admin)
            ->post(route('admin.program.store'), $this->dataTambah(['harga' => $harga, 'harga_dp' => 0]))
            ->assertSessionHasErrors('harga');

        $this->assertSame(0, Program::count());
    }

    public function test_harga_batas_pembulatan_sah_dan_nol_tetap_sah(): void
    {
        $this->actingAs($this->admin)
            ->post(route('admin.program.store'), $this->dataTambah(['harga' => '0.01', 'harga_dp' => 0]))
            ->assertSessionHasNoErrors();

        $this->assertSame(1, Program::count());
    }

    public function test_form_admin_tambah_dan_ubah_memuat_petunjuk_program_gratis(): void
    {
        [$program] = $this->program();
        $petunjuk = 'Isi 0 untuk program gratis';

        $this->actingAs($this->admin)->get(route('admin.program.create'))->assertOk()->assertSee($petunjuk);
        $this->actingAs($this->admin)->get(route('admin.program.edit', $program->id))->assertOk()->assertSee($petunjuk);
    }
}
