<?php

namespace Tests\Feature\Security\DataTables;

use App\Exports\PesanProgramExport;
use App\Models\FbAds;
use App\Models\FbMessage;
use App\Models\PesanProgram;
use App\Models\PromoCode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Maatwebsite\Excel\Facades\Excel;
use Tests\TestCase;

/**
 * TUGAS 2.9 (W9, bagian PesanProgram & FbMessage): bug kecil yang menyebabkan
 * error 500, kebocoran data (dd), atau data salah.
 */
class PesanProgramBugfixTest extends TestCase
{
    use DataTableFixtures;
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bekukanWaktu();
        $this->admin = $this->buatSuperAdmin();
    }

    private function pesanan(array $attributes = []): PesanProgram
    {
        $order = PesanProgram::unguarded(fn () => PesanProgram::create(array_merge([
            'id_program' => 1,
            'nama' => 'Peserta Uji',
            'email' => 'uji@example.com',
            'no_hp' => '081234567890',
            'tempat_lahir' => 'Yogyakarta',
            'tgl_lahir' => '1995-01-01',
            'jenis_kelamin' => 'L',
            'alamat_ktp' => 'Jl. Uji',
            'alamat_domisili' => 'Jl. Uji',
            'pendidikan' => 'S1',
            'harga' => 1000000,
        ], $attributes)));
        $order->forceFill(['status' => 'process_full'])->save();

        return $order->fresh();
    }

    // ------------------------------------------------------------------
    // update(): validasi status
    // ------------------------------------------------------------------

    /**
     * Kontrak baru (Riwayat Pembayaran): `status` pada form edit adalah PILIHAN TOMBOL (Paid DP, Paid Full, Canceled),
     * bukan nilai yang ditulis. Paid DP/Paid Full mencatat pembayaran (nominal, tanggal, metode) dan status akhirnya
     * diturunkan dari total pembayaran. Pesanan uji bernilai Rp1.000.000.
     *
     * @return array<string, array{0: string, 1: array<string, mixed>, 2: string}>
     */
    public static function statusValid(): array
    {
        $isian = ['dibayar_at' => '2026-12-02', 'metode' => 'tunai'];

        return [
            'lunas DP' => ['paid_dp', $isian + ['nominal' => 400000], 'paid_dp'],
            'lunas penuh' => ['paid_full', $isian + ['nominal' => 1000000], 'paid_full'],
            'Paid Full dengan nominal sebagian tetap paid_dp' => ['paid_full', $isian + ['nominal' => 400000], 'paid_dp'],
            'dibatalkan' => ['canceled', [], 'canceled'],
        ];
    }

    /** @dataProvider statusValid */
    public function test_status_nyata_diterima_dan_redirect_ke_index(string $aksi, array $isian, string $statusAkhir): void
    {
        $order = $this->pesanan();

        $this->actingAs($this->admin)
            ->patch(route('admin.pesan-program.update', $order), ['status' => $aksi] + $isian)
            ->assertRedirect(route('admin.pesan-program.index'))
            ->assertSessionHasNoErrors();

        $this->assertSame($statusAkhir, $order->fresh()->status);
    }

    public static function statusTidakValid(): array
    {
        return [
            'kosong' => [''],
            'asal-asalan' => ['sudah-bayar'],
            'tanpa prefiks' => ['paid'],
            'nilai midtrans' => ['settlement'],
            'html' => ['<script>alert(1)</script>'],
            'campuran huruf besar' => ['PAID_FULL'],
            // Status mentah tidak lagi bisa diatur dari form; hanya tiga pilihan tombol yang dikenal.
            'menunggu DP' => ['process_dp'],
            'menunggu pelunasan' => ['process_full'],
            'dp lama' => ['dp'],
            'full lama' => ['full'],
        ];
    }

    /** @dataProvider statusTidakValid */
    public function test_status_asal_ditolak_dan_data_tidak_berubah(string $status): void
    {
        $order = $this->pesanan();

        $this->actingAs($this->admin)
            ->from(route('admin.pesan-program.edit', $order))
            ->patch(route('admin.pesan-program.update', $order), ['status' => $status])
            ->assertSessionHasErrors('status');

        $this->assertSame('process_full', $order->fresh()->status);
    }

    public function test_status_array_ditolak(): void
    {
        $order = $this->pesanan();

        $this->actingAs($this->admin)
            ->patch(route('admin.pesan-program.update', $order), ['status' => ['paid_full']])
            ->assertSessionHasErrors('status');

        $this->assertSame('process_full', $order->fresh()->status);
    }

    public function test_ubah_status_lunas_manual_tetap_menghitung_kuota_promo_satu_kali(): void
    {
        $promo = PromoCode::create([
            'code' => 'HEMAT50', 'name' => 'Hemat', 'value' => 50000, 'is_percentage' => false,
            'is_active' => true, 'max_usage' => null, 'used_count' => 0, 'created_by' => $this->admin->id,
        ]);
        $order = $this->pesanan(['promo_code_id' => $promo->id]);
        $isian = ['dibayar_at' => '2026-12-02', 'metode' => 'tunai'];

        // Pesanan baru lunas (di sini lewat DP lalu pelunasan): kuota dihitung satu kali
        $this->actingAs($this->admin)->patch(route('admin.pesan-program.update', $order), ['status' => 'paid_dp', 'nominal' => 400000] + $isian)
            ->assertRedirect(route('admin.pesan-program.index'));
        $this->assertSame(1, $promo->fresh()->used_count);

        $this->actingAs($this->admin)->patch(route('admin.pesan-program.update', $order), ['status' => 'paid_full', 'nominal' => 600000] + $isian)
            ->assertRedirect(route('admin.pesan-program.index'));
        $this->assertSame('paid_full', $order->fresh()->status);
        $this->assertSame(1, $promo->fresh()->used_count);

        // Admin mengubah-ubah lagi: kuota tidak boleh bertambah dua kali (Paid DP/Paid Full lagi sudah ditolak karena lunas)
        $this->actingAs($this->admin)->patch(route('admin.pesan-program.update', $order), ['status' => 'paid_dp', 'nominal' => 400000] + $isian);
        $this->actingAs($this->admin)->patch(route('admin.pesan-program.update', $order), ['status' => 'canceled']);
        $this->actingAs($this->admin)->patch(route('admin.pesan-program.update', $order), ['status' => 'paid_full', 'nominal' => 600000] + $isian);
        $this->assertSame('canceled', $order->fresh()->status);
        $this->assertSame(1, $promo->fresh()->used_count);
    }

    public function test_status_ditolak_tidak_menghitung_kuota_promo(): void
    {
        $promo = PromoCode::create([
            'code' => 'HEMAT50', 'name' => 'Hemat', 'value' => 50000, 'is_percentage' => false,
            'is_active' => true, 'max_usage' => null, 'used_count' => 0, 'created_by' => $this->admin->id,
        ]);
        $order = $this->pesanan(['promo_code_id' => $promo->id]);

        $this->actingAs($this->admin)->patch(route('admin.pesan-program.update', $order), ['status' => 'lunas']);

        $this->assertSame(0, $promo->fresh()->used_count);
    }

    // ------------------------------------------------------------------
    // destroy(): redirect ke route yang ada
    // ------------------------------------------------------------------

    public function test_hapus_oleh_super_admin_redirect_ke_daftar_pendaftaran(): void
    {
        $order = $this->pesanan();

        $this->actingAs($this->admin)
            ->delete(route('admin.pesan-program.destroy', $order))
            ->assertRedirect(route('admin.pesan-program.index'))
            ->assertSessionHas('success');

        $this->assertSoftDeleted($order);
    }

    public function test_hapus_oleh_admin_biasa_ditolak_dan_data_tetap_ada(): void
    {
        $order = $this->pesanan();
        $admin = User::factory()->create();
        $admin->assignRole('admin');

        $this->actingAs($admin)
            ->delete(route('admin.pesan-program.destroy', $order))
            ->assertRedirect(route('admin.pesan-program.index'))
            ->assertSessionHas('error');

        $this->assertNotSoftDeleted($order);
    }

    // ------------------------------------------------------------------
    // export(): validasi tanggal aktif lagi
    // ------------------------------------------------------------------

    public static function endpointExport(): array
    {
        return ['PBK' => ['admin.pesan-program.export'], 'webinar' => ['admin.pesan-webinar.export']];
    }

    /** @dataProvider endpointExport */
    public function test_export_tanpa_tanggal_ditolak(string $route): void
    {
        Excel::shouldReceive('download')->never();

        $this->actingAs($this->admin)->post(route($route), [])
            ->assertSessionHasErrors(['start_date', 'end_date']);

    }

    /** @dataProvider endpointExport */
    public function test_export_tanggal_tidak_valid_atau_terbalik_ditolak(string $route): void
    {
        Excel::shouldReceive('download')->never();

        $this->actingAs($this->admin)->post(route($route), ['start_date' => 'bukan-tanggal', 'end_date' => '2026-12-31'])
            ->assertSessionHasErrors('start_date');
        $this->actingAs($this->admin)->post(route($route), ['start_date' => '2026-12-31', 'end_date' => '2026-12-01'])
            ->assertSessionHasErrors('end_date');
        // Upaya menyisipkan karakter aneh ke nama file unduhan
        $this->actingAs($this->admin)->post(route($route), ['start_date' => "2026-12-01\r\nX-Evil: 1", 'end_date' => '2026-12-31'])
            ->assertSessionHasErrors('start_date');

    }

    /** @dataProvider endpointExport */
    public function test_export_tanggal_valid_mengunduh_file_sesuai_rentang(string $route): void
    {
        $this->bekukanWaktu();
        $dalam = $this->pesanan(['nama' => 'Dalam Rentang']);
        $dalam->forceFill(['created_at' => '2026-11-15 10:00:00'])->save();
        $luar = $this->pesanan(['nama' => 'Luar Rentang', 'email' => 'luar@example.com', 'no_hp' => '0811']);
        $luar->forceFill(['created_at' => '2026-10-01 10:00:00'])->save();

        Excel::fake();

        $this->actingAs($this->admin)
            ->post(route($route), ['start_date' => '2026-11-01', 'end_date' => '2026-11-30'])
            ->assertSessionHasNoErrors();

        Excel::assertDownloaded('pesan_program2026-11-01_2026-11-30.xlsx', function (PesanProgramExport $export) {
            $nama = $export->collection()->pluck('nama')->all();

            return $nama === ['Dalam Rentang'];
        });
    }

    public function test_export_tanggal_awal_sama_dengan_akhir_diperbolehkan(): void
    {
        Excel::fake();

        $this->actingAs($this->admin)
            ->post(route('admin.pesan-program.export'), ['start_date' => '2026-11-15', 'end_date' => '2026-11-15'])
            ->assertSessionHasNoErrors();

        Excel::assertDownloaded('pesan_program2026-11-15_2026-11-15.xlsx');
    }

    // ------------------------------------------------------------------
    // FbMessageController::show: tidak ada dd()
    // ------------------------------------------------------------------

    public function test_show_fb_message_tidak_membocorkan_data_lead(): void
    {
        $iklan = FbAds::create(['title' => 'Iklan', 'price' => 1, 'image' => 'a.jpg', 'pixels' => '1', 'link' => 'https://example.com/x']);
        $pesan = FbMessage::unguarded(fn () => FbMessage::create(['fbads_id' => $iklan->id, 'name' => 'Lead Rahasia', 'no_tlp' => '628111', 'instansi' => 'PT Rahasia']));

        $response = $this->actingAs($this->admin)->get(route('admin.fbMessage.show', $pesan));

        $response->assertNotFound();
        $this->assertStringNotContainsString('Lead Rahasia', $response->getContent());
        $this->assertStringNotContainsString('628111', $response->getContent());
    }

    public function test_tidak_ada_dd_tersisa_di_controller_yang_diperbaiki(): void
    {
        foreach (['FbMessageController', 'PesanProgramController'] as $controller) {
            $isi = file_get_contents(app_path("Http/Controllers/{$controller}.php"));
            // Abaikan baris komentar
            $kode = implode("\n", array_filter(explode("\n", $isi), fn ($l) => ! str_starts_with(trim($l), '//')));
            $this->assertDoesNotMatchRegularExpression('/\bdd\s*\(/', $kode, "dd() masih ada di {$controller}");
        }
    }
}
