<?php

namespace Tests\Feature\Tracking;

use App\Helpers\MetaPixelHelper;
use App\Models\FbAds;
use App\Models\PesanProgram;
use App\Models\Program;
use App\Models\ProgramSchedule;
use App\Models\PromoCode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Validator as BaseValidator;
use Midtrans\Config as MidtransConfig;
use Midtrans\MT_Tests;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

require_once __DIR__.'/../../Support/MT_Tests.php';

/**
 * MP-1.8 (PR-A Meta Pixel sisi browser): payload event pendaftaran/pembayaran dirakit di server,
 * Lead hanya setelah pendaftaran berhasil, nilai konversi bertipe angka, PageView tidak ganda,
 * dan saklar META_PIXEL_ENABLED mematikan semua jalur cetak.
 *
 * Catatan: JS callback Snap (onSuccess/onPending/onClose) tidak bisa diuji tanpa browser. Yang
 * diuji di sini adalah kontrak server -> JS (payload di respons/halaman) dan HTML yang dirender.
 */
class MetaPixelPendaftaranTest extends TestCase
{
    use RefreshDatabase;

    private const PIXEL = '123456789012345';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'tracking.meta_pixel.enabled' => true,
            'tracking.meta_pixel.pixel_id' => '',
            'tracking.meta_pixel.allow_non_production' => true,
            'midtrans.server_key' => 'SB-Mid-server-TEST',
        ]);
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

    // ---- bahan uji ---------------------------------------------------------------------------------

    /** @return array{0: Program, 1: ProgramSchedule} */
    private function program(array $atribut = []): array
    {
        $program = Program::create(array_merge([
            'title' => 'Program Uji', 'slug' => 'program-uji', 'link' => 'program-uji',
            'harga' => 1000000, 'harga_dp' => 300000, 'content' => 'c',
            'image' => 'i.jpg', 'rundown' => 'r.jpg', 'status' => 'active',
            'meta_pixel_id' => self::PIXEL,
        ], $atribut));
        $schedule = ProgramSchedule::create([
            'program_id' => $program->id,
            'start_time' => '2099-03-15 08:00:00', 'end_time' => '2099-03-16 16:00:00',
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

    private function promoGratis(): PromoCode
    {
        return PromoCode::create([
            'code' => 'GRATIS', 'name' => 'Gratis', 'value' => 100, 'is_percentage' => true,
            'is_active' => true, 'max_usage' => 5, 'used_count' => 0,
            'created_by' => User::factory()->create()->id,
        ]);
    }

    /** Model pesanan tanpa DB; harga sengaja string desimal seperti yang dikembalikan MySQL. */
    private function pesanan(array $atribut = []): PesanProgram
    {
        $order = new PesanProgram;
        $order->forceFill(array_merge([
            'id' => 7, 'uuid' => '11111111-2222-3333-4444-555555555555',
            'harga' => '1250000.00', 'status' => 'process_full', 'payment_type' => null,
        ], $atribut));
        $order->created_at = Carbon::now();

        return $order;
    }

    private function programModel(array $atribut = []): Program
    {
        $program = new Program;
        $program->forceFill(array_merge(['id' => 3, 'title' => 'Ahli K3', 'meta_pixel_id' => self::PIXEL], $atribut));

        return $program;
    }

    /** Ambil objek JSON dari satu panggilan window.metaTrack({...}) di HTML. */
    private function payloadMetaTrack(string $html): array
    {
        $this->assertSame(1, preg_match('/window\.metaTrack\((\{.*\})\); \} catch/', $html, $m), 'Panggilan metaTrack tidak ditemukan');
        $json = json_decode($m[1], true);
        $this->assertIsArray($json, 'Payload metaTrack bukan JSON valid');

        return $json;
    }

    // ---- pembangun payload -------------------------------------------------------------------------

    public function test_purchase_bernilai_float_dari_harga_pesanan_dengan_event_id_numerik(): void
    {
        $p = MetaPixelHelper::purchase($this->pesanan(), $this->programModel());

        $this->assertSame('Purchase', $p['eventName']);
        $this->assertSame('Purchase:7', $p['eventID']);
        $this->assertSame(1250000.0, $p['data']['value']); // string MySQL "1250000.00" menjadi float
        $this->assertSame('IDR', $p['data']['currency']);
        $this->assertSame(['3'], $p['data']['content_ids']);
        $this->assertArrayNotHasKey('order_id', $p['data']);
        $this->assertStringNotContainsString('11111111-2222', json_encode($p)); // uuid tidak ikut
        $this->assertStringContainsString('"value":1250000,', json_encode($p)); // angka JSON, bukan string
    }

    public function test_nilai_purchase_dp_adalah_nominal_dp_bukan_harga_program(): void
    {
        $p = MetaPixelHelper::purchase($this->pesanan(['harga' => '300000.00', 'status' => 'process_dp']), $this->programModel(['harga' => 1000000]));

        $this->assertSame(300000.0, $p['data']['value']);
    }

    public function test_lead_tanpa_value_dan_completeregistration_hanya_untuk_pesanan_gratis(): void
    {
        $berbayar = $this->pesanan();
        $gratis = $this->pesanan(['payment_type' => 'free', 'status' => 'paid_full', 'harga' => '0.00']);

        $lead = MetaPixelHelper::lead($berbayar, $this->programModel());
        $this->assertSame('Lead:7', $lead['eventID']);
        $this->assertArrayNotHasKey('value', $lead['data']);
        $this->assertArrayNotHasKey('currency', $lead['data']);

        $this->assertNull(MetaPixelHelper::completeRegistration($berbayar, $this->programModel()));
        $cr = MetaPixelHelper::completeRegistration($gratis, $this->programModel());
        $this->assertSame('CompleteRegistration:7', $cr['eventID']);
        $this->assertArrayNotHasKey('value', $cr['data']);
    }

    public function test_pesanan_gratis_tidak_menghasilkan_initiatecheckout_atau_purchase(): void
    {
        $gratis = $this->pesanan(['payment_type' => 'free', 'status' => 'paid_full', 'harga' => '0.00']);

        $this->assertNull(MetaPixelHelper::initiateCheckout($gratis, $this->programModel()));
        $this->assertNull(MetaPixelHelper::purchase($gratis, $this->programModel()));
    }

    public function test_pesanan_lunas_batal_atau_bernilai_nol_tidak_menghasilkan_event_bayar(): void
    {
        foreach (['paid_full', 'paid_dp', 'canceled'] as $status) {
            $order = $this->pesanan(['status' => $status]);
            $this->assertNull(MetaPixelHelper::initiateCheckout($order, $this->programModel()), $status);
            $this->assertNull(MetaPixelHelper::purchase($order, $this->programModel()), $status);
        }

        $nol = $this->pesanan(['harga' => '0.00']);
        $this->assertNull(MetaPixelHelper::initiateCheckout($nol, $this->programModel()));
        $this->assertNull(MetaPixelHelper::purchase($nol, $this->programModel()));
    }

    public function test_initiatecheckout_tidak_dikirim_untuk_pesanan_kedaluwarsa(): void
    {
        $lama = $this->pesanan();
        $lama->created_at = Carbon::now()->subHours((int) config('payment.promo_reservation_hours', 24) + 1);

        $this->assertNull(MetaPixelHelper::initiateCheckout($lama, $this->programModel()));
        $this->assertNotNull(MetaPixelHelper::lead($lama, $this->programModel())); // Lead tak bergantung umur pesanan
    }

    public function test_builder_mengembalikan_null_bila_pixel_tidak_aktif(): void
    {
        config(['tracking.meta_pixel.enabled' => false]);

        $this->assertNull(MetaPixelHelper::lead($this->pesanan(), $this->programModel()));
        $this->assertNull(MetaPixelHelper::purchase($this->pesanan(), $this->programModel()));
    }

    public function test_pixel_program_tidak_valid_jatuh_ke_pixel_global_atau_null(): void
    {
        $rusak = $this->programModel(['meta_pixel_id' => "'); alert(1); //"]);

        $this->assertNull(MetaPixelHelper::lead($this->pesanan(), $rusak));

        config(['tracking.meta_pixel.pixel_id' => '9876543210']);
        $this->assertSame('9876543210', MetaPixelHelper::pixelIdFor($rusak));
    }

    // ---- kontrak respons pendaftaran ---------------------------------------------------------------

    public function test_respons_store_berbayar_membawa_lead_initiatecheckout_dan_purchase(): void
    {
        [$program, $schedule] = $this->program();

        $res = $this->postJson(route('pesan.program.store'), $this->payload($program, $schedule))->assertOk();
        $order = PesanProgram::firstOrFail();
        $meta = $res->json('meta');

        $this->assertSame(['Lead', 'InitiateCheckout'], array_column($meta['events'], 'eventName'));
        $this->assertSame(['Lead:'.$order->id, 'InitiateCheckout:'.$order->id], array_column($meta['events'], 'eventID'));
        $this->assertSame('Purchase:'.$order->id, $meta['purchase']['eventID']);
        $this->assertSame(1000000, $meta['purchase']['data']['value']);
        $this->assertSame(1000000, $meta['events'][1]['data']['value']);
        $this->assertArrayNotHasKey('value', $meta['events'][0]['data']); // Lead tanpa value

        $mentah = $res->getContent();
        $this->assertStringNotContainsString('"value":"', $mentah); // tidak ada value bertipe string
        $this->assertStringNotContainsString($order->uuid, json_encode($meta)); // uuid tidak masuk payload Meta
    }

    public function test_respons_store_dp_membawa_value_nominal_dp(): void
    {
        [$program, $schedule] = $this->program();

        $res = $this->postJson(route('pesan.program.store'), $this->payload($program, $schedule, ['harga' => 'DP']))->assertOk();

        $this->assertSame(300000, $res->json('meta.purchase.data.value'));
    }

    public function test_respons_store_gratis_membawa_lead_dan_completeregistration_tanpa_value(): void
    {
        [$program, $schedule] = $this->program();
        $promo = $this->promoGratis();

        $res = $this->postJson(route('pesan.program.store'), $this->payload($program, $schedule, [
            'promo_code' => $promo->code, 'promo_code_id' => $promo->id,
        ]))->assertOk();
        $order = PesanProgram::firstOrFail();

        $this->assertSame('free', $order->payment_type);
        $this->assertSame(['Lead', 'CompleteRegistration'], array_column($res->json('meta.events'), 'eventName'));
        $this->assertNull($res->json('meta.purchase'));
        $this->assertStringNotContainsString('InitiateCheckout', $res->getContent());
        $this->assertStringNotContainsString('"value"', json_encode($res->json('meta')));
    }

    public function test_respons_store_meta_null_bila_pixel_mati(): void
    {
        config(['tracking.meta_pixel.enabled' => false]);
        [$program, $schedule] = $this->program();

        $this->postJson(route('pesan.program.store'), $this->payload($program, $schedule))
            ->assertOk()
            ->assertJsonPath('meta', null);
    }

    public function test_pendaftaran_gagal_tidak_membawa_event(): void
    {
        [$program, $schedule] = $this->program();

        $res = $this->postJson(route('pesan.program.store'), $this->payload($program, $schedule, ['email' => 'bukan-email']))
            ->assertStatus(422);

        $this->assertStringNotContainsString('"eventName"', $res->getContent());
    }

    // ---- halaman: Lead tidak lagi saat dimuat, PageView tidak ganda -------------------------------

    public function test_form_dimuat_hanya_mengirim_pageview_bukan_lead(): void
    {
        [$program] = $this->program();

        $html = $this->get(route('mendaftar.program', $program->link))->assertOk()->getContent();

        $this->assertSame(1, preg_match_all("/fbq\\(\\s*'track',\\s*'PageView'/", $html));
        $this->assertStringNotContainsString("'Lead'", $html);
        $this->assertStringNotContainsString('"Lead"', $html);
        $this->assertStringContainsString('metaTrackAll', $html); // Lead dikirim dari handler submit
    }

    public function test_pageview_tepat_satu_di_halaman_yang_menyetel_pageview_sendiri(): void
    {
        config(['tracking.meta_pixel.pixel_id' => '9876543210']); // halaman tanpa program memakai pixel global

        foreach (['/', '/cara-bayar', '/cara-daftar', '/visi-misi', '/profil-lembaga', '/kelas-alumni'] as $url) {
            $res = $this->get($url);
            $res->assertOk();
            $this->assertSame(1, preg_match_all("/fbq\\(\\s*'track',\\s*'PageView'/", $res->getContent()), $url);
        }
    }

    public function test_halaman_program_mengirim_pageview_dan_viewcontent_masing_masing_sekali(): void
    {
        [$program] = $this->program();

        $html = $this->get(route('program.slug', $program->slug))->assertOk()->getContent();

        $this->assertSame(1, preg_match_all("/fbq\\(\\s*'track',\\s*'PageView'/", $html));
        $this->assertSame(1, preg_match_all("/fbq\\(\\s*'track',\\s*'ViewContent'/", $html));
    }

    // ---- halaman bayar -----------------------------------------------------------------------------

    public function test_halaman_bayar_berbayar_mengirim_checkout_dan_purchase_dari_payload_server(): void
    {
        [$program, $schedule] = $this->program();
        $this->postJson(route('pesan.program.store'), $this->payload($program, $schedule))->assertOk();
        $order = PesanProgram::firstOrFail();

        $html = $this->get(route('pay.program', $order->uuid))->assertOk()->getContent();

        $this->assertStringContainsString('"eventID":"InitiateCheckout:'.$order->id.'"', $html);
        $this->assertStringContainsString('"eventID":"Purchase:'.$order->id.'"', $html);
        $this->assertStringNotContainsString("fbq('track', 'Purchase'", $html); // tidak ada lagi Purchase buatan tangan
        $this->assertStringNotContainsString('order_id:', $html);
    }

    public function test_halaman_bayar_pesanan_lunas_tidak_mengirim_event_konversi(): void
    {
        [$program, $schedule] = $this->program();
        $this->postJson(route('pesan.program.store'), $this->payload($program, $schedule))->assertOk();
        $order = PesanProgram::firstOrFail();
        $order->forceFill(['status' => 'paid_full'])->saveQuietly();

        $html = $this->get(route('pay.program', $order->uuid))->assertOk()->getContent();

        $this->assertStringNotContainsString('"eventName":"InitiateCheckout"', $html);
        $this->assertStringNotContainsString('"eventName":"Purchase"', $html);
    }

    public function test_judul_berkarakter_khusus_tidak_merusak_skrip_dan_terkirim_apa_adanya(): void
    {
        $judul = "Pelatihan 'K3' & \"Uji\" \\ baris\nbaru </script><script>alert(1)</script>";
        [$program, $schedule] = $this->program(['title' => $judul, 'slug' => 'judul-khusus', 'link' => 'judul-khusus']);
        $this->postJson(route('pesan.program.store'), $this->payload($program, $schedule))->assertOk();
        $order = PesanProgram::firstOrFail();

        $html = $this->get(route('pay.program', $order->uuid))->assertOk()->getContent();

        $this->assertStringNotContainsString('<script>alert(1)', $html);
        $payload = $this->payloadMetaTrack($html);
        $this->assertSame($judul, $payload['data']['content_name']);

        $form = $this->get(route('mendaftar.program', $program->link))->assertOk()->getContent();
        $this->assertStringNotContainsString('<script>alert(1)', $form);
    }

    // ---- saklar utama dan guard lingkungan ---------------------------------------------------------

    public function test_pembantu_metatrack_selalu_ada_dan_aman_saat_pixel_mati(): void
    {
        config(['tracking.meta_pixel.enabled' => false]);
        [$program] = $this->program();

        $html = $this->get(route('mendaftar.program', $program->link))->assertOk()->getContent();

        $this->assertStringContainsString('w.metaTrack = function', $html);
        $this->assertStringContainsString("typeof w.fbq !== 'function'", $html);
    }

    public function test_saklar_utama_mematikan_pixel_di_semua_halaman_pendaftaran(): void
    {
        [$program, $schedule] = $this->program();
        $this->postJson(route('pesan.program.store'), $this->payload($program, $schedule))->assertOk();
        $order = PesanProgram::firstOrFail();
        FbAds::create(['title' => 'Iklan', 'price' => 100, 'image' => 'i.jpg', 'link' => 'promo-ads', 'pixels' => self::PIXEL]);
        $this->withoutVite();

        foreach (['true' => true, 'string off' => 'off', 'false' => false, 'string 0' => '0'] as $nama => $nilai) {
            config(['tracking.meta_pixel.enabled' => $nilai]);
            $aktif = filter_var($nilai, FILTER_VALIDATE_BOOLEAN);

            foreach ([
                route('mendaftar.program', $program->link),
                route('pay.program', $order->uuid),
                '/meta/promo-ads',
                route('program.slug', $program->slug),
            ] as $url) {
                $html = $this->get($url)->assertOk()->getContent();
                $this->assertSame($aktif, str_contains($html, "fbq('init'"), "$nama: $url fbq init");
                $this->assertSame($aktif, str_contains($html, 'facebook.com/tr?id='), "$nama: $url noscript");
                $this->assertSame($aktif, str_contains($html, 'connect.facebook.net'), "$nama: $url fbevents.js");
            }
        }
    }

    public function test_pixel_mati_di_lingkungan_non_production_kecuali_diizinkan_eksplisit(): void
    {
        [$program] = $this->program();

        config(['tracking.meta_pixel.allow_non_production' => false]); // APP_ENV=testing
        $this->get(route('mendaftar.program', $program->link))->assertOk()->assertDontSee("fbq('init'", false);

        config(['tracking.meta_pixel.allow_non_production' => true]);
        $this->get(route('mendaftar.program', $program->link))->assertOk()->assertSee("fbq('init'", false);
    }

    public function test_pixel_global_tidak_valid_tidak_pernah_dicetak(): void
    {
        [$program] = $this->program(['meta_pixel_id' => null]);

        foreach (["'); alert(1); //", 'abc', '1234', str_repeat('1', 21)] as $rusak) {
            config(['tracking.meta_pixel.pixel_id' => $rusak]);
            $html = $this->get(route('mendaftar.program', $program->link))->assertOk()->getContent();

            $this->assertStringNotContainsString("fbq('init'", $html, $rusak);
            $this->assertStringNotContainsString('facebook.com/tr?id=', $html, $rusak);
        }
    }

    // ---- validasi pixel iklan ----------------------------------------------------------------------

    public function test_pixel_iklan_wajib_5_sampai_20_digit(): void
    {
        $dir = sys_get_temp_dir().'/pixel-ads-'.bin2hex(random_bytes(5));
        File::makeDirectory($dir.'/image/fbadds', 0755, true);
        $this->app->usePublicPath($dir);

        foreach (['super-admin', 'admin'] as $nama) {
            Role::findOrCreate($nama);
        }
        $admin = User::factory()->create();
        $admin->assignRole('admin');

        $kirim = fn (string $pixel, string $link) => $this->actingAs($admin)->post(route('admin.fbAds.store'), [
            'title' => 'Iklan', 'price' => 100, 'link' => $link, 'pixels' => $pixel,
            'image' => UploadedFile::fake()->image('i.jpg'),
        ]);

        foreach (['abc', '1234', str_repeat('1', 21), "12'3"] as $i => $rusak) {
            $kirim($rusak, 'rusak-'.$i)->assertSessionHasErrors('pixels');
        }
        foreach (['12345', str_repeat('1', 16), str_repeat('1', 17), str_repeat('1', 20)] as $i => $baik) {
            $kirim($baik, 'baik-'.$i)->assertSessionHasNoErrors();
        }

        File::deleteDirectory($dir);
    }
}
