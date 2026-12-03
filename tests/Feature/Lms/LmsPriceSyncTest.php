<?php

namespace Tests\Feature\Lms;

use App\Models\PesanProgram;
use App\Models\Program;
use App\Models\ProgramSchedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Validator as BaseValidator;
use Midtrans\Config as MidtransConfig;
use Midtrans\MT_Tests;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

require_once __DIR__.'/../../Support/MT_Tests.php';

/**
 * PR #20: harga program dari LMS tidak boleh pernah di-default ke Rp0.
 * Rp0 berarti gratis (langsung lunas tanpa bayar), jadi hanya boleh bila LMS
 * mengirim angka 0 secara eksplisit.
 */
class LmsPriceSyncTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'lms-webhook-secret-uji';

    private const URL = '/api/webhooks/lms/course-update';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.lms.webhook_secret' => self::SECRET, 'midtrans.server_key' => 'SB-Mid-server-TEST']);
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

    private function webhook(string $event, array $course)
    {
        $body = json_encode(['event' => $event, 'course' => $course]);
        $timestamp = (string) time();

        return $this->call('POST', self::URL, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_LMS_TIMESTAMP' => $timestamp,
            'HTTP_X_LMS_SIGNATURE' => hash_hmac('sha256', $timestamp.'.'.$body, self::SECRET),
        ], $body);
    }

    private function course(array $extra = []): array
    {
        return array_merge(['id' => 501, 'title' => 'Kursus LMS Uji', 'status' => 'published'], $extra);
    }

    private function payload(Program $program, ProgramSchedule $schedule): array
    {
        return [
            'nama' => 'Peserta Uji', 'email' => 'peserta@gmail.com', 'no_hp' => '081234567890',
            'tempat_lahir' => 'Yogyakarta', 'tgl_lahir' => '1995-01-01', 'jenis_kelamin' => 'L',
            'profesi' => 'Guru', 'instansi' => 'SMA 1', 'alamat_ktp' => 'Jl. Uji KTP', 'alamat_domisili' => 'Jl. Uji',
            'pendidikan' => 'S1', 'nama_sekolah' => 'UGM',
            'id_program' => $program->id, 'program_schedule_id' => $schedule->id,
            'harga' => 'FULL', 'payment_method' => 'bank_transfer',
        ];
    }

    public static function hargaTidakValid(): array
    {
        return [
            'null' => [null],
            'string kosong' => [''],
            'spasi' => ['   '],
            'bukan angka' => ['gratis'],
            'array' => [[]],
            'boolean' => [false],
            'negatif' => [-5000],
        ];
    }

    // ---- course.created ---------------------------------------------------------

    public function test_course_created_tanpa_kunci_price_menyimpan_harga_null_bukan_nol(): void
    {
        $this->webhook('course.created', $this->course())->assertStatus(201);

        $this->assertNull(Program::where('lms_course_id', 501)->firstOrFail()->harga);
    }

    #[DataProvider('hargaTidakValid')]
    public function test_course_created_dengan_price_kosong_atau_tidak_valid_menyimpan_null($price): void
    {
        $this->webhook('course.created', $this->course(['price' => $price]))->assertStatus(201);

        $this->assertNull(Program::where('lms_course_id', 501)->firstOrFail()->harga);
    }

    public function test_pendaftaran_ke_program_lms_tanpa_harga_ditolak_bukan_lunas(): void
    {
        $this->webhook('course.created', $this->course())->assertStatus(201);
        $program = Program::where('lms_course_id', 501)->firstOrFail();
        $schedule = $program->schedules()->firstOrFail();

        // Eksploit: sebelum fix harga = 0 sehingga pendaftar langsung "paid_full" tanpa bayar.
        $this->postJson(route('pesan.program.store'), $this->payload($program, $schedule))
            ->assertStatus(422)->assertJsonValidationErrors(['harga']);

        $this->assertSame(0, PesanProgram::count());
        $this->assertNull(MT_Tests::$lastHttpRequest, 'Snap tidak boleh dipanggil');
    }

    public function test_course_created_dengan_price_nol_eksplisit_tetap_gratis(): void
    {
        foreach ([[601, 0], [602, '0'], [603, 0.0], [604, '0.00']] as [$id, $price]) {
            $this->webhook('course.created', $this->course(['id' => $id, 'title' => "Gratis $id", 'price' => $price]))->assertStatus(201);

            $harga = Program::where('lms_course_id', $id)->firstOrFail()->harga;
            $this->assertNotNull($harga, 'price 0 eksplisit harus tersimpan 0, bukan null');
            $this->assertEquals(0, $harga);
        }

        $program = Program::where('lms_course_id', 601)->firstOrFail();
        $this->postJson(route('pesan.program.store'), $this->payload($program, $program->schedules()->firstOrFail()))
            ->assertOk()->assertJson(['success' => true, 'free' => true]);

        $this->assertSame('paid_full', PesanProgram::firstOrFail()->status);
    }

    public function test_course_created_dengan_price_angka_tersimpan(): void
    {
        $this->webhook('course.created', $this->course(['id' => 701, 'title' => 'A', 'price' => 250000]))->assertStatus(201);
        $this->webhook('course.created', $this->course(['id' => 702, 'title' => 'B', 'price' => '150000.50']))->assertStatus(201);

        $this->assertEquals(250000, Program::where('lms_course_id', 701)->firstOrFail()->harga);
        $this->assertEquals(150000.5, Program::where('lms_course_id', 702)->firstOrFail()->harga);
    }

    public static function hargaDiLuarKapasitasKolom(): array
    {
        return [
            'positif kecil string' => ['0.001'],
            'positif kecil float' => [0.004],
            'positif kecil notasi ilmiah' => ['1e-9'],
            'terlalu besar float' => [1.0e30],
            'terlalu besar string' => ['1e30'],
            'tepat batas atas kolom' => [1000000000000],
        ];
    }

    #[DataProvider('hargaDiLuarKapasitasKolom')]
    public function test_course_created_dengan_harga_positif_yang_dibulatkan_jadi_nol_atau_terlalu_besar_menyimpan_null($price): void
    {
        // Eksploit: di MySQL decimal(14,2) membulatkan 0.001 menjadi 0.00 (gratis, langsung lunas),
        // dan 1e30 membuat INSERT gagal (500). Keduanya harus dianggap harga tidak valid (NULL).
        $this->webhook('course.created', $this->course(['price' => $price]))->assertStatus(201);

        $this->assertNull(Program::where('lms_course_id', 501)->firstOrFail()->harga);
    }

    #[DataProvider('hargaDiLuarKapasitasKolom')]
    public function test_course_updated_dengan_harga_di_luar_kapasitas_tidak_menimpa_harga_lama($price): void
    {
        $program = $this->programBerharga();

        $this->webhook('course.updated', $this->course(['price' => $price]))->assertOk();

        $this->assertEquals(400000, $program->fresh()->harga);
    }

    public function test_harga_dibulatkan_ke_dua_desimal_dan_batas_atas_masih_diterima(): void
    {
        $this->webhook('course.created', $this->course(['id' => 801, 'title' => 'C', 'price' => '150000.456']))->assertStatus(201);
        $this->webhook('course.created', $this->course(['id' => 802, 'title' => 'D', 'price' => '0.005']))->assertStatus(201);
        $this->webhook('course.created', $this->course(['id' => 803, 'title' => 'E', 'price' => 999999999999.99]))->assertStatus(201);

        $this->assertEquals(150000.46, Program::where('lms_course_id', 801)->firstOrFail()->harga);
        $this->assertEquals(0.01, Program::where('lms_course_id', 802)->firstOrFail()->harga);
        $this->assertEquals(999999999999.99, Program::where('lms_course_id', 803)->firstOrFail()->harga);
    }

    // ---- course.updated ---------------------------------------------------------

    private function programBerharga(int $harga = 400000): Program
    {
        return Program::create([
            'title' => 'Kursus LMS Uji', 'slug' => 'kursus-lms-uji', 'link' => 'kursus-lms-uji', 'content' => 'c',
            'harga' => $harga, 'harga_dp' => 0, 'status' => 'active', 'lms_course_id' => 501,
        ]);
    }

    #[DataProvider('hargaTidakValid')]
    public function test_course_updated_tanpa_harga_valid_tidak_menimpa_harga_lama($price): void
    {
        $program = $this->programBerharga();

        $this->webhook('course.updated', $this->course(['price' => $price]))->assertOk();

        $this->assertEquals(400000, $program->fresh()->harga);
    }

    public function test_course_updated_tanpa_kunci_price_tidak_menimpa_harga_lama(): void
    {
        $program = $this->programBerharga();

        $this->webhook('course.updated', $this->course(['status' => 'draft']))->assertOk();

        $fresh = $program->fresh();
        $this->assertEquals(400000, $fresh->harga);
        $this->assertSame('inactive', $fresh->status);
    }

    public function test_course_updated_dengan_harga_baru_dan_nol_eksplisit_diterapkan(): void
    {
        $program = $this->programBerharga();

        $this->webhook('course.updated', $this->course(['price' => 500000]))->assertOk();
        $this->assertEquals(500000, $program->fresh()->harga);

        $this->webhook('course.updated', $this->course(['price' => 0]))->assertOk();
        $this->assertNotNull($program->fresh()->harga);
        $this->assertEquals(0, $program->fresh()->harga);
    }

    public function test_course_updated_tanpa_harga_membiarkan_program_null_tetap_null_lalu_terisi(): void
    {
        $program = $this->programBerharga();
        $program->forceFill(['harga' => null])->save();

        $this->webhook('course.updated', $this->course())->assertOk();
        $this->assertNull($program->fresh()->harga);

        $this->webhook('course.updated', $this->course(['price' => 300000]))->assertOk();
        $this->assertEquals(300000, $program->fresh()->harga);
    }

    public function test_course_updated_untuk_course_baru_tanpa_harga_membuat_program_null(): void
    {
        $this->webhook('course.updated', $this->course())->assertStatus(201);

        $this->assertNull(Program::where('lms_course_id', 501)->firstOrFail()->harga);
    }

    // ---- tampilan program berharga NULL tidak rusak ----------------------------

    public function test_halaman_publik_program_berharga_null_tidak_error_dan_tidak_menampilkan_rp_nol(): void
    {
        $this->webhook('course.created', $this->course(['title' => 'Kursus Tanpa Harga']))->assertStatus(201);
        $program = Program::where('lms_course_id', 501)->firstOrFail();

        $form = $this->get(route('mendaftar.program', $program->link))->assertOk();
        // Ringkasan biaya tidak boleh menampilkan harga/total Rp 0 (biaya layanan Rp 0 memang wajar)
        $form->assertSee('<span id="harga-program">Belum ditetapkan</span>', false);
        $form->assertSee('<span id="total-bayar">Belum ditetapkan</span>', false);
        // Harga kosong tidak boleh membuat sintaks JS rusak (const hargaFull = ;)
        $this->assertDoesNotMatchRegularExpression('/=\s*;/', $form->getContent());
        $form->assertSee('Harga program ini belum ditetapkan');

        $this->get(route('program.slug', $program->slug))->assertOk()->assertDontSee('Rp 0', false);
        $this->get(route('page.programs'))->assertOk()->assertSee('Kursus Tanpa Harga')->assertDontSee('Rp 0', false);
    }
}
