<?php

use App\Models\PembayaranPesanan;
use App\Models\PesanProgram;
use App\Models\User;
use App\Support\DashboardMetrics;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Support\PembayaranFixtures as F;

/**
 * Dashboard berbasis riwayat pembayaran (spesifikasi 5.3, test 8 dan 9):
 *  - omzet = SUM(nilai bersih pembayaran yang berlaku) menurut dibayar_at (basis kas), refund negatif di bulan refund;
 *  - kartu "Piutang DP" = sisa tagihan nyata (total_tagihan - total_dibayar) pesanan paid_dp, menggantikan estimasi #50;
 *  - "Lunas" (jumlah pesanan) tetap berdasarkan status.
 *
 * Waktu dibekukan Selasa 15 Des 2026 10:00 WIB. Pembayaran dicatat lewat PembayaranService (satu pintu tulis).
 */
beforeEach(function () {
    F::siapkanPeran();
    Carbon::setTestNow(Carbon::parse('2026-12-15 10:00:00', 'Asia/Jakarta'));
    Cache::flush();

    $this->superAdmin = F::superAdmin();
    $this->admin = F::admin();
});

afterEach(function () {
    Carbon::setTestNow();
});

/** Catat satu pembayaran manual lewat service. */
function dopBayar(PesanProgram $pesanan, string $jenis, int $nominal, string|DateTimeInterface $waktu): PembayaranPesanan
{
    return F::layanan()->catat($pesanan, [
        'jenis' => $jenis, 'nominal' => $nominal, 'metode' => 'tunai', 'dibayar_at' => $waktu,
    ], test()->admin);
}

function dopDashboard(User $user, array $query = [])
{
    return test()->actingAs($user)->get(route('dashboard', $query));
}

/** Angka omzet super-admin untuk satu periode. */
function dopOmzet(string $periode = 'bulan-ini'): array
{
    return DashboardMetrics::ringkasan($periode, true)['omzet'];
}

// ---------------------------------------------------------------------------------------------------------------------
// Test 8: omzet menurut tanggal uang diterima
// ---------------------------------------------------------------------------------------------------------------------

it('DP November dan pelunasan Desember: omzet November = DP, Desember = pelunasan', function () {
    $pesanan = F::pesanan('DP'); // tagihan 1.500.000
    dopBayar($pesanan, 'dp', 500000, '2026-11-20 10:00:00');
    dopBayar($pesanan, 'pelunasan', 1000000, '2026-12-03 10:00:00');

    expect(dopOmzet('bulan-lalu')['total'])->toBe(500000.0)
        ->and(dopOmzet('bulan-ini')['total'])->toBe(1000000.0);

    $super = dopDashboard($this->superAdmin)->assertOk();
    $super->assertSee('Omzet bulan ini', false)->assertSee('Rp 1.000.000', false);
    expect($super->viewData('metrik')['omzet']['total'])->toBe(1000000.0);

    // "Lunas" tetap menurut status dan paid_at (pembayaran pertama): pesanan ini mulai bayar November, bukan Desember
    expect(DashboardMetrics::ringkasan('bulan-ini', true)['lunas']['jumlah'])->toBe(0)
        ->and(DashboardMetrics::ringkasan('bulan-lalu', true)['lunas']['jumlah'])->toBe(1);
});

it('grafik omzet per bulan memakai sumber yang sama dan jumlahnya sama dengan total omzet', function () {
    $dp = F::pesanan('DP');
    dopBayar($dp, 'dp', 500000, '2026-11-20 10:00:00');
    dopBayar($dp, 'pelunasan', 1000000, '2026-12-03 10:00:00');
    dopBayar(F::pesanan('FULL', ['email' => 'b@example.test']), 'penuh', 1500000, '2026-03-02 10:00:00');
    dopBayar(F::pesanan('FULL', ['email' => 'c@example.test']), 'penuh', 1500000, '2025-12-31 23:00:00'); // tahun lalu: di luar

    $omzet = dopOmzet('tahun-ini');
    $grafik = $omzet['grafik'];

    expect($grafik['labels'])->toHaveCount(12)
        ->and($grafik['labels'][0])->toBe('Jan 2026')
        ->and($grafik['nilai'][2])->toBe(1500000.0)    // Maret
        ->and($grafik['nilai'][10])->toBe(500000.0)    // November: DP
        ->and($grafik['nilai'][11])->toBe(1000000.0)   // Desember: pelunasan
        ->and(array_sum($grafik['nilai']))->toBe($omzet['total'])
        ->and($omzet['total'])->toBe(3000000.0);

    // Periode harian: satu angka per hari, jumlahnya = omzet periode
    $bulanIni = dopOmzet('bulan-ini');
    expect($bulanIni['grafik']['labels'])->toHaveCount(15)
        ->and($bulanIni['grafik']['nilai'][2])->toBe(1000000.0)   // 3 Des
        ->and(array_sum($bulanIni['grafik']['nilai']))->toBe($bulanIni['total']);
});

it('grafik omzet tampil hanya untuk super-admin dan tidak ada di cache admin biasa', function () {
    dopBayar(F::pesanan('FULL'), 'penuh', 1500000, '2026-12-03 10:00:00');

    dopDashboard($this->superAdmin)->assertOk()->assertSee('chart-omzet', false);

    $admin = dopDashboard($this->admin)->assertOk();
    $admin->assertDontSee('chart-omzet', false)->assertDontSee('Omzet', false);
    expect($admin->viewData('metrik'))->not->toHaveKey('omzet')
        ->and(serialize(DashboardMetrics::ringkasan('bulan-ini', false)))->not->toContain('omzet');
});

it('pembayaran yang di-void tidak terhitung dan menurunkan omzet bulan itu', function () {
    $pesanan = F::pesanan('DP');
    dopBayar($pesanan, 'dp', 500000, '2026-11-20 10:00:00');
    $pelunasan = dopBayar($pesanan, 'pelunasan', 1000000, '2026-12-03 10:00:00');
    expect(dopOmzet('bulan-ini')['total'])->toBe(1000000.0);

    F::layanan()->batalkan($pelunasan, 'Salah input nominal', $this->superAdmin);

    expect(dopOmzet('bulan-ini')['total'])->toBe(0.0)
        ->and(dopOmzet('bulan-lalu')['total'])->toBe(500000.0)
        // baris void tetap ada di tabel, hanya tidak dihitung
        ->and(PembayaranPesanan::query()->count())->toBe(2);
});

it('refund mengurangi omzet di bulan refund, bukan di bulan pembayaran aslinya', function () {
    $pesanan = F::pesanan('FULL');
    dopBayar($pesanan, 'penuh', 1500000, '2026-11-10 10:00:00');

    F::layanan()->catatRefund($pesanan, 300000, 'Peserta mengundurkan diri', $this->superAdmin, ['dibayar_at' => '2026-12-10 09:00:00']);
    Cache::flush();

    expect(dopOmzet('bulan-lalu')['total'])->toBe(1500000.0)
        ->and(dopOmzet('bulan-ini')['total'])->toBe(-300000.0);

    // Tahun ini: kedua bulan konsisten dengan totalnya
    $tahun = dopOmzet('tahun-ini');
    expect($tahun['grafik']['nilai'][10])->toBe(1500000.0)
        ->and($tahun['grafik']['nilai'][11])->toBe(-300000.0)
        ->and($tahun['total'])->toBe(1200000.0)
        ->and(array_sum($tahun['grafik']['nilai']))->toBe($tahun['total']);

    // Angka negatif tetap tampil rapi di kartu (tanda minus), bukan error
    dopDashboard($this->superAdmin)->assertOk()->assertSee('Rp -300.000', false);
});

it('omzet per program (program favorit) memakai pembayaran dan cocok dengan total omzet', function () {
    $besar = F::program(3000000, 1000000, 'Program Besar');
    $kecil = F::program(1000000, 300000, 'Program Kecil');

    // Program Besar: DP Nov (di luar 90 hari? tidak: 15 Des - 90 hari = 16 Sep) + pelunasan Des
    $a = F::pesanan('DP', ['id_program' => $besar->id, 'total_tagihan' => 3000000, 'harga' => 1000000]);
    dopBayar($a, 'dp', 1000000, '2026-11-20 10:00:00');
    dopBayar($a, 'pelunasan', 2000000, '2026-12-03 10:00:00');
    $b = F::pesanan('FULL', ['id_program' => $kecil->id, 'total_tagihan' => 1000000, 'harga' => 1000000, 'email' => 'k@example.test']);
    dopBayar($b, 'penuh', 1000000, '2026-12-05 10:00:00');
    // Lama sekali (di luar 90 hari): tidak masuk program favorit
    $c = F::pesanan('FULL', ['id_program' => $kecil->id, 'total_tagihan' => 1000000, 'harga' => 1000000, 'email' => 'l@example.test']);
    dopBayar($c, 'penuh', 1000000, '2026-06-01 10:00:00');

    $favorit = DashboardMetrics::ringkasan('bulan-ini', true)['program_favorit'];

    expect(array_column($favorit, 'label'))->toBe(['Program Besar', 'Program Kecil'])
        // Program Besar: 1.000.000 (DP) + 2.000.000 (pelunasan) = 3.000.000 uang diterima dalam 90 hari
        ->and(array_column($favorit, 'omzet'))->toBe([3000000.0, 1000000.0])
        // Jumlah transaksi tetap pesanan lunas menurut status: DP Program Besar dan penuh Program Kecil
        ->and(array_column($favorit, 'transaksi'))->toBe([1, 1])
        ->and(array_sum(array_column($favorit, 'omzet')))->toBe(4000000.0);
});

it('admin biasa melihat program favorit tanpa nominal', function () {
    dopBayar(F::pesanan('FULL'), 'penuh', 1500000, '2026-12-03 10:00:00');

    $favorit = DashboardMetrics::ringkasan('bulan-ini', false)['program_favorit'];

    expect($favorit)->toHaveCount(1)->and($favorit[0])->not->toHaveKey('omzet');
    dopDashboard($this->admin)->assertOk()->assertDontSee('1.500.000', false);
});

it('pengelompokan bulan memakai tanggal bayar WIB di batas bulan, bukan UTC', function () {
    // 30 Nov 23:30 WIB = 30 Nov 16:30 UTC: November di kedua zona
    dopBayar(F::pesanan('FULL', ['email' => 'a@example.test']), 'penuh', 100000, Carbon::parse('2026-11-30 16:30:00', 'UTC'));
    // 1 Des 00:30 WIB = 30 Nov 17:30 UTC: Desember menurut WIB, tetapi masih November menurut UTC
    dopBayar(F::pesanan('FULL', ['email' => 'b@example.test']), 'penuh', 200000, Carbon::parse('2026-11-30 17:30:00', 'UTC'));

    // Tersimpan sebagai jam dinding WIB
    expect(DB::table('pembayaran_pesanan')->orderBy('id')->pluck('dibayar_at')->all())
        ->toBe(['2026-11-30 23:30:00', '2026-12-01 00:30:00']);

    expect(dopOmzet('bulan-lalu')['total'])->toBe(100000.0)
        ->and(dopOmzet('bulan-ini')['total'])->toBe(200000.0);

    $tahun = dopOmzet('tahun-ini')['grafik']['nilai'];
    expect($tahun[10])->toBe(100000.0)->and($tahun[11])->toBe(200000.0);

    // Harian: 1 Des 00:30 jatuh pada hari pertama bulan ini
    expect(dopOmzet('bulan-ini')['grafik']['nilai'][0])->toBe(200000.0);
});

it('biaya layanan (admin_fee) tidak masuk omzet', function () {
    $pesanan = F::pesanan('FULL', ['harga' => 1000000, 'total_tagihan' => 1000000]);
    PembayaranPesanan::factory()->penuh(1000000)->midtrans('ORD-FEE-1', 'qris', 4440)
        ->create(['pesan_program_id' => $pesanan->id, 'dibayar_at' => '2026-12-04 10:00:00']);

    $response = dopDashboard($this->superAdmin)->assertOk();

    expect($response->viewData('metrik')['omzet']['total'])->toBe(1000000.0);
    $response->assertSee('Rp 1.000.000', false)->assertDontSee('1.004.440', false);
});

it('omzet basis kas: pembayaran pesanan batal atau terhapus tetap dihitung sampai refund atau void dicatat', function () {
    $batal = F::pesanan('FULL', ['email' => 'batal@example.test']);
    dopBayar($batal, 'penuh', 1500000, '2026-12-02 10:00:00');
    F::layanan()->tandaiBatal($batal, $this->admin);

    $dihapus = F::pesanan('FULL', ['email' => 'hapus@example.test']);
    dopBayar($dihapus, 'penuh', 1500000, '2026-12-03 10:00:00');
    $dihapus->delete();

    // Uang tetap diterima, jadi tetap omzet; uang yang sudah diterima baru berkurang lewat refund atau void
    expect(dopOmzet()['total'])->toBe(3000000.0);

    F::layanan()->catatRefund($batal, 1500000, 'Uang dikembalikan penuh', $this->superAdmin);
    Cache::flush();

    expect(dopOmzet()['total'])->toBe(1500000.0);
});

it('rata-rata nilai transaksi = omzet dibagi jumlah pembayaran masuk (refund tidak menambah jumlah)', function () {
    $a = F::pesanan('FULL', ['email' => 'a@example.test']);
    dopBayar($a, 'penuh', 1500000, '2026-12-02 10:00:00');
    $b = F::pesanan('DP', ['email' => 'b@example.test']);
    dopBayar($b, 'dp', 500000, '2026-12-03 10:00:00');
    dopBayar($b, 'pelunasan', 1000000, '2026-12-06 10:00:00');
    F::layanan()->catatRefund($a, 500000, 'Sebagian dikembalikan', $this->superAdmin, ['dibayar_at' => '2026-12-07 10:00:00']);
    Cache::flush();

    $omzet = dopOmzet();

    // 1.500.000 + 500.000 + 1.000.000 - 500.000 = 2.500.000 dari 3 pembayaran masuk
    expect($omzet['total'])->toBe(2500000.0)
        ->and($omzet['rata_rata'])->toBe(2500000.0 / 3);
});

// ---------------------------------------------------------------------------------------------------------------------
// Peringatan data: pesanan lunas tanpa catatan pembayaran (jendela migrate -> backfill) dan batal yang masih berduit
// ---------------------------------------------------------------------------------------------------------------------

it('pesanan lunas lama yang belum di-backfill dilaporkan sebagai tidak terhitung di omzet', function () {
    F::lama(['paid_at' => '2026-12-04 10:00:00']);   // lunas, belum punya baris pembayaran
    F::lama(['email' => 'g@example.test', 'harga' => 0, 'paid_at' => '2026-12-04 10:00:00']); // lunas tanpa nominal: tidak ada yang bisa dicatat
    dopBayar(F::pesanan('FULL', ['email' => 'ok@example.test']), 'penuh', 1500000, '2026-12-05 10:00:00');

    $omzet = dopOmzet();
    expect($omzet['tanpa_pembayaran'])->toBe(1)
        ->and($omzet['total'])->toBe(1500000.0);

    dopDashboard($this->superAdmin)->assertOk()
        ->assertSee('1 pesanan lunas belum punya catatan pembayaran', false)
        ->assertSee('pembayaran:backfill', false);

    // Setelah backfill peringatan hilang
    $this->artisan('pembayaran:backfill')->assertSuccessful();
    Cache::flush();
    expect(dopOmzet()['tanpa_pembayaran'])->toBe(0);
});

it('pesanan batal yang masih memegang uang diperingatkan; nominalnya hanya tampil untuk super-admin', function () {
    $batal = F::pesanan('FULL');
    dopBayar($batal, 'penuh', 1500000, '2026-12-02 10:00:00');
    F::layanan()->tandaiBatal($batal, $this->admin);

    $super = dopDashboard($this->superAdmin)->assertOk();
    $super->assertSee('1 pesanan batal masih tercatat menerima uang', false)->assertSee('Rp 1.500.000', false);
    expect($super->viewData('metrik')['batal_berbayar'])->toBe(['jumlah' => 1, 'nominal' => 1500000.0]);

    $admin = dopDashboard($this->admin)->assertOk();
    $admin->assertSee('1 pesanan batal masih tercatat menerima uang', false)->assertDontSee('1.500.000', false);
    expect($admin->viewData('metrik')['batal_berbayar'])->toBe(['jumlah' => 1]);

    // Setelah refund penuh, peringatan hilang
    F::layanan()->catatRefund($batal, 1500000, 'Dikembalikan', $this->superAdmin);
    dopDashboard($this->superAdmin)->assertOk()->assertDontSee('pesanan batal masih tercatat menerima uang', false);
});

// ---------------------------------------------------------------------------------------------------------------------
// Test 9: kartu Piutang DP
// ---------------------------------------------------------------------------------------------------------------------

/** Satu set pesanan DP dengan keadaan berbeda; mengembalikan peta nama => pesanan. */
function dopSiapkanPiutang(): array
{
    $dpPenuh = F::pesanan('DP', ['email' => 'dp1@example.test']);                  // sisa 1.000.000
    dopBayar($dpPenuh, 'dp', 500000, '2026-12-01 10:00:00');

    $sebagian = F::pesanan('DP', ['email' => 'dp2@example.test']);                 // dibayar 800.000, sisa 700.000
    dopBayar($sebagian, 'dp', 500000, '2026-12-01 10:00:00');
    dopBayar($sebagian, 'pelunasan', 300000, '2026-12-05 10:00:00');

    $lunas = F::pesanan('DP', ['email' => 'lunas@example.test']);                  // tidak ikut: sisa 0
    dopBayar($lunas, 'dp', 500000, '2026-12-01 10:00:00');
    dopBayar($lunas, 'pelunasan', 1000000, '2026-12-05 10:00:00');

    $batal = F::pesanan('DP', ['email' => 'batal@example.test']);                  // tidak ikut: canceled
    dopBayar($batal, 'dp', 500000, '2026-12-01 10:00:00');
    F::layanan()->tandaiBatal($batal, test()->admin);

    $dihapus = F::pesanan('DP', ['email' => 'hapus@example.test']);                 // tidak ikut: soft delete
    dopBayar($dihapus, 'dp', 500000, '2026-12-01 10:00:00');
    $dihapus->delete();

    $belumBayar = F::pesanan('DP', ['email' => 'proses@example.test']);             // tidak ikut: process_dp
    $penuh = F::pesanan('FULL', ['email' => 'penuh@example.test']);                 // tidak ikut: bukan DP
    dopBayar($penuh, 'penuh', 1500000, '2026-12-01 10:00:00');

    return compact('dpPenuh', 'sebagian', 'lunas', 'batal', 'dihapus', 'belumBayar', 'penuh');
}

it('kartu Piutang DP: jumlah dan nominal sisa tagihan nyata, tanpa canceled dan soft-deleted', function () {
    dopSiapkanPiutang();

    $piutang = DashboardMetrics::ringkasan('bulan-ini', true)['piutang_dp'];

    expect($piutang['jumlah'])->toBe(2)
        ->and($piutang['nominal'])->toBe(1700000.0)
        ->and($piutang['belum_dimigrasi'])->toBe(0);

    foreach ([$this->superAdmin, $this->admin] as $pengguna) {
        $response = dopDashboard($pengguna)->assertOk();
        $response->assertSee('Piutang DP', false)
            ->assertSee('Rp 1.700.000', false)
            ->assertSee('dari 2 pesanan DP', false)
            // estimasi #50 sudah diganti angka nyata
            ->assertDontSee('Sisa pelunasan DP', false)
            ->assertDontSee('Estimasi', false);
    }
});

it('kartu Piutang DP menaut ke daftar pendaftar dengan filter Ada sisa tagihan, dan jumlahnya sama dengan isi daftar', function () {
    dopSiapkanPiutang();

    $tautan = route('admin.pesan-program.index', ['ada_sisa' => 1]);
    dopDashboard($this->admin)->assertOk()->assertSee('href="'.e($tautan).'"', false);

    // Definisi tunggal: kartu dan daftar memakai PesanProgram::adaSisaTagihan()
    expect(DashboardMetrics::ringkasan('bulan-ini', false)['piutang_dp']['jumlah'])
        ->toBe(PesanProgram::query()->adaSisaTagihan()->count());

    $kolom = [['data' => 'nama'], ['data' => 'created_at'], ['data' => 'program.title'], ['data' => 'status']];
    $param = [
        'draw' => 1, 'start' => 0, 'length' => 100, 'ada_sisa' => 1,
        'search' => ['value' => '', 'regex' => 'false'],
        'columns' => array_map(fn ($k) => ['data' => $k['data'], 'name' => '', 'searchable' => 'true', 'orderable' => 'true', 'search' => ['value' => '', 'regex' => 'false']], $kolom),
        'order' => [['column' => 1, 'dir' => 'desc']],
    ];
    app()->forgetInstance('datatables.request');
    app()->forgetInstance('datatables');
    $daftar = $this->actingAs($this->admin)
        ->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'])
        ->get(route('admin.pesan-program.index').'?'.http_build_query($param))
        ->assertOk();

    expect($daftar->json('recordsFiltered'))->toBe(2);
});

it('Piutang DP menangani pesanan lama yang belum di-backfill (total_tagihan NULL) tanpa salah hitung', function () {
    dopSiapkanPiutang();
    // Pesanan lama paid_dp: DP 500.000 dari program 1.500.000 => sisa 1.000.000 menurut aturan backfill
    $lama = F::lama(['status' => 'paid_dp', 'harga' => 500000, 'email' => 'lama@example.test']);
    // Pesanan lama paid_dp tanpa program (hilang): tagihan = nominal, tidak ada sisa => tidak ikut
    F::lama(['status' => 'paid_dp', 'harga' => 500000, 'id_program' => 987654, 'email' => 'hilang@example.test']);
    // Pesanan lama lunas: tidak ikut
    F::lama(['email' => 'lunas-lama@example.test']);

    $piutang = DashboardMetrics::ringkasan('bulan-ini', true)['piutang_dp'];

    expect($piutang['jumlah'])->toBe(3)
        ->and($piutang['nominal'])->toBe(2700000.0)
        ->and($piutang['belum_dimigrasi'])->toBe(1);

    // Pemberitahuan di UI
    dopDashboard($this->admin)->assertOk()
        ->assertSee('1 pesanan lama belum dimigrasi', false)
        ->assertSee('pembayaran:backfill', false);

    // Setelah backfill angkanya tetap sama dan pemberitahuan hilang
    $this->artisan('pembayaran:backfill')->assertSuccessful();
    Cache::flush();
    $sesudah = DashboardMetrics::ringkasan('bulan-ini', true)['piutang_dp'];

    expect($sesudah)->toBe(['jumlah' => 3, 'nominal' => 2700000.0, 'belum_dimigrasi' => 0])
        ->and($lama->fresh()->sisaTagihan())->toBe(1000000);
});

it('kartu Piutang DP tetap tampil dengan nol bila tidak ada piutang', function () {
    $response = dopDashboard($this->admin)->assertOk();

    expect($response->viewData('metrik')['piutang_dp'])->toBe(['jumlah' => 0, 'nominal' => 0.0, 'belum_dimigrasi' => 0]);
    $response->assertSee('Piutang DP', false)->assertSee('dari 0 pesanan DP', false);
});

// ---------------------------------------------------------------------------------------------------------------------
// Cache: angka tidak basi setelah pembayaran ditulis
// ---------------------------------------------------------------------------------------------------------------------

it('cache dashboard dilupakan setelah pembayaran dicatat, di-void, atau dibatalkan', function () {
    $pesanan = F::pesanan('DP');

    expect(dopOmzet()['total'])->toBe(0.0)
        ->and(DashboardMetrics::ringkasan('bulan-ini', true)['piutang_dp']['jumlah'])->toBe(0);

    $dp = dopBayar($pesanan, 'dp', 500000, '2026-12-02 10:00:00');
    expect(dopOmzet()['total'])->toBe(500000.0)
        ->and(DashboardMetrics::ringkasan('bulan-ini', true)['piutang_dp'])->toMatchArray(['jumlah' => 1, 'nominal' => 1000000.0]);

    $pelunasan = dopBayar($pesanan, 'pelunasan', 1000000, '2026-12-03 10:00:00');
    expect(dopOmzet()['total'])->toBe(1500000.0)
        ->and(DashboardMetrics::ringkasan('bulan-ini', true)['piutang_dp']['jumlah'])->toBe(0);

    F::layanan()->batalkan($pelunasan, 'Salah input', $this->superAdmin);
    expect(dopOmzet()['total'])->toBe(500000.0)
        ->and(DashboardMetrics::ringkasan('bulan-ini', true)['piutang_dp']['jumlah'])->toBe(1);

    F::layanan()->tandaiBatal($pesanan, $this->admin);
    expect(DashboardMetrics::ringkasan('bulan-ini', true)['piutang_dp']['jumlah'])->toBe(0);

    // Dua peran memakai kunci cache berbeda, dua-duanya tidak basi
    expect(DashboardMetrics::ringkasan('bulan-ini', false)['piutang_dp']['jumlah'])->toBe(0);
});
