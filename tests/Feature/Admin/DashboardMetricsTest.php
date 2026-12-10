<?php

use App\Models\DataSertifikasi;
use App\Models\ESertif;
use App\Models\FbAds;
use App\Models\FbMessage;
use App\Models\PembayaranPesanan;
use App\Models\PesanProgram;
use App\Models\Peserta;
use App\Models\Program;
use App\Models\ProgramSchedule;
use App\Models\Schema as SkemaSertifikasi;
use App\Models\SertifikatKompetensi;
use App\Models\User;
use App\Services\Payment\MidtransPaymentService;
use App\Support\DashboardMetrics;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

/**
 * PR-8: dashboard admin/super-admin sesuai data riil (D1-D10, R7).
 * Definisi angka ada di App\Support\DashboardMetrics; test ini mengunci definisi itu.
 *
 * Waktu dibekukan di Selasa 15 Des 2026 10:00 WIB (minggu berjalan: 14-20 Des).
 */
beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-15 10:00:00', 'Asia/Jakarta'));
    Cache::flush();

    foreach (['super-admin', 'admin', 'alumni', 'guest'] as $role) {
        Role::findOrCreate($role);
    }
    $this->superAdmin = User::factory()->create();
    $this->superAdmin->assignRole('super-admin');
    $this->adminBiasa = User::factory()->create();
    $this->adminBiasa->assignRole('admin');
});

afterEach(function () {
    Carbon::setTestNow();
});

function dbmProgram(string $judul = 'Program Uji', int $harga = 3000000): Program
{
    return Program::firstOrCreate(['title' => $judul], ['harga' => $harga, 'content' => 'x', 'status' => 'active']);
}

/** Buat pesanan; default lunas penuh Rp1.000.000 yang dibayar sekarang. */
function dbmPesanan(array $atribut = []): PesanProgram
{
    static $urut = 0;
    $urut++;

    $atribut += [
        'id_program' => dbmProgram()->id,
        'nama' => 'Peserta '.$urut, 'email' => 'peserta'.$urut.'@example.test', 'no_hp' => '0812000'.$urut,
        'tempat_lahir' => 'Bandung', 'tgl_lahir' => '1995-03-04', 'jenis_kelamin' => 'Perempuan',
        'alamat_ktp' => 'Jl. KTP 1', 'alamat_domisili' => 'Jl. Domisili 2', 'pendidikan' => 'S1',
        'status' => 'paid_full', 'harga' => 1000000, 'admin_fee' => 0,
        'created_at' => now(), 'updated_at' => now(),
    ];
    // Pesanan lunas selalu punya paid_at kecuali diatur lain
    if (! array_key_exists('paid_at', $atribut) && in_array($atribut['status'], ['paid_full', 'paid_dp', 'full', 'dp'], true)) {
        $atribut['paid_at'] = now();
    }

    $pesanan = PesanProgram::unguarded(fn () => PesanProgram::create($atribut));

    // Riwayat Pembayaran: omzet dihitung dari baris pembayaran, bukan dari kolom harga/paid_at. Pesanan lunas buatan
    // helper ini diberi satu baris pembayaran senilai `harga` pada tanggal paid_at (bentuk pesanan baru/hasil backfill),
    // dan total_tagihan/total_dibayar yang cocok, supaya assertion lama (omzet = SUM harga pesanan lunas) tetap bermakna.
    // Sengaja bukan lewat resolver backfill: pesanan `harga` < harga program berstatus paid_full akan dibaca sebagai
    // "dulu DP lalu diubah Full" (dua baris), padahal tes lama memakai harga bebas. $atribut['total_tagihan'] yang diisi
    // eksplisit menimpa tagihan bawaan (mis. DP yang sisanya sudah dipotong).
    $lunas = in_array($atribut['status'], ['paid_full', 'paid_dp', 'full', 'dp'], true)
        && ($atribut['payment_type'] ?? null) !== 'free'
        && (int) $atribut['harga'] > 0;

    if ($lunas) {
        $dp = in_array($atribut['status'], ['paid_dp', 'dp'], true);
        $hargaProgram = (int) Program::withTrashed()->whereKey($atribut['id_program'])->value('harga');

        PembayaranPesanan::factory()->{$dp ? 'dp' : 'penuh'}((int) $atribut['harga'])->migrasi()->create([
            'pesan_program_id' => $pesanan->id,
            'admin_fee' => (int) $atribut['admin_fee'],
            'dibayar_at' => $atribut['paid_at'] ?? $atribut['created_at'],
        ]);

        DB::table('pesan_programs')->where('id', $pesanan->id)->update([
            'total_tagihan' => $atribut['total_tagihan'] ?? ($dp ? max($hargaProgram, (int) $atribut['harga']) : (int) $atribut['harga']),
            'total_dibayar' => (int) $atribut['harga'],
        ]);
    }

    return $pesanan->fresh();
}

function dbmDashboard(User $user, array $query = [])
{
    return test()->actingAs($user)->get(route('dashboard', $query));
}

// ---------------------------------------------------------------------
// E.4 butir 1-6 (test wajib dokumen)
// ---------------------------------------------------------------------

test('D2: pesanan gratis tidak masuk Lunas maupun Omzet dan dihitung terpisah', function () {
    dbmPesanan(['harga' => 1000000]);
    // Gratis: harga sengaja diisi agar jelas yang dikecualikan adalah payment_type, bukan nominalnya
    dbmPesanan(['harga' => 500000, 'payment_type' => 'free', 'midtrans_status' => 'free']);
    dbmPesanan(['harga' => 0, 'payment_type' => 'free', 'midtrans_status' => 'free']);

    expect(DashboardMetrics::lunas()->count())->toBe(1)
        ->and(DashboardMetrics::gratis()->count())->toBe(2);

    $metrik = dbmDashboard($this->superAdmin)->assertOk()->viewData('metrik');

    expect($metrik['lunas']['jumlah'])->toBe(1)
        ->and($metrik['gratis'])->toBe(2)
        ->and($metrik['omzet']['total'])->toBe(1000000.0);
});

test('D1: pesanan canceled dan process lebih dari 72 jam tidak masuk Menunggu bayar aktif', function () {
    dbmPesanan(['status' => 'process_full', 'harga' => 1000000, 'created_at' => now()->subHours(1)]);
    dbmPesanan(['status' => 'process_dp', 'harga' => 500000, 'created_at' => now()->subHours(71)]);
    // Menggantung: ditinggal lebih dari 72 jam
    dbmPesanan(['status' => 'process_full', 'created_at' => now()->subHours(73)]);
    dbmPesanan(['status' => 'process_dp', 'created_at' => now()->subYears(2)]);
    // Batal tidak pernah aktif, sebaru apa pun
    dbmPesanan(['status' => 'canceled', 'created_at' => now()->subHour()]);
    dbmPesanan(['status' => 'paid_full']);

    expect(DashboardMetrics::menungguAktif()->count())->toBe(2)
        ->and(DashboardMetrics::menggantung()->count())->toBe(2)
        ->and(DashboardMetrics::batal()->count())->toBe(1);

    $response = dbmDashboard($this->superAdmin)->assertOk();
    $metrik = $response->viewData('metrik');

    expect($metrik['menunggu_aktif'])->toBe(2)
        ->and($metrik['menggantung'])->toBe(2)
        ->and($metrik['batal'])->toBe(1);

    $response->assertSee('Menunggu bayar (aktif): 2', false)
        ->assertSee('Menggantung (&gt; 72 jam): 2', false);
});

test('D3: omzet menurut tanggal bayar, dibuat bulan lalu lunas bulan ini masuk omzet bulan ini', function () {
    // Dibuat 20 Nov, lunas 3 Des: omzet Desember
    dbmPesanan(['harga' => 1000000, 'created_at' => '2026-11-20 09:00:00', 'paid_at' => '2026-12-03 09:00:00']);
    // Dibuat 2 Des, lunas 25 Nov: bukan omzet Desember (dan di luar MTD pembanding 1-15 Nov)
    dbmPesanan(['harga' => 700000, 'created_at' => '2026-12-02 09:00:00', 'paid_at' => '2026-11-25 09:00:00']);
    // Dibuat dan lunas 10 Nov: pembanding MTD (1-15 Nov)
    dbmPesanan(['harga' => 400000, 'created_at' => '2026-11-10 09:00:00', 'paid_at' => '2026-11-10 09:00:00']);

    $omzet = dbmDashboard($this->superAdmin)->assertOk()->viewData('metrik')['omzet'];

    expect($omzet['total'])->toBe(1000000.0)
        ->and($omzet['sebelumnya'])->toBe(400000.0)
        ->and($omzet['persen'])->toBe(150.0);

    $bulanLalu = dbmDashboard($this->superAdmin, ['periode' => 'bulan-lalu'])->viewData('metrik')['omzet'];

    expect($bulanLalu['total'])->toBe(1100000.0);
});

test('D3: omzet tidak menyertakan admin_fee', function () {
    dbmPesanan(['harga' => 1000000, 'admin_fee' => 4440]);
    dbmPesanan(['harga' => 500000, 'admin_fee' => 3500, 'status' => 'paid_dp']);

    $response = dbmDashboard($this->superAdmin)->assertOk();

    expect($response->viewData('metrik')['omzet']['total'])->toBe(1500000.0);
    $response->assertSee('Rp 1.500.000', false)
        ->assertDontSee('1.507.940', false)
        ->assertDontSee('1.504.440', false);
});

test('D3: admin biasa tidak melihat kartu omzet dan rata-rata, tetapi melihat Piutang DP', function () {
    dbmPesanan(['harga' => 1234567]);
    // DP Rp500.000 dari tagihan Rp3.000.000: piutang (sisa tagihan nyata) Rp2.500.000
    dbmPesanan(['harga' => 500000, 'status' => 'paid_dp']);

    $response = dbmDashboard($this->adminBiasa)->assertOk();

    // Omzet, rata-rata transaksi, dan angka nominal omzet tidak boleh ada di HTML admin biasa
    foreach (['Omzet', 'omzet', 'Rata-rata nilai transaksi', 'paid_at', '1.234.567', '1.734.567', '867.284'] as $teks) {
        $response->assertDontSee($teks, false);
    }
    // Admin tetap mendapat jumlah transaksi lunas
    $response->assertSee('Transaksi lunas bulan ini', false);
    expect($response->viewData('metrik'))->not->toHaveKey('omzet');

    // Kartu Piutang DP (sisa tagihan nyata, menggantikan estimasi #50) tampil juga untuk admin biasa
    $response->assertSee('Piutang DP', false)
        ->assertDontSee('Estimasi', false)
        ->assertSee('Rp 2.500.000', false)
        ->assertSee('dari 1 pesanan DP', false);
    expect($response->viewData('metrik')['piutang_dp'])->toBe(['jumlah' => 1, 'nominal' => 2500000.0, 'belum_dimigrasi' => 0]);

    // Super-admin melihat semuanya
    $super = dbmDashboard($this->superAdmin)->assertOk();
    $super->assertSee('Omzet bulan ini', false)
        ->assertSee('Rata-rata nilai transaksi', false)
        // Teks bantu singkat (pada 390 px kalimat panjang membungkus tujuh baris dan membuat kartu 69 px lebih tinggi dari tetangganya);
        // rinciannya (DP dan pelunasan dihitung terpisah, bukan omzet dibagi pesanan lunas) pindah ke tooltip title. Tidak melonggarkan
        // isi penjelasan: pembaginya tetap disebut, hanya tempatnya berbeda.
        ->assertSee('>omzet / jumlah pembayaran masuk<', false)
        ->assertDontSee('omzet dibagi jumlah pembayaran masuk (DP dan pelunasan dihitung terpisah)', false)
        ->assertSee('title="Omzet dibagi jumlah pembayaran masuk. DP dan pelunasan dihitung terpisah, jadi angka ini bukan omzet dibagi jumlah pesanan lunas."', false)
        ->assertSee('Piutang DP', false)
        ->assertSee('Rp 1.734.567', false)
        ->assertSee('Rp 867.284', false)
        ->assertSee('Rp 2.500.000', false);
    expect($super->viewData('metrik')['piutang_dp'])->toBe(['jumlah' => 1, 'nominal' => 2500000.0, 'belum_dimigrasi' => 0]);
});

test('D3: cache dipisah per peran, omzet super-admin tidak bocor ke admin biasa lewat cache', function () {
    dbmPesanan(['harga' => 2468000]);
    dbmPesanan(['harga' => 500000, 'status' => 'paid_dp']); // piutang DP 3.000.000 - 500.000 = 2.500.000

    // Super-admin membuka lebih dulu sehingga hasilnya masuk cache
    dbmDashboard($this->superAdmin)->assertOk()->assertSee('Rp 2.968.000', false);

    $admin = dbmDashboard($this->adminBiasa)->assertOk();
    $admin->assertDontSee('2.468.000', false)->assertDontSee('2.968.000', false)->assertDontSee('Omzet', false);
    expect($admin->viewData('metrik'))->not->toHaveKey('omzet');
    // Kartu Piutang DP tetap ada untuk admin, tetapi tidak membawa data omzet
    $admin->assertSee('Rp 2.500.000', false)->assertSee('Piutang DP', false);

    // Sebaliknya: admin membuka lebih dulu, super-admin tetap mendapat omzet (kunci cache terpisah)
    Cache::flush();
    $admin = dbmDashboard($this->adminBiasa)->assertOk();
    expect($admin->viewData('metrik'))->not->toHaveKey('omzet');
    $super = dbmDashboard($this->superAdmin)->assertOk();
    expect($super->viewData('metrik')['omzet']['total'])->toBe(2968000.0);
    $super->assertSee('Rp 2.968.000', false);

    // Payload yang disimpan untuk admin tidak memuat omzet sama sekali
    expect(serialize(DashboardMetrics::ringkasan('bulan-ini', false)))
        ->not->toContain('omzet')->not->toContain('rata_rata')->not->toContain('2968000');
});

test('E.4: angka dashboard sama dengan query SQL manual pada data seed satu bulan', function () {
    // Data seed campuran: lunas penuh/DP/legacy, gratis, batal, menunggu, menggantung, bulan lalu, terhapus
    $seed = [
        ['harga' => 1500000, 'admin_fee' => 4440, 'paid_at' => '2026-12-01 00:00:00'],
        ['harga' => 2500000, 'paid_at' => '2026-12-05 08:30:00'],
        ['harga' => 750000, 'status' => 'paid_dp', 'paid_at' => '2026-12-09 12:00:00'],
        ['harga' => 600000, 'status' => 'full', 'paid_at' => '2026-12-12 12:00:00'],
        ['harga' => 300000, 'status' => 'dp', 'paid_at' => '2026-12-15 09:59:00'],
        ['harga' => 900000, 'paid_at' => '2026-11-30 23:59:59'],               // bulan lalu
        ['harga' => 0, 'payment_type' => 'free', 'paid_at' => '2026-12-06 10:00:00'],
        ['harga' => 800000, 'status' => 'canceled', 'paid_at' => null],
        ['harga' => 800000, 'status' => 'process_full', 'paid_at' => null],
        ['harga' => 800000, 'status' => 'process_dp', 'paid_at' => null, 'created_at' => '2026-09-01 10:00:00'],
    ];
    foreach ($seed as $baris) {
        dbmPesanan($baris);
    }
    dbmPesanan(['harga' => 5000000, 'paid_at' => '2026-12-04 10:00:00'])->delete(); // soft delete: bukan Lunas, tetapi uangnya tetap omzet kas

    // Query SQL manual. "Lunas" (jumlah pesanan) tetap menurut status dan paid_at, tanpa pesanan terhapus.
    $manual = DB::selectOne(
        "SELECT COUNT(*) AS transaksi FROM pesan_programs
         WHERE status IN ('paid_full','paid_dp','full','dp')
           AND (payment_type IS NULL OR payment_type <> 'free')
           AND paid_at >= ? AND paid_at <= ?
           AND deleted_at IS NULL",
        ['2026-12-01 00:00:00', '2026-12-15 10:00:00']
    );
    // Omzet = uang diterima: pembayaran yang berlaku menurut tanggal bayar (refund negatif). Tidak memandang status
    // pesanan, jadi pembayaran pesanan yang di-soft-delete (5.000.000, 4 Des) tetap terhitung sampai di-void/refund.
    $kas = DB::selectOne(
        "SELECT COUNT(*) AS pembayaran,
                SUM(CASE WHEN jenis = 'refund' THEN -nominal ELSE nominal END) AS omzet
         FROM pembayaran_pesanan
         WHERE dibatalkan_at IS NULL AND dibayar_at >= ? AND dibayar_at <= ?",
        ['2026-12-01 00:00:00', '2026-12-15 10:00:00']
    );

    $response = dbmDashboard($this->superAdmin)->assertOk();
    $metrik = $response->viewData('metrik');

    expect($manual->transaksi)->toBe(5)
        ->and((float) $kas->omzet)->toBe(10650000.0)
        ->and($metrik['lunas']['jumlah'])->toBe((int) $manual->transaksi)
        ->and($metrik['omzet']['total'])->toBe((float) $kas->omzet)
        ->and($metrik['omzet']['rata_rata'])->toBe(10650000.0 / (int) $kas->pembayaran);

    // Angka yang sama tampil di HTML
    $response->assertSee('Rp 10.650.000', false)->assertSee('Rp 1.775.000', false);
});

// ---------------------------------------------------------------------
// D1: menggantung dan tombol Tandai batal massal
// ---------------------------------------------------------------------

test('D1: tandai batal massal ditolak 403 untuk admin biasa dan tidak mengubah data', function () {
    $menggantung = dbmPesanan(['status' => 'process_full', 'created_at' => now()->subDays(10)]);

    $this->actingAs($this->adminBiasa)
        ->post(route('admin.dashboard.tandai-batal-menggantung'))
        ->assertForbidden();

    expect($menggantung->fresh()->status)->toBe('process_full');
});

test('D1: tandai batal massal ditolak untuk tamu dan user tanpa peran admin', function () {
    $this->post(route('admin.dashboard.tandai-batal-menggantung'))->assertRedirect(route('login'));

    $biasa = User::factory()->create();
    $biasa->assignRole('guest');
    $this->actingAs($biasa)->post(route('admin.dashboard.tandai-batal-menggantung'))->assertForbidden();
});

test('D1: konfirmasi Tandai batal massal tetap berupa satu literal JS utuh berisi jam aktif (setelah dipindah ke @js)', function () {
    dbmPesanan(['status' => 'process_full', 'created_at' => now()->subDays(10)]);

    $html = dbmDashboard($this->superAdmin)->getContent();
    $jam = DashboardMetrics::jamAktif();

    // Keluaran sama dengan sebelum @js (jam aktif bilangan bulat), jadi tes ini menjaga agar perubahan tidak merusak
    // tombolnya; larangan menyisipkan {{ }} mentah ke string confirm dijaga tes repo-wide di EnrollmentLmsAmanTest.
    expect($html)->toMatch('/onsubmit="return confirm\(\'Tandai batal semua pesanan menggantung \(belum dibayar lebih dari '.$jam.' jam dan [^"]*data pesanan tidak dihapus\.\'\);"/');
});

test('D1: super-admin menandai batal hanya pesanan menggantung', function () {
    $menggantung1 = dbmPesanan(['status' => 'process_full', 'created_at' => now()->subHours(73)]);
    $menggantung2 = dbmPesanan(['status' => 'process_dp', 'created_at' => now()->subYear()]);
    $aktif = dbmPesanan(['status' => 'process_full', 'created_at' => now()->subHours(5)]);
    $lunas = dbmPesanan(['status' => 'paid_full', 'created_at' => now()->subDays(30)]);
    $dpLunas = dbmPesanan(['status' => 'paid_dp', 'created_at' => now()->subDays(30)]);
    $batal = dbmPesanan(['status' => 'canceled', 'created_at' => now()->subDays(30)]);

    // Buka dulu supaya hasil lama masuk cache; setelah aksi angka harus langsung segar
    expect(dbmDashboard($this->superAdmin)->viewData('metrik')['menggantung'])->toBe(2);

    $this->actingAs($this->superAdmin)
        ->post(route('admin.dashboard.tandai-batal-menggantung'))
        ->assertRedirect(route('dashboard'))
        ->assertSessionHas('success', '2 pesanan menggantung ditandai batal.');

    expect($menggantung1->fresh()->status)->toBe('canceled')
        ->and($menggantung2->fresh()->status)->toBe('canceled')
        ->and($aktif->fresh()->status)->toBe('process_full')
        ->and($lunas->fresh()->status)->toBe('paid_full')
        ->and($dpLunas->fresh()->status)->toBe('paid_dp')
        ->and($batal->fresh()->status)->toBe('canceled');

    $metrik = dbmDashboard($this->superAdmin)->viewData('metrik');
    // Batal periode ini: hanya menggantung1 (dibuat 12 Des); menggantung2 dibuat setahun lalu dan batal lama di luar periode
    expect($metrik['menggantung'])->toBe(0)->and($metrik['batal'])->toBe(1);
});

test('D1: pesanan Midtrans settlement tetapi nominal tidak cocok tidak ikut dibatalkan massal', function () {
    // Jalur nyata: Midtrans mengabarkan settlement, nominal salah, status tetap process_full dan paid_at null
    $uangMasuk = dbmPesanan(['status' => 'process_full', 'harga' => 1000000, 'created_at' => now()->subDays(9)]);
    $hasil = app(MidtransPaymentService::class)->apply($uangMasuk, (object) [
        'transaction_status' => 'settlement', 'gross_amount' => '1000.00', 'payment_type' => 'qris',
    ]);
    expect($hasil)->toBe(MidtransPaymentService::RESULT_AMOUNT_MISMATCH);

    $uangMasuk = $uangMasuk->fresh();
    expect($uangMasuk->status)->toBe('process_full')
        ->and($uangMasuk->midtrans_status)->toBe('settlement')
        ->and($uangMasuk->paid_at)->toBeNull();

    // capture (mis. menunggu review fraud) juga berarti uang sudah ditahan, bukan ditinggal
    $capture = dbmPesanan(['status' => 'process_dp', 'created_at' => now()->subDays(20), 'midtrans_status' => 'capture']);
    // Ditinggal sungguhan: belum pernah ada kabar uang masuk (null, pending, expire)
    $kosong = dbmPesanan(['status' => 'process_full', 'created_at' => now()->subDays(9)]);
    $pending = dbmPesanan(['status' => 'process_full', 'created_at' => now()->subDays(9), 'midtrans_status' => 'pending']);
    $expire = dbmPesanan(['status' => 'process_dp', 'created_at' => now()->subDays(9), 'midtrans_status' => 'expire']);

    expect(DashboardMetrics::menggantung()->count())->toBe(3)
        ->and(DashboardMetrics::perluDicek()->count())->toBe(2);

    $metrik = dbmDashboard($this->superAdmin)->assertOk()
        ->assertSee('Perlu dicek (uang masuk): 2', false)
        ->assertSee('Menggantung (&gt; 72 jam): 3', false)
        ->viewData('metrik');
    expect($metrik['menggantung'])->toBe(3)->and($metrik['perlu_dicek'])->toBe(2);

    $this->actingAs($this->superAdmin)
        ->post(route('admin.dashboard.tandai-batal-menggantung'))
        ->assertSessionHas('success', '3 pesanan menggantung ditandai batal.');

    expect($uangMasuk->fresh()->status)->toBe('process_full')
        ->and($capture->fresh()->status)->toBe('process_dp')
        ->and($kosong->fresh()->status)->toBe('canceled')
        ->and($pending->fresh()->status)->toBe('canceled')
        ->and($expire->fresh()->status)->toBe('canceled')
        ->and(DashboardMetrics::perluDicek()->count())->toBe(2);
});

test('D1: tombol Tandai batal hanya tampil untuk super-admin dan membawa konfirmasi', function () {
    dbmPesanan(['status' => 'process_full', 'created_at' => now()->subDays(5)]);
    $url = route('admin.dashboard.tandai-batal-menggantung');

    dbmDashboard($this->superAdmin)->assertOk()
        ->assertSee($url, false)
        ->assertSee('Tandai batal', false)
        ->assertSee('return confirm(', false);

    dbmDashboard($this->adminBiasa)->assertOk()
        ->assertDontSee($url, false)
        ->assertDontSee('Tandai batal', false)
        // Angka menggantung tetap terlihat oleh admin sebagai informasi
        ->assertSee('Menggantung (&gt; 72 jam): 1', false);
});

test('D1: dialog Tandai batal tidak memuat angka dari cache, jumlah pasti dilaporkan setelah aksi', function () {
    foreach (range(1, 3) as $i) {
        dbmPesanan(['status' => 'process_full', 'created_at' => now()->subDays(5)]);
    }
    // Buka sekali supaya angka menggantung (3) masuk cache 5 menit
    expect(dbmDashboard($this->superAdmin)->viewData('metrik')['menggantung'])->toBe(3);

    // Dua pesanan lagi menjadi menggantung sebelum cache habis: aksi akan membatalkan 5, bukan 3
    foreach (range(1, 2) as $i) {
        dbmPesanan(['status' => 'process_dp', 'created_at' => now()->subDays(6)]);
    }

    $html = dbmDashboard($this->superAdmin)->assertOk()->getContent();
    // Badge masih angka cache, dan itu memang cara kerja cache
    expect($html)->toContain('Menggantung (&gt; 72 jam): 3');

    // Dialog konfirmasi tidak boleh menjanjikan angka (hanya batas 72 jam yang boleh ada)
    expect(preg_match("/onsubmit=\"return confirm\('(.*?)'\);\"/s", $html, $dialog))->toBe(1);
    expect($dialog[1])->toContain('semua pesanan menggantung')->toContain('lebih dari 72 jam')
        ->and(preg_match('/\d/', str_replace('72', '', $dialog[1])))->toBe(0);

    // Yang dibatalkan = kondisi saat aksi (5), dan jumlah pasti itu yang dilaporkan
    $this->actingAs($this->superAdmin)
        ->post(route('admin.dashboard.tandai-batal-menggantung'))
        ->assertSessionHas('success', '5 pesanan menggantung ditandai batal.');
    expect(DashboardMetrics::menggantung()->count())->toBe(0);
});

// ---------------------------------------------------------------------
// D3: kartu, rata-rata, estimasi sisa pelunasan DP
// ---------------------------------------------------------------------

test('D3: rata-rata nilai transaksi dan piutang DP', function () {
    $program = dbmProgram('Program DP', 3000000);

    dbmPesanan(['id_program' => $program->id, 'harga' => 1000000]);
    dbmPesanan(['id_program' => $program->id, 'harga' => 2000000]);
    // DP lunas: sisa tagihan 3.000.000 - 1.000.000 = 2.000.000
    dbmPesanan(['id_program' => $program->id, 'harga' => 1000000, 'status' => 'paid_dp']);
    // DP yang tagihannya sudah dipotong 200.000 (anggap lunas sebagian): sisa 2.800.000 - 1.000.000 = 1.800.000
    dbmPesanan(['id_program' => $program->id, 'harga' => 1000000, 'status' => 'paid_dp', 'discount_amount' => 200000, 'total_tagihan' => 2800000]);
    // Nilai lama 'dp' ikut dihitung
    dbmPesanan(['id_program' => $program->id, 'harga' => 500000, 'status' => 'dp']);
    // Nominal DP sudah menutup tagihan (data aneh): sisa 0 = bukan piutang, tidak dihitung dan tidak ada di filter Ada sisa tagihan
    dbmPesanan(['id_program' => $program->id, 'harga' => 3500000, 'status' => 'paid_dp']);
    // Bukan DP lunas: tidak ikut
    dbmPesanan(['id_program' => $program->id, 'harga' => 1000000, 'status' => 'process_dp']);
    dbmPesanan(['id_program' => $program->id, 'harga' => 1000000, 'status' => 'paid_full', 'paid_at' => '2026-12-02 10:00:00']);

    $response = dbmDashboard($this->superAdmin)->assertOk();
    $omzet = $response->viewData('metrik')['omzet'];

    // Lunas bulan ini: 1M + 2M + 1M + 1M + 0.5M + 3.5M + 1M = 10M dari 7 transaksi
    expect($response->viewData('metrik')['lunas']['jumlah'])->toBe(7)
        ->and($omzet['total'])->toBe(10000000.0)
        ->and(round($omzet['rata_rata']))->toBe(round(10000000 / 7))
        ->and($response->viewData('metrik')['piutang_dp'])->toBe(['jumlah' => 3, 'nominal' => 2000000.0 + 1800000.0 + 2500000.0, 'belum_dimigrasi' => 0]);

    $response->assertSee('Piutang DP', false)->assertSee('Rp 6.300.000', false);
});

// ---------------------------------------------------------------------
// D4: grafik dua garis
// ---------------------------------------------------------------------

test('D4: grafik pendaftaran unik per email dan program per hari, garis lunas per paid_at', function () {
    $p1 = dbmProgram('Program Satu');
    $p2 = dbmProgram('Program Dua');

    // 10 Des: klik ganda (email sama, beda huruf besar) pada program sama = 1; program lain = 1; email lain = 1
    dbmPesanan(['id_program' => $p1->id, 'email' => 'a@example.test', 'status' => 'canceled', 'created_at' => '2026-12-10 08:00:00']);
    dbmPesanan(['id_program' => $p1->id, 'email' => 'A@Example.test ', 'status' => 'process_full', 'created_at' => '2026-12-10 08:05:00']);
    dbmPesanan(['id_program' => $p2->id, 'email' => 'a@example.test', 'status' => 'process_full', 'created_at' => '2026-12-10 09:00:00']);
    dbmPesanan(['id_program' => $p1->id, 'email' => 'b@example.test', 'status' => 'process_full', 'created_at' => '2026-12-10 11:00:00']);
    // Hari berikutnya orang yang sama mendaftar lagi: dihitung lagi
    dbmPesanan(['id_program' => $p1->id, 'email' => 'a@example.test', 'status' => 'process_full', 'created_at' => '2026-12-11 08:00:00']);
    // Dibuat 12 Des tetapi lunas 14 Des
    dbmPesanan(['id_program' => $p1->id, 'email' => 'c@example.test', 'created_at' => '2026-12-12 08:00:00', 'paid_at' => '2026-12-14 08:00:00']);
    // Lunas 14 Des (dua), gratis 14 Des (tidak masuk garis lunas)
    dbmPesanan(['id_program' => $p2->id, 'email' => 'd@example.test', 'created_at' => '2026-12-14 07:00:00', 'paid_at' => '2026-12-14 07:30:00']);
    dbmPesanan(['id_program' => $p2->id, 'email' => 'e@example.test', 'created_at' => '2026-12-14 07:00:00', 'paid_at' => '2026-12-14 07:30:00', 'payment_type' => 'free', 'harga' => 0]);
    // Di luar bulan berjalan
    dbmPesanan(['email' => 'f@example.test', 'created_at' => '2026-11-30 08:00:00', 'paid_at' => '2026-11-30 09:00:00']);

    $grafik = dbmDashboard($this->adminBiasa)->assertOk()->viewData('metrik')['grafik'];

    expect($grafik['labels'])->toHaveCount(15)
        ->and($grafik['labels'][0])->toBe('01 Des')
        ->and($grafik['labels'][9])->toBe('10 Des')
        ->and($grafik['masuk'][9])->toBe(3)
        ->and($grafik['masuk'][10])->toBe(1)
        ->and($grafik['masuk'][11])->toBe(1)
        ->and($grafik['masuk'][13])->toBe(2)   // 14 Des: d dan e
        ->and($grafik['masuk'][14])->toBe(0)
        ->and(array_sum($grafik['masuk']))->toBe(7)
        ->and($grafik['lunas'][13])->toBe(2)   // c dan d; e gratis tidak dihitung
        ->and(array_sum($grafik['lunas']))->toBe(2);
});

test('D4: periode tahun ini dikelompokkan per bulan', function () {
    dbmPesanan(['created_at' => '2026-02-10 08:00:00', 'paid_at' => '2026-03-02 08:00:00']);
    dbmPesanan(['created_at' => '2026-12-02 08:00:00', 'paid_at' => '2026-12-03 08:00:00']);

    $grafik = dbmDashboard($this->adminBiasa, ['periode' => 'tahun-ini'])->assertOk()->viewData('metrik')['grafik'];

    expect($grafik['labels'])->toHaveCount(12)
        ->and($grafik['labels'][0])->toBe('Jan 2026')
        ->and($grafik['masuk'][1])->toBe(1)
        ->and($grafik['lunas'][2])->toBe(1)
        ->and($grafik['masuk'][11])->toBe(1)
        ->and($grafik['lunas'][11])->toBe(1);
});

// ---------------------------------------------------------------------
// D5: program favorit
// ---------------------------------------------------------------------

test('D5: program favorit pesanan lunas 90 hari menurut omzet, program terhapus berlabel', function () {
    $kecil = dbmProgram('Program Kecil');
    $besar = dbmProgram('Program Besar');
    $lama = dbmProgram('Program Lama');
    $softDelete = dbmProgram('Program Dihapus Lunak');
    $hardDelete = dbmProgram('Program Dihapus Permanen');

    // Kecil: 3 transaksi x 400rb = 1,2 jt (terbanyak transaksi); Besar: 1 x 2 jt (omzet tertinggi di program hidup)
    foreach (range(1, 3) as $i) {
        dbmPesanan(['id_program' => $kecil->id, 'harga' => 400000, 'paid_at' => now()->subDays(5)]);
    }
    dbmPesanan(['id_program' => $besar->id, 'harga' => 2000000, 'paid_at' => now()->subDays(80)]);
    // Di luar 90 hari, batal, gratis, dan belum bayar tidak dihitung
    dbmPesanan(['id_program' => $lama->id, 'harga' => 9000000, 'paid_at' => now()->subDays(91)]);
    dbmPesanan(['id_program' => $lama->id, 'harga' => 9000000, 'status' => 'canceled', 'paid_at' => null]);
    dbmPesanan(['id_program' => $lama->id, 'harga' => 9000000, 'status' => 'process_full', 'paid_at' => null]);
    dbmPesanan(['id_program' => $lama->id, 'harga' => 9000000, 'payment_type' => 'free']);
    // Program terhapus
    dbmPesanan(['id_program' => $softDelete->id, 'harga' => 3000000]);
    dbmPesanan(['id_program' => $hardDelete->id, 'harga' => 2500000]);
    $softDelete->delete();
    $hardDelete->forceDelete();

    $favorit = DashboardMetrics::ringkasan('bulan-ini', true)['program_favorit'];

    expect(array_column($favorit, 'label'))->toBe([
        'Program Dihapus Lunak (Program terhapus)',
        '(Program terhapus)',
        'Program Besar',
        'Program Kecil',
    ])
        ->and(array_column($favorit, 'omzet'))->toBe([3000000.0, 2500000.0, 2000000.0, 1200000.0])
        ->and(array_column($favorit, 'transaksi'))->toBe([1, 1, 1, 3]);

    $html = dbmDashboard($this->superAdmin)->assertOk();
    $html->assertSee('(Program terhapus)', false)->assertDontSee('Unknown', false);
});

test('D5: admin biasa melihat program favorit menurut jumlah transaksi tanpa nominal', function () {
    $kecil = dbmProgram('Program Kecil');
    $besar = dbmProgram('Program Besar');
    foreach (range(1, 3) as $i) {
        dbmPesanan(['id_program' => $kecil->id, 'harga' => 400000]);
    }
    dbmPesanan(['id_program' => $besar->id, 'harga' => 7777000]);

    $favorit = DashboardMetrics::ringkasan('bulan-ini', false)['program_favorit'];

    expect(array_column($favorit, 'label'))->toBe(['Program Kecil', 'Program Besar'])
        ->and($favorit[0])->not->toHaveKey('omzet');

    dbmDashboard($this->adminBiasa)->assertOk()->assertDontSee('7.777.000', false)->assertDontSee('7777000', false);
});

test('D5: judul program berisi HTML dibersihkan dari label grafik program favorit (anti stored XSS)', function () {
    $jahat = dbmProgram('<img src=x onerror=window.__xss=1>Judul Jahat');
    $kosong = dbmProgram('<script>alert(1)</script>');
    // 180 karakter: tetap melewati batas label (80) tetapi muat di kolom title varchar(255) di MySQL/MariaDB
    $panjang = dbmProgram(str_repeat('Pelatihan Panjang ', 10));
    foreach ([$jahat, $kosong, $panjang] as $program) {
        dbmPesanan(['id_program' => $program->id, 'harga' => 1000000]);
    }

    foreach ([true, false] as $superAdmin) {
        $label = array_column(DashboardMetrics::ringkasan('bulan-ini', $superAdmin)['program_favorit'], 'label');

        expect($label)->toContain('Judul Jahat')
            ->and($label)->toContain('alert(1)')
            ->and(implode('', $label))->not->toContain('<')->not->toContain('onerror')
            // 80 karakter + elipsis "..."
            ->and(collect($label)->every(fn ($l) => mb_strlen($l) <= 83))->toBeTrue();
    }

    $html = dbmDashboard($this->superAdmin)->assertOk()
        ->assertViewHas('programLabels', fn ($labels) => ! str_contains(implode('', $labels), '<'))
        ->assertDontSee('<img src=x', false)
        ->assertDontSee('onerror', false)
        ->getContent();

    // Tooltip ApexCharts memakai innerHTML, jadi judulnya wajib di-escape di sisi klien juga.
    // Urutan wajib: judul diisi lewat textContent (otomatis escape) baru dibaca kembali lewat innerHTML.
    // Mengembalikan label mentah dari formatter membuka stored XSS lagi di tooltip.
    expect($html)->toContain('tooltip: {')
        ->toContain("el.textContent = programLabels[opts.dataPointIndex] || '';\n                                return el.innerHTML;")
        ->not->toMatch('/return\s+programLabels\[/');
});

test('D5: semua data dinamis dashboard di-escape sesuai konteksnya (HTML, JSON skrip, pesan flash)', function () {
    $jahat = '<img src=x onerror=window.__xss=1>Judul "Jahat" & \'Kutip\'';
    $program = dbmProgram($jahat);

    // Pesanan lunas (grafik), menunggu bayar (daftar pendaftar), jadwal minggu ini, dan form FB Ads berjudul jahat
    dbmPesanan(['id_program' => $program->id]);
    dbmPesanan(['id_program' => $program->id, 'nama' => '<i>Pendaftar Jahat</i>', 'status' => 'process_full', 'created_at' => now()->subHour()]);
    ProgramSchedule::create([
        'program_id' => $program->id, 'status' => 'open', 'quota' => 20,
        'start_time' => '2026-12-16 09:00:00', 'end_time' => '2026-12-17 16:00:00',
    ]);
    $form = FbAds::unguarded(fn () => FbAds::create([
        'title' => '<svg onload=a(2)>Form', 'price' => 100000, 'image' => 'x.jpg', 'pixels' => '123', 'link' => 'form-jahat',
    ]));
    FbMessage::unguarded(fn () => FbMessage::create(['fbads_id' => $form->id, 'name' => 'Lead', 'no_tlp' => '0812', 'instansi' => 'X']));

    // Pesan flash berisi kutip, backslash, dan tag: harus jadi string JavaScript yang valid, bukan markup
    $flash = 'Berhasil "A" \\ </script><script>window.__xss=3</script> & \'B\'';

    foreach ([$this->superAdmin, $this->adminBiasa] as $user) {
        Cache::flush();
        $html = $this->withSession(['success' => $flash])->actingAs($user)->get(route('dashboard'))->assertOk()->getContent();

        // Tidak ada elemen/skrip hasil injeksi
        expect($html)->not->toContain('<img src=x')->not->toContain('<svg onload')->not->toContain('<i>Pendaftar Jahat')->not->toContain('<script>window.__xss');

        // Widget HTML: di-escape (tampil sebagai teks), bukan dibuang atau dijadikan markup
        expect($html)->toContain('&lt;i&gt;Pendaftar Jahat')->toContain('&lt;svg onload=a(2)&gt;Form');

        // Label grafik: tag dibuang di server dan karakter < > & " di JSON skrip di-hex (tidak bisa menutup skrip)
        preg_match('/var programLabels = (.*);/', $html, $labels);
        expect($labels[1])->toContain('Judul \u0022Jahat\u0022 \u0026 \u0027Kutip\u0027')
            ->not->toContain('<')->not->toContain('>')->not->toContain('</script');

        // Pesan flash di Toastify: JSON ter-hex, tidak lagi HTML-escape di dalam string JavaScript
        expect($html)->toContain('text: "Berhasil \u0022A\u0022 \\\\ \u003C\/script\u003E\u003Cscript\u003Ewindow.__xss=3\u003C\/script\u003E \u0026 \u0027B\u0027"')
            ->not->toContain('&quot;A&quot;');

        // Jumlah <script> sama dengan halaman tanpa data jahat (tidak ada skrip tambahan)
        expect(substr_count($html, '</script>'))->toBe(substr_count(
            $this->actingAs($user)->get(route('dashboard'))->assertOk()->getContent(),
            '</script>'
        ));
    }
});

// ---------------------------------------------------------------------
// D6: program minggu ini (open + closed) dan peserta lunas
// ---------------------------------------------------------------------

test('D6: jadwal open dan closed minggu ini tampil dengan badge dan jumlah peserta lunas', function () {
    $program = dbmProgram('Kelas Berjalan');
    $jadwal = fn (string $status, string $mulai, string $selesai) => ProgramSchedule::create([
        'program_id' => $program->id, 'status' => $status, 'quota' => 20,
        'start_time' => $mulai, 'end_time' => $selesai,
    ]);

    $open = $jadwal('open', '2026-12-16 09:00:00', '2026-12-17 16:00:00');
    $closed = $jadwal('closed', '2026-12-14 09:00:00', '2026-12-18 16:00:00');
    $draft = $jadwal('draft', '2026-12-16 09:00:00', '2026-12-17 16:00:00');
    $selesai = $jadwal('done', '2026-12-16 09:00:00', '2026-12-17 16:00:00');
    $mingguLain = $jadwal('closed', '2026-12-28 09:00:00', '2026-12-29 16:00:00');

    // Closed: 2 lunas, 1 DP lunas, 1 gratis, 1 batal, 1 belum bayar
    dbmPesanan(['program_schedule_id' => $closed->id]);
    dbmPesanan(['program_schedule_id' => $closed->id]);
    dbmPesanan(['program_schedule_id' => $closed->id, 'status' => 'paid_dp']);
    dbmPesanan(['program_schedule_id' => $closed->id, 'payment_type' => 'free', 'harga' => 0]);
    dbmPesanan(['program_schedule_id' => $closed->id, 'status' => 'canceled', 'paid_at' => null]);
    dbmPesanan(['program_schedule_id' => $closed->id, 'status' => 'process_full', 'paid_at' => null]);
    dbmPesanan(['program_schedule_id' => $open->id]);

    $response = dbmDashboard($this->adminBiasa)->assertOk();
    $minggu = $response->viewData('programsThisWeek')->keyBy('id');

    expect($minggu->keys()->all())->toBe([$closed->id, $open->id])
        ->and($minggu[$closed->id]->peserta_lunas)->toBe(3)
        ->and($minggu[$closed->id]->peserta_gratis)->toBe(1)
        ->and($minggu[$closed->id]->label_status)->toBe('Closed')
        ->and($minggu[$open->id]->peserta_lunas)->toBe(1)
        ->and($minggu[$open->id]->label_status)->toBe('Open');

    $response->assertSee('badge bg-secondary', false)->assertSee('>Closed<', false)->assertSee('>Open<', false)
        ->assertSee('(+1 gratis)', false);
});

test('D6: kolom Jadwal memakai bulan berbahasa Indonesia, sama dengan label grafik', function () {
    // Locale aplikasi sengaja Inggris: format tanggal harus tetap Indonesia karena memakai locale('id') eksplisit
    app()->setLocale('en');
    Carbon::setLocale('en');

    $program = dbmProgram('Kelas Bulan Indonesia');
    ProgramSchedule::create([
        'program_id' => $program->id, 'status' => 'open', 'quota' => 20,
        'start_time' => '2026-12-16 09:00:00', 'end_time' => '2026-12-17 16:00:00',
    ]);

    $html = dbmDashboard($this->adminBiasa)->assertOk()->getContent();

    // Kolom Jadwal: "16 Des - 17 Des", bukan "16 Dec - 17 Dec"
    expect(preg_replace('/\s+/', ' ', strip_tags($html)))->toContain('16 Des - 17 Des')->not->toContain('16 Dec');

    // Label grafik 30 hari (berakhir 15 Des) memakai cara format yang sama ("15 Des")
    $labels = dbmDashboard($this->adminBiasa, ['periode' => '30-hari'])->viewData('chartDates');
    expect($labels)->toContain('15 Des')->not->toContain('15 Dec');
});

// ---------------------------------------------------------------------
// D7: FB Ads lead 30 hari
// ---------------------------------------------------------------------

test('D7: form FB Ads diurutkan menurut lead 30 hari terakhir, bukan form terbaru dan lead sepanjang masa', function () {
    $buatForm = fn (string $judul, string $dibuat) => FbAds::unguarded(fn () => FbAds::create([
        'title' => $judul, 'price' => 100000, 'image' => 'x.jpg', 'pixels' => '123', 'link' => Str::slug($judul),
        'created_at' => $dibuat, 'updated_at' => $dibuat,
    ]));
    $lead = fn (FbAds $form, int $jumlah, string $dibuat) => collect(range(1, $jumlah))->each(
        fn ($i) => FbMessage::unguarded(fn () => FbMessage::create([
            'fbads_id' => $form->id, 'name' => 'Lead '.$i, 'no_tlp' => '0812', 'instansi' => 'X',
            'created_at' => $dibuat, 'updated_at' => $dibuat,
        ]))
    );

    $tua = $buatForm('Form Lama Populer', '2026-01-01 08:00:00');      // 10 lead lama + 3 lead baru
    $lead($tua, 10, '2026-02-01 08:00:00');
    $lead($tua, 3, '2026-12-10 08:00:00');
    $ramai = $buatForm('Form Ramai', '2026-11-01 08:00:00');            // 5 lead baru
    $lead($ramai, 5, '2026-12-14 08:00:00');
    $baru = $buatForm('Form Terbaru Kosong', '2026-12-14 08:00:00');    // form terbaru, tanpa lead
    $terhapus = $buatForm('Form Lead Terhapus', '2026-12-01 08:00:00'); // lead di-soft delete
    $lead($terhapus, 4, '2026-12-12 08:00:00');
    FbMessage::where('fbads_id', $terhapus->id)->delete();
    $batasLuar = $buatForm('Form Batas 31 Hari', '2026-10-01 08:00:00');
    $lead($batasLuar, 6, '2026-11-14 08:00:00');                        // 31 hari lalu, di luar jendela

    $response = dbmDashboard($this->adminBiasa)->assertOk();
    $form = $response->viewData('metrik')['fb_ads'];

    expect(array_column($form, 'title'))->toBe(['Form Ramai', 'Form Lama Populer'])
        ->and(array_column($form, 'lead'))->toBe([5, 3]);

    $response->assertSee('Form Ramai', false)->assertDontSee('Form Terbaru Kosong', false);
});

// ---------------------------------------------------------------------
// D8: sertifikat kompetensi
// ---------------------------------------------------------------------

test('D8: sertifikat kompetensi draft dan terbit dihitung terpisah dari e-sertifikat', function () {
    $program = dbmProgram();
    $skema = SkemaSertifikasi::unguarded(fn () => SkemaSertifikasi::create(['jenis' => 'KKNI', 'nomor' => 'SKM-D8', 'judul' => 'Skema D8']));
    $peserta = Peserta::unguarded(fn () => Peserta::create(['email' => 'd8@example.test', 'nama' => 'Peserta D8', 'alamat' => 'Jl. Uji 1']));
    $dasar = ['peserta_id' => $peserta->id, 'program_id' => $program->id, 'schema_id' => $skema->id];

    foreach (['draft', 'draft', 'draft', 'published'] as $status) {
        SertifikatKompetensi::unguarded(fn () => SertifikatKompetensi::create($dasar + ['status' => $status]));
    }
    ESertif::unguarded(fn () => ESertif::create($dasar + ['status' => 'published']));

    $response = dbmDashboard($this->adminBiasa)->assertOk();
    $metrik = $response->viewData('metrik');

    expect($metrik['kompetensi'])->toBe(['draft' => 3, 'published' => 1, 'total' => 4])
        ->and($metrik['esertif'])->toBe(['draft' => 0, 'published' => 1, 'total' => 1]);

    $response->assertSee('Sertifikat Kompetensi', false)
        ->assertSee('Draft: 3', false)
        ->assertSee('Terbit: 1', false);
});

// ---------------------------------------------------------------------
// D9, D10, R7
// ---------------------------------------------------------------------

test('D9: menu Edit Profile mengarah ke profile.edit, bukan #', function () {
    $html = dbmDashboard($this->adminBiasa)->assertOk();

    $html->assertSee('href="'.route('profile.edit').'"', false)
        ->assertDontSee('<a class="dropdown-item" href="#">', false);
});

test('D10: status pendaftar berlabel Indonesia, bukan kode mentah', function () {
    $semua = [
        'process_dp' => 'Menunggu DP',
        'process_full' => 'Menunggu Pelunasan',
        'paid_dp' => 'DP Lunas',
        'dp' => 'DP Lunas',
        'paid_full' => 'Lunas',
        'full' => 'Lunas',
        'canceled' => 'Batal',
    ];
    foreach ($semua as $status => $teks) {
        $pesanan = new PesanProgram;
        $pesanan->status = $status;
        expect(DashboardMetrics::labelStatus($pesanan)[0])->toBe($teks);
    }

    $gratis = new PesanProgram;
    $gratis->status = 'paid_full';
    $gratis->payment_type = 'free';
    expect(DashboardMetrics::labelStatus($gratis)[0])->toBe('Gratis');

    // Di daftar pendaftar dashboard
    dbmPesanan(['status' => 'process_dp', 'nama' => 'Nama Menunggu DP', 'created_at' => now()->subHours(2)]);
    dbmPesanan(['status' => 'process_full', 'nama' => 'Nama Menunggu Pelunasan', 'created_at' => now()->subHours(3)]);
    dbmPesanan(['status' => 'paid_dp', 'nama' => 'Nama DP Lunas']);

    dbmDashboard($this->adminBiasa)->assertOk()
        ->assertSee('Menunggu DP', false)
        ->assertSee('Menunggu Pelunasan', false)
        ->assertSee('DP Lunas', false)
        ->assertDontSee('process_dp', false)
        ->assertDontSee('process_full', false)
        ->assertDontSee('paid_dp', false);
});

test('R7: lencana diterima hanya muncul untuk status diterima', function () {
    $skema = SkemaSertifikasi::unguarded(fn () => SkemaSertifikasi::create(['jenis' => 'KKNI', 'nomor' => 'SKM-R7', 'judul' => 'Skema R7']));
    $buat = function (string $status) use ($skema) {
        $user = User::factory()->create();
        $user->assignRole('guest');
        DataSertifikasi::unguarded(fn () => DataSertifikasi::create([
            'user_id' => $user->id, 'schema_id' => $skema->id, 'status' => $status, 'tujuan' => 'Uji',
        ]));

        return $user;
    };

    $this->actingAs($buat('menunggu'))->get(route('dashboard'))->assertOk()->assertSessionMissing('check');
    $this->actingAs($buat('ditolak'))->get(route('dashboard'))->assertOk()->assertSessionMissing('check');
    $this->actingAs($buat('diterima'))->get(route('dashboard'))->assertOk()
        ->assertSessionHas('check', 'Anda sudah diterima oleh admin');
});

// ---------------------------------------------------------------------
// Periode, cache, migrasi
// ---------------------------------------------------------------------

test('E.3: filter periode memakai whitelist dan nilai asing jatuh ke bulan ini', function (string $periode) {
    $response = dbmDashboard($this->superAdmin, ['periode' => $periode])->assertOk();

    expect($response->viewData('periode'))->toBe($periode);
})->with(['bulan-ini', 'bulan-lalu', '30-hari', 'tahun-ini']);

test('E.3: periode tidak dikenal atau berbentuk array tidak menyebabkan error', function () {
    expect(dbmDashboard($this->superAdmin, ['periode' => 'kapan-saja'])->assertOk()->viewData('periode'))->toBe('bulan-ini');
    expect(dbmDashboard($this->superAdmin, ['periode' => "'; DROP TABLE users;--"])->assertOk()->viewData('periode'))->toBe('bulan-ini');
    expect(dbmDashboard($this->superAdmin, ['periode' => ['bulan-lalu']])->assertOk()->viewData('periode'))->toBe('bulan-ini');
    expect(dbmDashboard($this->superAdmin)->viewData('periode'))->toBe('bulan-ini');
});

test('E.3: rentang periode dan pembanding MTD', function () {
    $r = DashboardMetrics::rentang('bulan-ini');
    expect($r['start']->toDateTimeString())->toBe('2026-12-01 00:00:00')
        ->and($r['end']->toDateTimeString())->toBe('2026-12-15 10:00:00')
        ->and($r['prev_start']->toDateTimeString())->toBe('2026-11-01 00:00:00')
        ->and($r['prev_end']->toDateTimeString())->toBe('2026-11-15 10:00:00');

    // Tanggal 31 tidak melompat: pembanding dipotong di akhir bulan lalu
    $r = DashboardMetrics::rentang('bulan-ini', Carbon::parse('2026-03-31 12:00:00', 'Asia/Jakarta'));
    expect($r['prev_start']->toDateTimeString())->toBe('2026-02-01 00:00:00')
        ->and($r['prev_end']->toDateTimeString())->toBe('2026-02-28 23:59:59');

    $r = DashboardMetrics::rentang('bulan-lalu');
    expect($r['start']->toDateTimeString())->toBe('2026-11-01 00:00:00')
        ->and($r['end']->toDateTimeString())->toBe('2026-11-30 23:59:59')
        ->and($r['prev_start']->toDateTimeString())->toBe('2026-10-01 00:00:00');

    $r = DashboardMetrics::rentang('30-hari');
    expect($r['start']->toDateTimeString())->toBe('2026-11-16 00:00:00')
        ->and($r['prev_start']->toDateTimeString())->toBe('2026-10-17 00:00:00')
        ->and($r['prev_end']->toDateTimeString())->toBe('2026-11-15 23:59:59');

    $r = DashboardMetrics::rentang('tahun-ini');
    expect($r['start']->toDateTimeString())->toBe('2026-01-01 00:00:00')
        ->and($r['prev_start']->toDateTimeString())->toBe('2025-01-01 00:00:00');
});

test('E.3: hasil hitungan di-cache 5 menit per periode', function () {
    dbmPesanan(['harga' => 1000000]);

    expect(dbmDashboard($this->superAdmin)->viewData('metrik')['lunas']['jumlah'])->toBe(1);

    // Pesanan baru dalam 5 menit belum terlihat (cache), periode lain dihitung terpisah
    dbmPesanan(['harga' => 1000000]);
    expect(dbmDashboard($this->superAdmin)->viewData('metrik')['lunas']['jumlah'])->toBe(1)
        ->and(dbmDashboard($this->superAdmin, ['periode' => '30-hari'])->viewData('metrik')['lunas']['jumlah'])->toBe(2);

    // Setelah 5 menit dihitung ulang
    Carbon::setTestNow(now()->addMinutes(6));
    expect(dbmDashboard($this->superAdmin)->viewData('metrik')['lunas']['jumlah'])->toBe(2);
});

test('E.3: migrasi index status dan paid_at idempoten', function () {
    // Tabel sistem berbeda per driver: CI memakai SQLite, produksi MySQL/MariaDB
    $ada = fn () => (DB::connection()->getDriverName() === 'sqlite'
        ? DB::selectOne("select 1 as ada from sqlite_master where type = 'index' and name = 'pesan_programs_status_paid_at_index'")
        : DB::selectOne("select 1 as ada from information_schema.statistics where table_schema = database() and table_name = 'pesan_programs' and index_name = 'pesan_programs_status_paid_at_index' limit 1")
    ) !== null;
    $migrasi = require database_path('migrations/2026_12_08_180000_add_status_paid_at_index_to_pesan_programs_table.php');

    expect($ada())->toBeTrue();

    $migrasi->up(); // sudah ada: dilewati tanpa error
    expect($ada())->toBeTrue();

    $migrasi->down();
    expect($ada())->toBeFalse();
    $migrasi->down(); // sudah tidak ada: dilewati

    $migrasi->up();
    expect($ada())->toBeTrue();
});

test('dashboard tetap tampil untuk data kosong', function () {
    $response = dbmDashboard($this->superAdmin)->assertOk();

    expect($response->viewData('metrik')['lunas']['jumlah'])->toBe(0)
        ->and($response->viewData('metrik')['omzet']['persen'])->toBeNull();
    $response->assertSee('Belum ada pembanding', false)
        ->assertSee('Belum ada lead FB Ads dalam 30 hari terakhir', false);
});

test('D7: nominal rupiah di kartu ringkasan tidak boleh pecah baris di layar HP', function () {
    dbmPesanan(['harga' => 8900000]);

    $html = dbmDashboard($this->superAdmin)->assertOk()->getContent();

    // Tiga kartu nominal (omzet, rata-rata, sisa DP) memakai kelas yang tidak membungkus angka dan mengecil di HP.
    expect(substr_count($html, 'font-extrabold mb-1 kartu-nominal'))->toBe(3)
        ->and($html)->toMatch('/\.kartu-nominal\s*\{[^}]*white-space:\s*nowrap[^}]*font-size:\s*clamp\(/');
});
