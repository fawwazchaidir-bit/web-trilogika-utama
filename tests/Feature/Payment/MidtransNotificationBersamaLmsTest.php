<?php

namespace Tests\Feature\Payment;

use App\Http\Controllers\Payment\MidtransNotificationController;
use App\Models\PesanProgram;
use App\Services\Payment\MidtransPaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * Notification URL Midtrans Production dipakai bersama LMS (dua alamat dipisah koma), sehingga notifikasi pembayaran LMS
 * juga sampai ke website utama. Kode pesanan LMS selalu berawalan "TRX-" atau "BDL-". Kontraknya: tanda tangan salah tetap
 * 403; tanda tangan sah dengan kode LMS dijawab 200 "ignored: not a web order" TANPA query database, TANPA mengubah data, dan
 * TANPA memanggil API Midtrans (balasan 404 atau 5xx membuat Midtrans mengirim ulang berkali-kali). Tidak ada jaringan nyata.
 */
class MidtransNotificationBersamaLmsTest extends TestCase
{
    use RefreshDatabase;

    private const SERVER_KEY = 'SB-Mid-server-TEST';

    protected function setUp(): void
    {
        parent::setUp();
        config(['midtrans.server_key' => self::SERVER_KEY]);
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /** Pesanan website yang menunggu pembayaran (order_id = uuid, seperti CreateRegistration). */
    private function pesananWeb(): PesanProgram
    {
        $order = new PesanProgram([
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
        ]);
        $order->forceFill(['harga' => 1000000, 'admin_fee' => 4440])->save();
        $order->forceFill(['status' => 'process_full', 'order_id' => $order->uuid])->save();

        return $order->fresh();
    }

    /**
     * Payload notifikasi Midtrans bertanda tangan sah: SHA512(order_id + status_code + gross_amount + server key).
     *
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function notifikasi(string $orderId, array $override = []): array
    {
        $payload = array_merge([
            'order_id' => $orderId,
            'transaction_status' => 'settlement',
            'fraud_status' => 'accept',
            'status_code' => '200',
            'gross_amount' => '150000.00',
        ], $override);
        $payload['signature_key'] = hash('sha512', $payload['order_id'].$payload['status_code'].$payload['gross_amount'].self::SERVER_KEY);

        return $payload;
    }

    /** API Midtrans TIDAK boleh disentuh sama sekali (fetchStatus, sync, apply). */
    private function larangPanggilMidtrans(): void
    {
        $this->partialMock(MidtransPaymentService::class, function (MockInterface $mock) {
            $mock->shouldNotReceive('fetchStatus');
            $mock->shouldNotReceive('sync');
            $mock->shouldNotReceive('apply');
        });
    }

    /** @return list<string> */
    private function kueriTersimpan(): array
    {
        return array_map(fn (array $kueri): string => (string) $kueri['query'], DB::getQueryLog());
    }

    /**
     * Bentuk kode LMS dan bagian payload yang ikut ditandatangani (status_code, gross_amount); transaction_status tidak ikut
     * tanda tangan dan tidak dibaca sebelum cabang LMS, jadi hanya satu kasus yang memvariasikannya.
     *
     * @return array<string, array{0: string, 1: array<string, string>}>
     */
    public static function kodeLms(): array
    {
        return [
            'TRX- epoch' => ['TRX-1766736000123', []],
            'BDL- epoch' => ['BDL-1766736000456', []],
            'TRX- persis tanpa sisa' => ['TRX-', []],
            'BDL- persis tanpa sisa' => ['BDL-', []],
            'TRX- huruf campur' => ['TRX-ABC123-xyz', []],
            'BDL- status_code dan nominal lain' => ['BDL-1766736000456', ['status_code' => '201', 'gross_amount' => '1500000.00']],
            'TRX- transaction_status expire' => ['TRX-1766736000123', ['transaction_status' => 'expire']],
        ];
    }

    // ------------------------------------------------------------------
    // Kode pesanan LMS
    // ------------------------------------------------------------------

    /**
     * @dataProvider kodeLms
     *
     * @param  array<string, string>  $override
     */
    public function test_kode_lms_bertanda_tangan_sah_dijawab_200_tanpa_query_tanpa_ubah_data_tanpa_api_midtrans(string $kode, array $override): void
    {
        $pending = $this->pesananWeb();
        $sebelum = [
            'pesan_programs' => DB::table('pesan_programs')->get()->toArray(),
            'pembayaran_pesanan' => DB::table('pembayaran_pesanan')->count(),
            'activity_log' => DB::table('activity_log')->count(),
        ];
        $this->larangPanggilMidtrans();
        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->postJson(route('midtrans.notification'), $this->notifikasi($kode, $override))
            ->assertOk()
            ->assertExactJson(['message' => 'ignored: not a web order']);

        $kueri = $this->kueriTersimpan();
        DB::disableQueryLog();

        // Tidak ada kueri database sama sekali (bukan hanya ke pesanan), dan data tidak berubah.
        $this->assertSame([], $kueri);
        $this->assertEquals($sebelum['pesan_programs'], DB::table('pesan_programs')->get()->toArray());
        $this->assertSame($sebelum['pembayaran_pesanan'], DB::table('pembayaran_pesanan')->count());
        $this->assertSame($sebelum['activity_log'], DB::table('activity_log')->count());
        $this->assertSame('process_full', $pending->fresh()->status);
        $this->assertNull($pending->fresh()->payment_synced_at);
    }

    /**
     * @dataProvider kodeLms
     *
     * @param  array<string, string>  $override
     */
    public function test_kode_lms_dengan_tanda_tangan_salah_tetap_ditolak_403(string $kode, array $override): void
    {
        $this->larangPanggilMidtrans();
        $payload = $this->notifikasi($kode, $override);
        $payload['signature_key'] = str_repeat('a', 128);

        $respons = $this->postJson(route('midtrans.notification'), $payload)->assertForbidden();

        $this->assertStringNotContainsString('ignored', (string) $respons->getContent());
    }

    public function test_kode_lms_tanpa_tanda_tangan_ditolak_403(): void
    {
        $this->larangPanggilMidtrans();
        $payload = $this->notifikasi('TRX-1766736000123');
        unset($payload['signature_key']);

        $this->postJson(route('midtrans.notification'), $payload)->assertForbidden();
    }

    public function test_tanda_tangan_milik_kode_lain_tidak_bisa_dipakai_untuk_kode_lms(): void
    {
        $this->larangPanggilMidtrans();
        // Tanda tangan sah untuk pesanan website, lalu order_id diganti kode LMS: harus ditolak, bukan "ignored".
        $payload = $this->notifikasi((string) Str::uuid());
        $payload['order_id'] = 'TRX-1766736000123';

        $this->postJson(route('midtrans.notification'), $payload)->assertForbidden();
    }

    public function test_kode_lms_dengan_nominal_diubah_setelah_ditandatangani_ditolak_403(): void
    {
        $this->larangPanggilMidtrans();
        $payload = $this->notifikasi('BDL-1766736000456');
        $payload['gross_amount'] = '1.00';

        $this->postJson(route('midtrans.notification'), $payload)->assertForbidden();
    }

    public function test_tanpa_server_key_kode_lms_tidak_pernah_dijawab_ignored(): void
    {
        $this->larangPanggilMidtrans();
        $payload = $this->notifikasi('TRX-1766736000123');
        config(['midtrans.server_key' => '']);

        $this->postJson(route('midtrans.notification'), $payload)->assertForbidden();
    }

    // ------------------------------------------------------------------
    // Perilaku untuk pesanan website tidak berubah
    // ------------------------------------------------------------------

    public function test_pesanan_website_tetap_diproses_lewat_api_midtrans(): void
    {
        $order = $this->pesananWeb();
        $this->partialMock(MidtransPaymentService::class, function (MockInterface $mock) use ($order) {
            $mock->shouldReceive('fetchStatus')->once()->with($order->order_id)->andReturn((object) [
                'order_id' => $order->order_id,
                'transaction_status' => 'settlement',
                'fraud_status' => 'accept',
                'status_code' => '200',
                'gross_amount' => '1004440.00',
                'settlement_time' => '2026-12-02 10:00:00',
                'transaction_id' => (string) Str::uuid(),
                'payment_type' => 'qris',
            ]);
        });

        $this->postJson(route('midtrans.notification'), $this->notifikasi($order->order_id, ['gross_amount' => '1004440.00']))
            ->assertOk()
            ->assertJson(['message' => 'OK', 'result' => 'paid']);

        $this->assertSame('paid_full', $order->fresh()->status);
    }

    /**
     * Awalan dicocokkan persis (peka huruf besar-kecil): selain itu jatuh ke cabang "tidak dikenal". Kontrol positif: di cabang itu
     * pencarian pesanan memang terjadi, jadi pencatat kueri di tes LMS terbukti dapat melihat kueri ke pesan_programs.
     *
     * @return array<string, array{0: string|int}>
     */
    public static function kodeBukanLms(): array
    {
        return [
            'sistem lain' => ['ORDER-SISTEM-LAIN-1'],
            'huruf kecil trx-' => ['trx-1766736000123'],
            'huruf campur Trx-' => ['Trx-1766736000123'],
            'awalan di tengah' => ['X-TRX-1766736000123'],
            'angka' => [1766736000123],
        ];
    }

    /**
     * @dataProvider kodeBukanLms
     */
    public function test_kode_tidak_dikenal_yang_bukan_lms_tetap_dijawab_200_order_not_found_tanpa_api_midtrans(string|int $kode): void
    {
        $this->larangPanggilMidtrans();
        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->postJson(route('midtrans.notification'), $this->notifikasi((string) $kode, ['order_id' => $kode]))
            ->assertOk()
            ->assertExactJson(['message' => 'Order not found, ignored']);

        $kueri = $this->kueriTersimpan();
        DB::disableQueryLog();

        $this->assertNotSame([], array_filter($kueri, fn (string $q): bool => str_contains($q, 'pesan_programs')), 'Pencarian pesanan seharusnya terjadi di cabang ini');
    }

    public function test_awalan_lms_tidak_mungkin_bentrok_dengan_kode_pesanan_website(): void
    {
        // Kode pesanan website adalah UUID (CreateRegistration: order_id = uuid): karakter heksadesimal dan strip saja. Tiap awalan LMS
        // memuat karakter di luar itu, jadi tidak ada pesanan website yang bisa salah dikira pesanan LMS. Bila awalan baru ditambahkan
        // dan lolos pola ini, tes ini gagal supaya kemungkinan bentroknya dipikirkan dulu.
        foreach (MidtransNotificationController::AWALAN_PESANAN_LMS as $awalan) {
            $this->assertSame(1, preg_match('/[^0-9a-fA-F-]/', $awalan), "Awalan {$awalan} bisa bentrok dengan UUID");
        }
    }

    public function test_order_id_pesanan_yang_dibuat_aplikasi_adalah_uuid_dan_tidak_berawalan_lms(): void
    {
        // Pesanan fixture meniru CreateRegistration (order_id = uuid). Mengunci bahwa jalur yang sama memberi kode yang tidak diabaikan.
        $order = $this->pesananWeb();

        $this->assertSame($order->uuid, $order->order_id);
        $this->assertFalse(Str::startsWith($order->order_id, MidtransNotificationController::AWALAN_PESANAN_LMS));
        $this->assertTrue(Str::isUuid($order->order_id));
    }
}
