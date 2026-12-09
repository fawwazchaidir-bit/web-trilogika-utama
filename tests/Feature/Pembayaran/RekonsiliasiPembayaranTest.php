<?php

use App\Models\PembayaranPesanan;
use App\Models\PesanProgram;
use App\Support\DashboardMetrics;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\PembayaranFixtures as F;

/**
 * Halaman rekonsiliasi super-admin (spesifikasi 5.4): daftar pembayaran hasil backfill yang nominal atau tanggalnya tidak
 * pasti (perlu_rekonsiliasi), dengan aksi Konfirmasi dan Ubah tanggal/nominal (alasan wajib). Semua penulisan lewat
 * PembayaranService::konfirmasiRekonsiliasi dan ::koreksi; di sini yang diuji adalah hak akses, tampilan, validasi, log,
 * dan dampaknya ke omzet dashboard.
 *
 * Waktu dibekukan Selasa 15 Des 2026 10:00 WIB.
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

/**
 * Pesanan "DP lalu diubah Full" yang dibackfill sungguhan: menghasilkan baris dp (pasti) dan pelunasan Rp1.000.000
 * bertanda perlu_rekonsiliasi dengan tanggal updated_at.
 */
function rekPesananDpLaluFull(array $atribut = []): PembayaranPesanan
{
    $pesanan = F::lama($atribut + [
        'status' => 'paid_full', 'harga' => 500000,
        'paid_at' => '2026-11-05 10:00:00', 'updated_at' => '2026-11-20 12:00:00',
    ]);

    test()->artisan('pembayaran:backfill')->assertSuccessful();

    return PembayaranPesanan::query()
        ->where('pesan_program_id', $pesanan->id)->where('perlu_rekonsiliasi', true)->firstOrFail();
}

/** Baris bertanda perlu_rekonsiliasi lewat factory (tanpa backfill) untuk pesanan baru; total dihitung ulang service. */
function rekBaris(array $atribut = [], array $pesananAtribut = []): PembayaranPesanan
{
    $pesanan = F::pesanan('DP', $pesananAtribut);
    $baris = PembayaranPesanan::factory()->perluRekonsiliasi()->pelunasan(1000000)->create($atribut + [
        'pesan_program_id' => $pesanan->id,
        'dibayar_at' => '2026-11-20 12:00:00',
        'catatan' => 'Tanggal pelunasan tidak diketahui; memakai tanggal terakhir pesanan diubah.',
    ]);
    F::layanan()->hitungUlang($pesanan);

    return $baris;
}

function rekHalaman(array $query = [])
{
    return test()->get(route('admin.pembayaran.rekonsiliasi.index', $query));
}

function rekOmzet(string $periode): float
{
    return DashboardMetrics::ringkasan($periode, true)['omzet']['total'];
}

// ---------------------------------------------------------------------------------------------------------------------
// Hak akses
// ---------------------------------------------------------------------------------------------------------------------

it('tamu diarahkan ke login dan admin biasa ditolak (403) di semua rute rekonsiliasi', function () {
    $baris = rekBaris();
    $isian = ['nominal' => 1, 'dibayar_at' => '2026-12-01', 'alasan' => 'x'];
    $aksi = [
        ['GET', route('admin.pembayaran.rekonsiliasi.index')],
        ['POST', route('admin.pembayaran.rekonsiliasi.konfirmasi', $baris)],
        ['POST', route('admin.pembayaran.rekonsiliasi.koreksi', $baris)],
    ];

    foreach ($aksi as [$metode, $url]) {
        $this->call($metode, $url, $isian)->assertRedirect(route('login'));
    }

    $this->actingAs($this->admin);
    foreach ($aksi as [$metode, $url]) {
        $this->call($metode, $url, $isian)->assertForbidden();
    }

    // Tidak ada yang berubah
    $baris->refresh();
    expect($baris->perlu_rekonsiliasi)->toBeTrue()
        ->and((int) $baris->nominal)->toBe(1000000)
        ->and(F::log('pembayaran_dikonfirmasi'))->toHaveCount(0)
        ->and(F::log('pembayaran_dikoreksi'))->toHaveCount(0);
});

it('super-admin melihat halaman rekonsiliasi', function () {
    $this->actingAs($this->superAdmin);

    rekHalaman()->assertOk()->assertSee('Perlu Rekonsiliasi');
});

// ---------------------------------------------------------------------------------------------------------------------
// Daftar
// ---------------------------------------------------------------------------------------------------------------------

it('daftar hanya memuat pembayaran yang menunggu rekonsiliasi dan menampilkan rinciannya', function () {
    $perlu = rekBaris([], ['nama' => 'Siti Perlu', 'order_id' => 'ORD-REK-1']);

    // Tidak boleh tampil: baris biasa, baris bertanda yang sudah di-void
    $biasa = F::pesanan('FULL', ['nama' => 'Budi Biasa']);
    F::layanan()->catat($biasa, ['jenis' => 'penuh', 'nominal' => 1500000, 'metode' => 'tunai', 'dibayar_at' => '2026-12-01 10:00:00'], $this->admin);
    $void = rekBaris(['catatan' => 'baris void'], ['nama' => 'Vera Void']);
    F::layanan()->batalkan($void, 'Salah input', $this->superAdmin);

    $this->actingAs($this->superAdmin);

    rekHalaman()->assertOk()
        ->assertSee('Siti Perlu')
        ->assertSee('ORD-REK-1')
        ->assertSee('Pelunasan')
        ->assertSee('Rp 1.000.000')
        ->assertSee('20 Nov 2026')
        ->assertSee('Tanggal pelunasan tidak diketahui')
        ->assertDontSee('Budi Biasa')
        ->assertDontSee('Vera Void')
        ->assertSee('data-rekonsiliasi-id="'.$perlu->id.'"', false)
        ->assertDontSee('data-rekonsiliasi-id="'.$void->id.'"', false);
});

it('tiap pembayaran tampil sebagai kartu (bukan tabel) dan order_id UUID diringkas 8 karakter dengan id penuh di title dan tautan', function () {
    // Tata letak kartu: tabel enam kolom + tiga tombol + dua formulir tidak muat pada 1366 px (terbukti lewat Playwright)
    $uuid = '545b197b-6ccd-410d-8e2e-190d25116fe0';
    $baris = rekBaris([], ['nama' => 'Maya Layout', 'order_id' => $uuid]);
    $pendek = rekBaris([], ['nama' => 'Pendek Id', 'order_id' => 'ORD-REK-1', 'email' => 'pendek@example.test']);
    $this->actingAs($this->superAdmin);

    $html = rekHalaman()->assertOk()->getContent();
    preg_match('/data-daftar-rekonsiliasi.*?<\/ul>/s', $html, $daftar);

    expect($daftar)->not->toBeEmpty()
        ->and($daftar[0])->not->toContain('<table')
        ->and($daftar[0])->not->toContain('table-responsive')
        // UUID: hanya 8 karakter pertama yang tampil, id penuh ada di title dan tautan ke detail pesanan
        ->and($daftar[0])->toContain('>545b197b…</a>')
        ->and($daftar[0])->toContain('title="'.$uuid.'"')
        ->and($daftar[0])->not->toContain('>'.$uuid.'<')
        // Id pendek (bukan UUID) tampil utuh
        ->and($daftar[0])->toContain('>ORD-REK-1</a>')
        // Nama peserta menonjol, jenis/nominal/tanggal tidak boleh pecah baris
        ->and($daftar[0])->toContain('fw-semibold text-break">Maya Layout')
        ->and($daftar[0])->toContain('text-nowrap')
        ->and($baris->id)->not->toBe($pendek->id);
});

it('daftar kosong menampilkan pesan backfill tuntas', function () {
    $this->actingAs($this->superAdmin);

    rekHalaman()->assertOk()
        ->assertSee('Tidak ada pembayaran yang perlu direkonsiliasi. Backfill tuntas.')
        ->assertDontSee('data-rekonsiliasi-id', false);
});

it('pembayaran pesanan yang sudah dihapus (soft delete) tetap tampil agar tetap bisa direkonsiliasi', function () {
    $baris = rekBaris([], ['nama' => 'Dina Dihapus']);
    PesanProgram::query()->whereKey($baris->pesan_program_id)->firstOrFail()->delete();

    $this->actingAs($this->superAdmin);

    rekHalaman()->assertOk()->assertSee('Dina Dihapus')->assertSee('pesanan dihapus');
});

it('daftar dipaginasi 25 baris dan jumlah query tidak bertambah menurut jumlah baris', function () {
    $this->actingAs($this->superAdmin);
    rekBaris(['dibayar_at' => '2026-11-01 12:00:00']);

    // Permintaan pertama memuat peran pengguna; dihangatkan dulu agar yang dibandingkan hanya query halaman
    rekHalaman()->assertOk();

    DB::enableQueryLog();
    rekHalaman()->assertOk();
    $sedikit = count(DB::getQueryLog());
    DB::flushQueryLog();

    foreach (range(1, 29) as $i) {
        rekBaris(['dibayar_at' => '2026-11-02 12:00:00'], ['email' => "p{$i}@example.test"]);
    }

    DB::flushQueryLog();
    $halaman1 = rekHalaman()->assertOk()->getContent();
    $banyak = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect(substr_count($halaman1, 'data-rekonsiliasi-id='))->toBe(25)
        ->and($banyak)->toBe($sedikit)
        ->and($halaman1)->toContain('data-total-rekonsiliasi="30"');

    $halaman2 = rekHalaman(['page' => 2])->assertOk()->getContent();
    expect(substr_count($halaman2, 'data-rekonsiliasi-id='))->toBe(5);
});

it('halaman di luar jangkauan dialihkan ke halaman terakhir yang berisi', function () {
    rekBaris();
    $this->actingAs($this->superAdmin);

    rekHalaman(['page' => 9])->assertRedirect(route('admin.pembayaran.rekonsiliasi.index', ['page' => 1]));
});

it('urutan daftar dari tanggal bayar terlama', function () {
    rekBaris(['dibayar_at' => '2026-11-25 12:00:00'], ['nama' => 'Zaki Baru']);
    rekBaris(['dibayar_at' => '2026-10-02 12:00:00'], ['nama' => 'Abdi Lama', 'email' => 'abdi@example.test']);
    $this->actingAs($this->superAdmin);

    rekHalaman()->assertSeeInOrder(['Abdi Lama', 'Zaki Baru']);
});

// ---------------------------------------------------------------------------------------------------------------------
// Konfirmasi
// ---------------------------------------------------------------------------------------------------------------------

it('konfirmasi menandai selesai tanpa mengubah nominal, tanggal, atau omzet, dan tercatat di log', function () {
    $baris = rekPesananDpLaluFull();
    Cache::flush();
    $omzetNovember = rekOmzet('bulan-lalu');
    $omzetDesember = rekOmzet('bulan-ini');
    Activity::query()->delete();

    $this->actingAs($this->superAdmin)
        ->post(route('admin.pembayaran.rekonsiliasi.konfirmasi', $baris))
        ->assertRedirect(route('admin.pembayaran.rekonsiliasi.index'))
        ->assertSessionHas('success')
        ->assertSessionHasNoErrors();

    $baris->refresh();
    expect($baris->perlu_rekonsiliasi)->toBeFalse()
        ->and((int) $baris->nominal)->toBe(1000000)
        ->and($baris->dibayar_at->format('Y-m-d H:i:s'))->toBe('2026-11-20 12:00:00');

    Cache::flush();
    expect(rekOmzet('bulan-lalu'))->toBe($omzetNovember)->and(rekOmzet('bulan-ini'))->toBe($omzetDesember);

    $log = F::log('pembayaran_dikonfirmasi');
    expect($log)->toHaveCount(1)
        ->and($log->first()->causer_id)->toBe($this->superAdmin->id)
        ->and($log->first()->subject_id)->toBe($baris->id);

    // Baris hilang dari daftar dan daftar yang kosong menandai backfill tuntas
    rekHalaman()->assertSee('Backfill tuntas.');
});

it('konfirmasi dua kali ditolak dengan pesan, tanpa error server dan tanpa log kedua', function () {
    $baris = rekBaris();
    $this->actingAs($this->superAdmin);

    $this->post(route('admin.pembayaran.rekonsiliasi.konfirmasi', $baris))->assertSessionHasNoErrors();
    $this->post(route('admin.pembayaran.rekonsiliasi.konfirmasi', $baris))
        ->assertRedirect()
        ->assertSessionHasErrors(['pembayaran' => 'Pembayaran ini tidak sedang menunggu rekonsiliasi.']);

    expect(F::log('pembayaran_dikonfirmasi'))->toHaveCount(1);

    // Pesan penolakan terlihat oleh super-admin di halaman, bukan hanya ada di sesi
    rekHalaman()->assertSee('Pembayaran ini tidak sedang menunggu rekonsiliasi.');
});

// ---------------------------------------------------------------------------------------------------------------------
// Koreksi tanggal dan nominal
// ---------------------------------------------------------------------------------------------------------------------

it('koreksi tanggal memindahkan omzet ke bulan yang benar, menyelesaikan rekonsiliasi, dan dicatat di log dengan alasan', function () {
    $baris = rekPesananDpLaluFull();
    Cache::flush();

    // Sebelum: DP Rp500.000 dan pelunasan Rp1.000.000 sama-sama jatuh di November, Desember kosong
    expect(rekOmzet('bulan-lalu'))->toBe(1500000.0)->and(rekOmzet('bulan-ini'))->toBe(0.0);
    Activity::query()->delete();

    $this->actingAs($this->superAdmin)
        ->post(route('admin.pembayaran.rekonsiliasi.koreksi', $baris), [
            '_baris' => $baris->id, 'nominal' => '1.000.000', 'dibayar_at' => '2026-12-05', 'alasan' => 'Sesuai kwitansi tanggal 5 Desember',
        ])
        ->assertRedirect(route('admin.pembayaran.rekonsiliasi.index'))
        ->assertSessionHasNoErrors()
        ->assertSessionHas('success');

    $baris->refresh();
    expect($baris->perlu_rekonsiliasi)->toBeFalse()
        ->and((int) $baris->nominal)->toBe(1000000)
        ->and($baris->dibayar_at->format('Y-m-d'))->toBe('2026-12-05');

    // Dampak ke omzet: pelunasan pindah dari November ke Desember (basis kas); DP tetap di November
    Cache::flush();
    expect(rekOmzet('bulan-lalu'))->toBe(500000.0)->and(rekOmzet('bulan-ini'))->toBe(1000000.0);

    $log = F::log('pembayaran_dikoreksi');
    expect($log)->toHaveCount(1);
    $properti = $log->first()->properties;
    expect($log->first()->causer_id)->toBe($this->superAdmin->id)
        ->and($properti['alasan'])->toBe('Sesuai kwitansi tanggal 5 Desember')
        ->and($properti['sebelumnya']['nominal'])->toBe(1000000)
        ->and($properti['sebelumnya']['perlu_rekonsiliasi'])->toBeTrue()
        ->and($properti['sesudahnya']['nominal'])->toBe(1000000)
        ->and($properti['sesudahnya']['dibayar_at'])->toStartWith('2026-12-05');

    rekHalaman()->assertSee('Backfill tuntas.');
});

it('koreksi nominal menghitung ulang total dibayar dan status pesanan', function () {
    $pesanan = F::pesanan('DP', ['nama' => 'Lina Sebagian']); // tagihan 1.500.000
    F::layanan()->catat($pesanan, ['jenis' => 'dp', 'nominal' => 500000, 'metode' => 'tunai', 'dibayar_at' => '2026-11-01 10:00:00'], $this->admin);
    $baris = PembayaranPesanan::factory()->perluRekonsiliasi()->pelunasan(1000000)->create([
        'pesan_program_id' => $pesanan->id, 'dibayar_at' => '2026-11-20 12:00:00',
    ]);
    F::layanan()->hitungUlang($pesanan);
    expect($pesanan->fresh()->status)->toBe('paid_full');

    // Kwitansi sebenarnya hanya Rp700.000: tagihan belum lunas, status turun ke paid_dp, sisa Rp300.000
    $this->actingAs($this->superAdmin)
        ->post(route('admin.pembayaran.rekonsiliasi.koreksi', $baris), [
            '_baris' => $baris->id, 'nominal' => 700000, 'dibayar_at' => '2026-11-20', 'alasan' => 'Nominal di kwitansi Rp700.000',
        ])
        ->assertSessionHasNoErrors();

    $pesanan->refresh();
    expect((int) $pesanan->total_dibayar)->toBe(1200000)
        ->and($pesanan->status)->toBe('paid_dp')
        ->and($pesanan->sisaTagihan())->toBe(300000)
        ->and($pesanan->lunas_at)->toBeNull();
});

it('koreksi memakai service yang sama dengan jalur lain: pembayaran Midtrans dan baris void ditolak dengan pesan', function () {
    $this->actingAs($this->superAdmin);

    $midtrans = rekBaris();
    $midtrans->forceFill(['sumber' => 'midtrans', 'midtrans_order_id' => 'MID-REK-1'])->save();
    $this->post(route('admin.pembayaran.rekonsiliasi.koreksi', $midtrans), [
        '_baris' => $midtrans->id, 'nominal' => 900000, 'dibayar_at' => '2026-12-01', 'alasan' => 'coba',
    ])->assertSessionHasErrors('pembayaran');

    $void = rekBaris([], ['email' => 'void@example.test']);
    F::layanan()->batalkan($void, 'Salah input', $this->superAdmin);
    $this->post(route('admin.pembayaran.rekonsiliasi.koreksi', $void), [
        '_baris' => $void->id, 'nominal' => 900000, 'dibayar_at' => '2026-12-01', 'alasan' => 'coba',
    ])->assertSessionHasErrors('pembayaran');

    expect((int) $midtrans->fresh()->nominal)->toBe(1000000)
        ->and(F::log('pembayaran_dikoreksi'))->toHaveCount(0);
});

it('validasi koreksi: alasan wajib, nominal, dan tanggal dengan pesan bahasa Indonesia, tanpa mengubah data', function (array $isian, string $kolom, string $pesan) {
    $baris = rekBaris();
    $this->actingAs($this->superAdmin);

    $this->from(route('admin.pembayaran.rekonsiliasi.index'))
        ->post(route('admin.pembayaran.rekonsiliasi.koreksi', $baris), ['_baris' => $baris->id] + $isian + [
            'nominal' => 900000, 'dibayar_at' => '2026-12-01', 'alasan' => 'Alasan sah',
        ])
        ->assertRedirect(route('admin.pembayaran.rekonsiliasi.index'))
        ->assertSessionHasErrors([$kolom => $pesan]);

    $baris->refresh();
    expect($baris->perlu_rekonsiliasi)->toBeTrue()
        ->and((int) $baris->nominal)->toBe(1000000)
        ->and($baris->dibayar_at->format('Y-m-d'))->toBe('2026-11-20')
        ->and(F::log('pembayaran_dikoreksi'))->toHaveCount(0);

    // Pesannya tampil di baris yang sedang dikoreksi, dengan isian lama dipulihkan
    rekHalaman()->assertSee($pesan);
})->with([
    'alasan kosong' => [['alasan' => ''], 'alasan', 'Alasan wajib diisi.'],
    'alasan hanya spasi' => [['alasan' => '   '], 'alasan', 'Alasan wajib diisi.'],
    'alasan terlalu panjang' => [['alasan' => str_repeat('a', 501)], 'alasan', 'Alasan maksimal 500 karakter.'],
    'nominal kosong' => [['nominal' => ''], 'nominal', 'Nominal wajib diisi.'],
    'nominal nol' => [['nominal' => 0], 'nominal', 'Nominal harus lebih dari Rp 0.'],
    'nominal desimal' => [['nominal' => '1500.50'], 'nominal', 'Nominal harus berupa angka bulat tanpa desimal, mis. 1500000.'],
    'tanggal kosong' => [['dibayar_at' => ''], 'dibayar_at', 'Tanggal bayar wajib diisi.'],
    'tanggal masa depan' => [['dibayar_at' => '2026-12-16'], 'dibayar_at', 'Tanggal bayar tidak boleh di masa depan.'],
    'tanggal bukan tanggal' => [['dibayar_at' => 'kemarin'], 'dibayar_at', 'Tanggal bayar tidak valid.'],
    'tanggal tahun 1' => [['dibayar_at' => '0001-01-01'], 'dibayar_at', 'Tanggal bayar tidak boleh sebelum 1 Januari 2000.'],
    'tanggal sebelum tahun 2000' => [['dibayar_at' => '1999-12-31'], 'dibayar_at', 'Tanggal bayar tidak boleh sebelum 1 Januari 2000.'],
]);

it('aturan bisnis service tetap berlaku: nominal yang membuat total melebihi tagihan ditolak', function () {
    $baris = rekBaris(); // pelunasan 1.000.000 + tagihan 1.500.000 (tanpa DP): maksimal 1.500.000
    $this->actingAs($this->superAdmin);

    $this->post(route('admin.pembayaran.rekonsiliasi.koreksi', $baris), [
        '_baris' => $baris->id, 'nominal' => 1600000, 'dibayar_at' => '2026-11-20', 'alasan' => 'coba melebihi',
    ])->assertSessionHasErrors('nominal');

    expect((int) $baris->fresh()->nominal)->toBe(1000000)
        ->and($baris->fresh()->perlu_rekonsiliasi)->toBeTrue();
});

// ---------------------------------------------------------------------------------------------------------------------
// Alur lengkap dan sidebar
// ---------------------------------------------------------------------------------------------------------------------

it('beberapa baris hasil backfill dibereskan satu per satu sampai daftar kosong', function () {
    $a = rekPesananDpLaluFull(['email' => 'a@example.test', 'nama' => 'Ani Pertama']);
    $b = rekPesananDpLaluFull(['email' => 'b@example.test', 'nama' => 'Beni Kedua']);
    $this->actingAs($this->superAdmin);

    rekHalaman()->assertSee('Ani Pertama')->assertSee('Beni Kedua')->assertDontSee('Backfill tuntas.');

    $this->post(route('admin.pembayaran.rekonsiliasi.konfirmasi', $a))->assertSessionHasNoErrors();
    rekHalaman()->assertDontSee('Ani Pertama')->assertSee('Beni Kedua')->assertDontSee('Backfill tuntas.');

    $this->post(route('admin.pembayaran.rekonsiliasi.koreksi', $b), [
        '_baris' => $b->id, 'nominal' => 1000000, 'dibayar_at' => '2026-12-02', 'alasan' => 'Cocok dengan rekening koran',
    ])->assertSessionHasNoErrors();

    rekHalaman()->assertSee('Tidak ada pembayaran yang perlu direkonsiliasi. Backfill tuntas.');
    expect(PembayaranPesanan::query()->perluRekonsiliasi()->count())->toBe(0);
});

it('sidebar super-admin memuat menu Pembayaran dan badge jumlah yang menunggu, admin biasa tidak melihatnya', function () {
    $this->actingAs($this->superAdmin);

    // Daftar kosong: menu ada, badge tidak
    $this->get(route('admin.activity-log.index'))->assertOk()
        ->assertSee(route('admin.pembayaran.rekonsiliasi.index'), false)
        ->assertDontSee('data-badge-rekonsiliasi', false);

    rekBaris();
    rekBaris([], ['email' => 'dua@example.test']);

    $html = $this->get(route('admin.activity-log.index'))->assertOk()->getContent();
    expect($html)->toContain('data-badge-rekonsiliasi')
        ->and($html)->toMatch('/data-badge-rekonsiliasi[^>]*>\s*2\s*</');

    // Admin biasa: tidak ada menu rekonsiliasi dan tidak ada badge
    $this->actingAs($this->admin)->get(route('admin.pesan-program.index'))->assertOk()
        ->assertDontSee(route('admin.pembayaran.rekonsiliasi.index'), false)
        ->assertDontSee('data-badge-rekonsiliasi', false);
});

it('tautan submenu Perlu Rekonsiliasi tidak melipat: teks dan badge angka tetap satu baris pada sidebar 1280 dan 1366 px', function () {
    // Terukur lewat Playwright: ruang teks submenu 140 px (padding 2rem kiri dan kanan) tidak muat "Perlu Rekonsiliasi" (sekitar 120 px)
    // ditambah badge, sehingga badge turun ke baris kedua. Tautan ini saja yang tidak boleh melipat dan sedikit dilonggarkan kanannya.
    rekBaris();
    $this->actingAs($this->superAdmin);

    $html = $this->get(route('admin.activity-log.index'))->assertOk()->getContent();
    preg_match('/<a href="[^"]*pembayaran\/rekonsiliasi"([^>]*)>\s*Perlu Rekonsiliasi\s*<span[^>]*data-badge-rekonsiliasi="menu"/', $html, $tautan);

    expect($tautan)->not->toBeEmpty()
        ->and($tautan[1] ?? '')->toContain('text-nowrap')
        ->and($tautan[1] ?? '')->toContain('pe-2');
});

it('badge menurun setelah baris dikonfirmasi', function () {
    $baris = rekBaris();
    rekBaris([], ['email' => 'dua@example.test']);
    $this->actingAs($this->superAdmin);

    $this->post(route('admin.pembayaran.rekonsiliasi.konfirmasi', $baris));

    expect($this->get(route('admin.activity-log.index'))->getContent())
        ->toMatch('/data-badge-rekonsiliasi[^>]*>\s*1\s*</');
});
