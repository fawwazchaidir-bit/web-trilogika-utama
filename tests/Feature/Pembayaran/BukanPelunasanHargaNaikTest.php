<?php

use App\Exceptions\PembayaranDitolak;
use App\Http\Controllers\Admin\ActivityLogController;
use App\Models\PembayaranPesanan;
use App\Models\PesanProgram;
use App\Services\Payment\PembayaranService;
use App\Support\DashboardMetrics;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\PembayaranFixtures as F;

/**
 * Aksi rekonsiliasi "Bukan pelunasan (harga program naik)" (super-admin).
 *
 * Aturan backfill menganggap pesanan paid_full yang harganya di bawah harga program sebagai "dulu DP lalu diubah Full",
 * lalu menambah baris pelunasan fiktif. Itu salah bila harga PROGRAM naik sesudah pesanan lunas. Aksi ini membuang baris
 * pelunasan itu dengan benar: void, total_tagihan turun ke uang yang benar-benar diterima, discount_amount tidak
 * disentuh, status tidak pernah singgah di paid_dp, dan omzet historis kembali ke nilai sebelum backfill.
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
 * Pesanan lama paid_full seharga Rp1.000.000, padahal harga program kini Rp1.500.000 (harga naik), dibackfill sungguhan:
 * menghasilkan DP Rp1.000.000 (pasti) dan pelunasan Rp500.000 palsu bertanda perlu_rekonsiliasi pada updated_at.
 *
 * @return array{0: PesanProgram, 1: PembayaranPesanan, 2: PembayaranPesanan} pesanan, baris DP, baris pelunasan
 */
function bnpPesananHargaNaik(array $atribut = []): array
{
    $pesanan = F::lama($atribut + [
        'status' => 'paid_full', 'harga' => 1000000,
        'paid_at' => '2026-11-05 10:00:00', 'updated_at' => '2026-11-20 12:00:00',
    ]);

    test()->artisan('pembayaran:backfill')->assertSuccessful();

    $baris = PembayaranPesanan::query()->where('pesan_program_id', $pesanan->id)->orderBy('id')->get();
    expect($baris)->toHaveCount(2)->and($baris[1]->jenis)->toBe('pelunasan')->and($baris[1]->perlu_rekonsiliasi)->toBeTrue();

    return [$pesanan->fresh(), $baris[0], $baris[1]];
}

function bnpOmzet(string $periode): float
{
    return DashboardMetrics::ringkasan($periode, true)['omzet']['total'];
}

function bnpAksi(PembayaranPesanan $baris, string $alasan = 'Harga program naik setelah pesanan lunas, tidak ada pelunasan')
{
    return F::layanan()->bukanPelunasan($baris, $alasan, test()->superAdmin);
}

// ---------------------------------------------------------------------------------------------------------------------
// Hasil pada data
// ---------------------------------------------------------------------------------------------------------------------

it('membuang pelunasan palsu: void, tagihan turun ke uang yang diterima, discount_amount utuh, status tetap paid_full', function () {
    [$pesanan, $dp, $pelunasan] = bnpPesananHargaNaik();
    expect((int) $pesanan->total_tagihan)->toBe(1500000)->and((int) $pesanan->total_dibayar)->toBe(1500000)
        ->and($pesanan->status)->toBe('paid_full')->and((float) $pesanan->discount_amount)->toBe(0.0);

    $hasil = bnpAksi($pelunasan, 'Harga program naik setelah pesanan lunas');

    $pelunasan->refresh();
    expect($hasil->is($pelunasan))->toBeTrue()
        ->and($pelunasan->dibatalkan_at)->not->toBeNull()
        ->and($pelunasan->dibatalkan_oleh)->toBe($this->superAdmin->id)
        ->and($pelunasan->alasan_batal)->toContain('Harga program naik setelah pesanan lunas')
        // Flag dikosongkan: baris yang gugur tidak perlu direkonsiliasi lagi
        ->and($pelunasan->perlu_rekonsiliasi)->toBeFalse()
        // Baris tidak pernah dihapus
        ->and(PembayaranPesanan::query()->where('pesan_program_id', $pesanan->id)->count())->toBe(2);

    $dp->refresh();
    $pesanan->refresh();
    expect($dp->dibatalkan_at)->toBeNull()
        ->and((int) $dp->nominal)->toBe(1000000)
        // Sisa baris itu sebenarnya pembayaran penuh, bukan DP: jenisnya disesuaikan agar buku besar dan ekspor tidak berdusta
        ->and($dp->jenis)->toBe('penuh')
        ->and((int) $pesanan->total_tagihan)->toBe(1000000)
        ->and((int) $pesanan->total_dibayar)->toBe(1000000)
        ->and($pesanan->sisaTagihan())->toBe(0)
        // Kenaikan harga BUKAN potongan harga
        ->and((float) $pesanan->discount_amount)->toBe(0.0)
        ->and($pesanan->status)->toBe('paid_full')
        // paid_at lama tetap; lunas_at = tanggal bayar pembayaran yang tersisa
        ->and($pesanan->paid_at)->toBe('2026-11-05 10:00:00')
        ->and($pesanan->lunas_at->format('Y-m-d H:i:s'))->toBe('2026-11-05 10:00:00');
});

it('tidak pernah menjadikan status paid_dp, tidak menurunkan status, dan tidak menyentuh discount_amount (tanpa transisi sementara)', function () {
    [$pesanan, , $pelunasan] = bnpPesananHargaNaik();
    Activity::query()->delete();

    // Semua UPDATE ke pesan_programs diamati: tidak boleh ada yang menulis status paid_dp atau mengubah discount_amount.
    $pembaruan = [];
    DB::listen(function ($q) use (&$pembaruan) {
        if (preg_match('/^\s*update\s+[`"]?pesan_programs[`"]?/i', $q->sql) === 1) {
            $pembaruan[] = ['sql' => $q->sql, 'bindings' => $q->bindings];
        }
    });

    bnpAksi($pelunasan);

    expect($pembaruan)->not->toBeEmpty();
    foreach ($pembaruan as $p) {
        expect($p['bindings'])->not->toContain('paid_dp')
            ->and($p['sql'])->not->toContain('discount_amount');
    }

    expect(F::log('status_pesanan_diturunkan'))->toHaveCount(0);

    // Log perubahan model pesanan (bila ada) tidak memuat perubahan status maupun diskon
    $logPesanan = Activity::query()->where('subject_type', $pesanan->getMorphClass())->where('subject_id', $pesanan->id)->get();
    foreach ($logPesanan as $log) {
        $atribut = (array) ($log->properties['attributes'] ?? []);
        expect($atribut)->not->toHaveKey('status')->and($atribut)->not->toHaveKey('discount_amount');
    }
});

it('omzet historis kembali ke nilai sebelum backfill dan cache dashboard dilupakan', function () {
    [, , $pelunasan] = bnpPesananHargaNaik();

    // Sesudah backfill: DP Rp1.000.000 dan pelunasan palsu Rp500.000 sama-sama jatuh di November
    expect(bnpOmzet('bulan-lalu'))->toBe(1500000.0)->and(bnpOmzet('bulan-ini'))->toBe(0.0);

    // Cache TIDAK dikosongkan manual: aksi harus melupakannya sendiri
    bnpAksi($pelunasan);

    expect(bnpOmzet('bulan-lalu'))->toBe(1000000.0)->and(bnpOmzet('bulan-ini'))->toBe(0.0);
});

it('pesanan tidak masuk Piutang DP maupun filter ada sisa sesudah aksi', function () {
    [$pesanan, , $pelunasan] = bnpPesananHargaNaik();

    bnpAksi($pelunasan);

    expect(PesanProgram::query()->adaSisaTagihan()->whereKey($pesanan->id)->exists())->toBeFalse()
        ->and(DashboardMetrics::ringkasan('bulan-ini', true)['piutang_dp']['jumlah'])->toBe(0);
});

it('pesanan tanpa paid_at lama tetap tanpa paid_at (jejak lama tidak ditulis ulang)', function () {
    [$pesanan, , $pelunasan] = bnpPesananHargaNaik(['paid_at' => null, 'email' => 'tanpa-paid-at@example.test']);
    expect($pesanan->paid_at)->toBeNull();

    bnpAksi($pelunasan);

    $pesanan->refresh();
    expect($pesanan->paid_at)->toBeNull()
        ->and($pesanan->status)->toBe('paid_full')
        // lunas_at memakai tanggal DP yang tersisa (= updated_at lama, tanggal yang dipakai backfill)
        ->and($pesanan->lunas_at->format('Y-m-d H:i:s'))->toBe('2026-11-20 12:00:00');
});

it('diskon yang sah tetap utuh: tagihan turun ke uang yang diterima tanpa mengubah discount_amount', function () {
    [$pesanan, , $pelunasan] = bnpPesananHargaNaik(['discount_amount' => 200000, 'email' => 'diskon@example.test']);
    // tagihan = harga program (1.500.000) - diskon (200.000) = 1.300.000; DP = 1.000.000 + pelunasan palsu 300.000
    expect((int) $pesanan->total_tagihan)->toBe(1300000)->and((int) $pelunasan->nominal)->toBe(300000);

    bnpAksi($pelunasan);

    $pesanan->refresh();
    expect((int) $pesanan->total_tagihan)->toBe(1000000)
        ->and((float) $pesanan->discount_amount)->toBe(200000.0)
        ->and($pesanan->status)->toBe('paid_full');
});

it('pesanan yang sudah dibatalkan tetap canceled dan uangnya tetap tercatat', function () {
    [$pesanan, , $pelunasan] = bnpPesananHargaNaik();
    F::layanan()->tandaiBatal($pesanan, $this->admin);

    bnpAksi($pelunasan);

    $pesanan->refresh();
    expect($pesanan->status)->toBe('canceled')
        ->and((int) $pesanan->total_tagihan)->toBe(1000000)
        ->and((int) $pesanan->total_dibayar)->toBe(1000000);
});

it('refund yang sudah dicatat tidak dihapus diam-diam: tagihan memakai uang yang diterima (bruto), jadi sisa refund tetap terlihat', function () {
    [$pesanan, , $pelunasan] = bnpPesananHargaNaik();
    F::layanan()->catatRefund($pesanan, 100000, 'Sebagian dikembalikan', $this->superAdmin, ['dibayar_at' => '2026-12-01']);
    expect((int) $pesanan->fresh()->total_dibayar)->toBe(1400000);

    bnpAksi($pelunasan);

    // Tagihan = pembayaran masuk yang berlaku (1.000.000); refund tetap mengurangi total dibayar seperti biasa
    $pesanan->refresh();
    expect((int) $pesanan->total_tagihan)->toBe(1000000)
        ->and((int) $pesanan->total_dibayar)->toBe(900000)
        ->and($pesanan->status)->toBe('paid_dp')
        ->and($pesanan->sisaTagihan())->toBe(100000);
});

it('mencatat log pembayaran_bukan_pelunasan dengan alasan, angka sebelum/sesudah, dan pelaku', function () {
    [$pesanan, , $pelunasan] = bnpPesananHargaNaik();
    Activity::query()->delete();

    bnpAksi($pelunasan, 'Harga program naik pada Februari 2026');

    $log = F::log('pembayaran_bukan_pelunasan');
    expect($log)->toHaveCount(1);
    $p = $log->first()->properties;
    expect($log->first()->causer_id)->toBe($this->superAdmin->id)
        ->and($p['alasan'])->toBe('Harga program naik pada Februari 2026')
        ->and($p['pesan_program_id'])->toBe($pesanan->id)
        ->and($p['nominal_dibatalkan'])->toBe(500000)
        ->and($p['total_tagihan_sebelumnya'])->toBe(1500000)
        ->and($p['total_tagihan_sesudahnya'])->toBe(1000000)
        ->and($p['total_dibayar'])->toBe(1000000)
        ->and($p['discount_amount'])->toEqual(0)
        ->and($p['status_sebelumnya'])->toBe('paid_full')
        ->and($p['status_sesudahnya'])->toBe('paid_full');

    // Bukan void biasa: tidak ada log pembayaran_dibatalkan ganda
    expect(F::log('pembayaran_dibatalkan'))->toHaveCount(0);
});

it('event terdaftar di daftar event log aktivitas dengan label Indonesia', function () {
    expect(PembayaranService::EVENTS)->toContain('pembayaran_bukan_pelunasan')
        ->and(ActivityLogController::EVENTS)->toContain('pembayaran_bukan_pelunasan')
        ->and(ActivityLogController::EVENT_LABEL)->toHaveKey('pembayaran_bukan_pelunasan');
});

// ---------------------------------------------------------------------------------------------------------------------
// Penolakan (service)
// ---------------------------------------------------------------------------------------------------------------------

it('menolak admin biasa (403) tanpa mengubah apa pun', function () {
    [$pesanan, , $pelunasan] = bnpPesananHargaNaik();

    $e = F::tolak(fn () => F::layanan()->bukanPelunasan($pelunasan, 'Coba', $this->admin));

    expect($e->httpStatus)->toBe(403)->and($e->kode)->toBe(PembayaranDitolak::KODE_TIDAK_BERWENANG)
        ->and($pelunasan->fresh()->dibatalkan_at)->toBeNull()
        ->and((int) $pesanan->fresh()->total_tagihan)->toBe(1500000);
});

it('mewajibkan alasan', function () {
    [, , $pelunasan] = bnpPesananHargaNaik();

    $e = F::tolak(fn () => F::layanan()->bukanPelunasan($pelunasan, '   ', $this->superAdmin));

    expect($e->kode)->toBe(PembayaranDitolak::KODE_ALASAN_WAJIB)
        ->and($pelunasan->fresh()->dibatalkan_at)->toBeNull();
});

it('menolak kiriman kedua pada baris yang sama tanpa log kedua', function () {
    [, , $pelunasan] = bnpPesananHargaNaik();
    bnpAksi($pelunasan);

    $e = F::tolak(fn () => bnpAksi($pelunasan));

    expect($e->kode)->toBe(PembayaranDitolak::KODE_ATURAN_JENIS)->and($e->getMessage())->toContain('sudah dibatalkan')
        ->and(F::log('pembayaran_bukan_pelunasan'))->toHaveCount(1);
});

it('hanya untuk baris pelunasan hasil backfill yang menunggu rekonsiliasi', function (Closure $siapkan, string $potongan) {
    [$pesanan, $dp, $pelunasan] = bnpPesananHargaNaik();
    $sasaran = $siapkan($pesanan, $dp, $pelunasan);
    $tagihan = (int) $pesanan->fresh()->total_tagihan;

    $e = F::tolak(fn () => bnpAksi($sasaran));

    expect($e->kode)->toBe(PembayaranDitolak::KODE_ATURAN_JENIS)->and($e->getMessage())->toContain($potongan)
        ->and((int) $pesanan->fresh()->total_tagihan)->toBe($tagihan)
        ->and(F::log('pembayaran_bukan_pelunasan'))->toHaveCount(0);
})->with([
    'baris DP' => [fn ($pesanan, $dp) => tap($dp, fn ($b) => $b->forceFill(['perlu_rekonsiliasi' => true])->save()), 'pelunasan'],
    'sudah dikonfirmasi' => [fn ($pesanan, $dp, $pelunasan) => tap($pelunasan, fn ($b) => $b->forceFill(['perlu_rekonsiliasi' => false])->save()), 'rekonsiliasi'],
    'bukan hasil migrasi' => [fn ($pesanan, $dp, $pelunasan) => tap($pelunasan, fn ($b) => $b->forceFill(['sumber' => 'manual'])->save()), 'migrasi'],
]);

it('menolak bila tidak ada pembayaran lain yang berlaku (gunakan Batalkan pembayaran biasa)', function () {
    [$pesanan, $dp, $pelunasan] = bnpPesananHargaNaik();
    F::layanan()->batalkan($dp, 'DP keliru', $this->superAdmin);
    $pelunasan->forceFill(['perlu_rekonsiliasi' => true])->save();

    $e = F::tolak(fn () => bnpAksi($pelunasan));

    expect($e->kode)->toBe(PembayaranDitolak::KODE_ATURAN_JENIS)->and($e->getMessage())->toContain('pembayaran lain')
        ->and($pelunasan->fresh()->dibatalkan_at)->toBeNull();
});

it('menolak bila pembayaran lain sudah memenuhi tagihan (selisih bukan akibat baris ini): tepat sama dan lebih', function (int $nominalLain) {
    [$pesanan, $dp, $pelunasan] = bnpPesananHargaNaik(['email' => 'lain-penuh-'.$nominalLain.'@example.test']);
    // Tagihan Rp1.500.000. Uang lain (bukan refund, masih berlaku) kini memenuhi atau melampauinya: pelunasan ini bukan penyebab selisih
    $dp->forceFill(['nominal' => $nominalLain])->save();
    F::layanan()->hitungUlang($pesanan->fresh());
    $sebelum = $pesanan->fresh()->only(['status', 'total_tagihan', 'total_dibayar', 'discount_amount']);
    Activity::query()->delete();

    $e = F::tolak(fn () => bnpAksi($pelunasan));

    expect($e->kode)->toBe(PembayaranDitolak::KODE_ATURAN_JENIS)
        ->and($e->getMessage())->toContain('sudah memenuhi tagihan')
        ->and($e->getMessage())->toContain('Batalkan pembayaran biasa')
        ->and($pelunasan->fresh()->dibatalkan_at)->toBeNull()
        ->and($pelunasan->fresh()->perlu_rekonsiliasi)->toBeTrue()
        ->and($pesanan->fresh()->only(['status', 'total_tagihan', 'total_dibayar', 'discount_amount']))->toEqual($sebelum)
        ->and(F::log('pembayaran_bukan_pelunasan'))->toHaveCount(0);
})->with([
    'tepat sama dengan tagihan' => [1500000],
    'melebihi tagihan' => [1600000],
]);

it('pembayaran lain yang kurang satu rupiah dari tagihan belum memenuhi tagihan, jadi aksi masih berjalan', function () {
    [$pesanan, $dp, $pelunasan] = bnpPesananHargaNaik(['email' => 'lain-kurang@example.test']);
    $dp->forceFill(['nominal' => 1499999])->save();
    F::layanan()->hitungUlang($pesanan->fresh());

    bnpAksi($pelunasan);

    expect($pelunasan->fresh()->dibatalkan_at)->not->toBeNull()
        ->and((int) $pesanan->fresh()->total_tagihan)->toBe(1499999);
});

it('alasan void tersimpan dengan awalan "Bukan pelunasan (harga program naik): " supaya riwayat pesanan menjelaskan asal baris yang dicoret', function () {
    [, , $pelunasan] = bnpPesananHargaNaik(['email' => 'awalan@example.test']);

    bnpAksi($pelunasan, 'Harga program naik pada Februari 2026');

    expect($pelunasan->fresh()->alasan_batal)->toBe('Bukan pelunasan (harga program naik): Harga program naik pada Februari 2026');
});

it('alasan terlalu panjang ditolak', function () {
    [, , $pelunasan] = bnpPesananHargaNaik();

    $e = F::tolak(fn () => bnpAksi($pelunasan, str_repeat('a', 501)));

    expect($e->getMessage())->toContain('terlalu panjang');
});

// ---------------------------------------------------------------------------------------------------------------------
// Halaman rekonsiliasi (web)
// ---------------------------------------------------------------------------------------------------------------------

it('tamu diarahkan ke login dan admin biasa mendapat 403 pada rute aksi baru', function () {
    [$pesanan, , $pelunasan] = bnpPesananHargaNaik();
    $url = route('admin.pembayaran.rekonsiliasi.bukan-pelunasan', $pelunasan);

    $this->post($url, ['alasan' => 'x'])->assertRedirect(route('login'));
    $this->actingAs($this->admin)->post($url, ['alasan' => 'x'])->assertForbidden();

    expect($pelunasan->fresh()->dibatalkan_at)->toBeNull()
        ->and((int) $pesanan->fresh()->total_tagihan)->toBe(1500000)
        ->and(F::log('pembayaran_bukan_pelunasan'))->toHaveCount(0);
});

it('halaman menawarkan aksi hanya pada baris pelunasan hasil backfill, lengkap dengan penjelasan harga naik', function () {
    [, , $pelunasan] = bnpPesananHargaNaik(['nama' => 'Hana Hargaberubah', 'email' => 'hana@example.test']);

    // Baris perlu rekonsiliasi lain yang BUKAN pelunasan (kategori "program hilang"): tidak boleh ada tombol aksi baru
    $lain = F::pesanan('FULL', ['nama' => 'Lani Lain', 'order_id' => 'ORD-LAIN-9', 'email' => 'lani@example.test']);
    $barisLain = PembayaranPesanan::factory()->perluRekonsiliasi()->penuh(1500000)->create(['pesan_program_id' => $lain->id, 'dibayar_at' => '2026-11-10 10:00:00']);
    F::layanan()->hitungUlang($lain);

    $html = $this->actingAs($this->superAdmin)->get(route('admin.pembayaran.rekonsiliasi.index'))->assertOk()->getContent();

    expect($html)->toContain('Bukan pelunasan (harga program naik)')
        ->and($html)->toContain('data-aksi-bukan-pelunasan="'.$pelunasan->id.'"')
        ->and($html)->not->toContain('data-aksi-bukan-pelunasan="'.$barisLain->id.'"')
        ->and($html)->toContain(route('admin.pembayaran.rekonsiliasi.bukan-pelunasan', $pelunasan))
        // Penjelasan dampak yang terbaca oleh super-admin sebelum menekan tombol
        ->and($html)->toContain('harga program naik')
        ->and($html)->toContain('tanpa menambah potongan harga');
});

it('super-admin menjalankan aksi lewat halaman: sukses, baris hilang dari daftar, dan log tercatat', function () {
    [$pesanan, , $pelunasan] = bnpPesananHargaNaik();
    $this->actingAs($this->superAdmin);

    $this->post(route('admin.pembayaran.rekonsiliasi.bukan-pelunasan', $pelunasan), [
        '_baris' => $pelunasan->id, 'alasan' => 'Harga program naik setelah pesanan lunas',
    ])
        ->assertRedirect(route('admin.pembayaran.rekonsiliasi.index'))
        ->assertSessionHasNoErrors()
        ->assertSessionHas('success');

    expect($pelunasan->fresh()->dibatalkan_at)->not->toBeNull()
        ->and((int) $pesanan->fresh()->total_tagihan)->toBe(1000000)
        ->and(F::log('pembayaran_bukan_pelunasan'))->toHaveCount(1);

    $this->get(route('admin.pembayaran.rekonsiliasi.index'))->assertOk()
        ->assertSee('Backfill tuntas.')
        ->assertDontSee('data-aksi-bukan-pelunasan', false);
});

it('validasi: alasan wajib dan maksimal 500 karakter dengan pesan Indonesia, tanpa mengubah data', function (string $alasan, string $pesan) {
    [$pesanan, , $pelunasan] = bnpPesananHargaNaik();
    $this->actingAs($this->superAdmin);

    $this->from(route('admin.pembayaran.rekonsiliasi.index'))
        ->post(route('admin.pembayaran.rekonsiliasi.bukan-pelunasan', $pelunasan), ['_baris' => $pelunasan->id, '_aksi' => 'bukan-pelunasan', 'alasan' => $alasan])
        ->assertRedirect(route('admin.pembayaran.rekonsiliasi.index'))
        ->assertSessionHasErrors(['alasan' => $pesan]);

    expect($pelunasan->fresh()->dibatalkan_at)->toBeNull()
        ->and((int) $pesanan->fresh()->total_tagihan)->toBe(1500000);

    // Pesan tampil di form aksi ini (bukan di form "Ubah tanggal/nominal" yang memakai nama isian yang sama) dan form terbuka
    $html = $this->get(route('admin.pembayaran.rekonsiliasi.index'))->assertOk()->getContent();
    preg_match('/data-form-bukan-pelunasan="'.$pelunasan->id.'".*?<\/form>/s', $html, $bukan);
    preg_match('/data-form-koreksi="'.$pelunasan->id.'".*?<\/form>/s', $html, $koreksi);
    expect($bukan[0] ?? '')->toContain($pesan)
        ->and($koreksi[0] ?? '')->not->toContain($pesan)
        ->and($html)->toMatch('/class="collapse show" id="bukan-pelunasan-'.$pelunasan->id.'"/');
})->with([
    'kosong' => ['', 'Alasan wajib diisi.'],
    'hanya spasi' => ['   ', 'Alasan wajib diisi.'],
    'terlalu panjang' => [str_repeat('a', 501), 'Alasan maksimal 500 karakter.'],
]);

it('penolakan bisnis service tampil sebagai pesan di halaman, bukan error server', function () {
    [, , $pelunasan] = bnpPesananHargaNaik();
    $pelunasan->forceFill(['perlu_rekonsiliasi' => false])->save();
    $this->actingAs($this->superAdmin);

    $this->post(route('admin.pembayaran.rekonsiliasi.bukan-pelunasan', $pelunasan), ['alasan' => 'Harga naik'])
        ->assertRedirect()
        ->assertSessionHasErrors('pembayaran');
});

it('aksi tetap berfungsi untuk pesanan yang sudah dihapus (soft delete) dan pesanannya tidak dipulihkan', function () {
    [$pesanan, , $pelunasan] = bnpPesananHargaNaik();
    $pesanan->delete();
    $this->actingAs($this->superAdmin);

    $this->post(route('admin.pembayaran.rekonsiliasi.bukan-pelunasan', $pelunasan), ['alasan' => 'Harga program naik'])
        ->assertSessionHasNoErrors();

    $dihapus = PesanProgram::withTrashed()->findOrFail($pesanan->id);
    expect((int) $dihapus->total_tagihan)->toBe(1000000)->and($dihapus->trashed())->toBeTrue();
});

// ---------------------------------------------------------------------------------------------------------------------
// Pengaman total dibayar negatif (sama dengan Batalkan pembayaran biasa)
// ---------------------------------------------------------------------------------------------------------------------

/** Nilai bersih seluruh baris yang berlaku (refund negatif): harus selalu sama dengan total_dibayar pesanan. */
function bnpNilaiBersihBuku(PesanProgram $pesanan): int
{
    return (int) PembayaranPesanan::query()->where('pesan_program_id', $pesanan->id)->berlaku()->get()
        ->sum(fn (PembayaranPesanan $b) => $b->nilai_bersih);
}

it('menolak bila refund melebihi uang yang tersisa sesudah pelunasan palsu dibuang, tanpa mengubah apa pun', function () {
    // Pesanan lama paid_full seharga DP Rp500.000, harga program Rp1.500.000: backfill membuat DP 500.000 + pelunasan palsu 1.000.000
    [$pesanan, $dp, $pelunasan] = bnpPesananHargaNaik(['harga' => 500000, 'email' => 'refund-besar@example.test']);
    expect((int) $pelunasan->nominal)->toBe(1000000)->and((int) $dp->nominal)->toBe(500000);

    // Refund Rp1.000.000 sah selama pelunasan palsu masih dihitung (total dibayar Rp1.500.000)
    $refund = F::layanan()->catatRefund($pesanan, 1000000, 'Peserta mundur', $this->superAdmin, ['dibayar_at' => '2026-12-01']);
    $pesanan->refresh();
    expect((int) $pesanan->total_dibayar)->toBe(500000)->and(bnpNilaiBersihBuku($pesanan))->toBe(500000);

    $sebelum = $pesanan->only(['status', 'total_tagihan', 'total_dibayar', 'paid_at', 'lunas_at', 'discount_amount']);
    Activity::query()->delete();

    // Membuang pelunasan membuat bukunya 500.000 - 1.000.000 = -500.000: ditolak seperti Batalkan pembayaran biasa
    $e = F::tolak(fn () => bnpAksi($pelunasan));

    expect($e->kode)->toBe(PembayaranDitolak::KODE_ATURAN_JENIS)
        ->and($e->getMessage())->toContain('negatif')
        ->and($e->getMessage())->toContain('refund');

    $pelunasan->refresh();
    $pesanan->refresh();
    expect($pelunasan->dibatalkan_at)->toBeNull()
        ->and($pelunasan->perlu_rekonsiliasi)->toBeTrue()
        ->and($dp->fresh()->jenis)->toBe('dp')
        ->and($refund->fresh()->dibatalkan_at)->toBeNull()
        ->and($pesanan->only(['status', 'total_tagihan', 'total_dibayar', 'paid_at', 'lunas_at', 'discount_amount']))->toEqual($sebelum)
        // Invarian inti: total_dibayar == jumlah bersih baris yang berlaku
        ->and((int) $pesanan->total_dibayar)->toBe(bnpNilaiBersihBuku($pesanan))
        ->and(F::log('pembayaran_bukan_pelunasan'))->toHaveCount(0)
        ->and(F::log('pembayaran_dibatalkan'))->toHaveCount(0);
});

it('pesan penolakan menyebut refund dan langkah berikutnya, tanpa kata Pembatalan yang membingungkan', function () {
    [$pesanan, , $pelunasan] = bnpPesananHargaNaik(['harga' => 500000, 'email' => 'pesan-jelas@example.test']);
    F::layanan()->catatRefund($pesanan, 1000000, 'Peserta mundur', $this->superAdmin, ['dibayar_at' => '2026-12-01']);

    $e = F::tolak(fn () => bnpAksi($pelunasan));

    expect($e->getMessage())->toContain('refund yang sudah tercatat melebihi uang yang akan tersisa')
        ->and($e->getMessage())->toContain('Periksa dulu baris refund')
        ->and($e->getMessage())->toContain('halaman pesanan')
        ->and($e->getMessage())->not->toContain('Pembatalan');
});

it('pesan penolakan total negatif tampil di halaman rekonsiliasi sesudah aksi (tingkat HTTP)', function () {
    [$pesanan, , $pelunasan] = bnpPesananHargaNaik(['harga' => 500000, 'email' => 'pesan-http@example.test']);
    F::layanan()->catatRefund($pesanan, 1000000, 'Peserta mundur', $this->superAdmin, ['dibayar_at' => '2026-12-01']);
    $this->actingAs($this->superAdmin);
    $indeks = route('admin.pembayaran.rekonsiliasi.index');

    $this->from($indeks)
        ->post(route('admin.pembayaran.rekonsiliasi.bukan-pelunasan', $pelunasan), [
            '_baris' => $pelunasan->id, '_aksi' => 'bukan-pelunasan', 'alasan' => 'Harga program naik setelah pesanan lunas',
        ])
        ->assertRedirect($indeks)
        ->assertSessionHasErrors('pembayaran');

    // Pesan terbaca super-admin di halaman (bukan error server), dan baris belum berubah
    $html = $this->followingRedirects()->from($indeks)
        ->post(route('admin.pembayaran.rekonsiliasi.bukan-pelunasan', $pelunasan), [
            '_baris' => $pelunasan->id, '_aksi' => 'bukan-pelunasan', 'alasan' => 'Harga program naik setelah pesanan lunas',
        ])
        ->assertOk()->getContent();

    expect($html)->toContain('refund yang sudah tercatat melebihi uang yang akan tersisa')
        ->and($html)->toContain('Periksa dulu baris refund dan pembayaran yang dibatalkan (void) di halaman pesanan')
        ->and($html)->not->toContain('Pembatalan ini membuat total dibayar')
        ->and($pelunasan->fresh()->dibatalkan_at)->toBeNull()
        ->and(F::log('pembayaran_bukan_pelunasan'))->toHaveCount(0);
});

it('pembanding: void biasa pada kasus yang sama juga ditolak dengan alasan yang sama', function () {
    [$pesanan, , $pelunasan] = bnpPesananHargaNaik(['harga' => 500000, 'email' => 'pembanding@example.test']);
    F::layanan()->catatRefund($pesanan, 1000000, 'Peserta mundur', $this->superAdmin, ['dibayar_at' => '2026-12-01']);

    $e = F::tolak(fn () => F::layanan()->batalkan($pelunasan, 'Coba void', $this->superAdmin));

    expect($e->getMessage())->toContain('negatif');
});

it('refund yang pas sebesar sisa uang (bersih nol) masih boleh: buku dan total dibayar tetap sama dan tidak negatif', function () {
    [$pesanan, , $pelunasan] = bnpPesananHargaNaik(['harga' => 500000, 'email' => 'refund-pas@example.test']);
    // Refund sebesar DP yang akan tersisa (500.000): sesudah pelunasan dibuang buku bernilai tepat 0, bukan negatif
    F::layanan()->catatRefund($pesanan, 500000, 'Sebagian dikembalikan', $this->superAdmin, ['dibayar_at' => '2026-12-01']);

    bnpAksi($pelunasan);

    $pesanan->refresh();
    expect($pelunasan->fresh()->dibatalkan_at)->not->toBeNull()
        ->and(bnpNilaiBersihBuku($pesanan))->toBe(0)
        ->and((int) $pesanan->total_dibayar)->toBe(bnpNilaiBersihBuku($pesanan));
});

// ---------------------------------------------------------------------------------------------------------------------
// Isian lama dibuka kembali hanya pada form yang barusan dikirim (form "Ubah tanggal/nominal" dan "Bukan pelunasan"
// memakai nama isian "alasan" yang sama dan satu baris)
// ---------------------------------------------------------------------------------------------------------------------

/** Potongan HTML satu form pada kartu baris: 'data-form-koreksi' atau 'data-form-bukan-pelunasan'. */
function bnpForm(string $html, string $atribut, int $id): string
{
    preg_match('/'.preg_quote($atribut, '/').'="'.$id.'".*?<\/form>/s', $html, $m);

    return $m[0] ?? '';
}

/** @return array{nominal: string, dibayar_at: string, alasan: string} isi form "Ubah tanggal/nominal" seperti tampil di halaman */
function bnpIsiKoreksi(string $form, int $id): array
{
    preg_match('/id="koreksi-'.$id.'-nominal"[^>]*value="([^"]*)"/s', $form, $nominal);
    preg_match('/id="koreksi-'.$id.'-dibayar-at"[^>]*value="([^"]*)"/s', $form, $tanggal);
    preg_match('/<textarea[^>]*id="koreksi-'.$id.'-alasan"[^>]*>(.*?)<\/textarea>/s', $form, $alasan);

    return ['nominal' => $nominal[1] ?? '(tidak ada)', 'dibayar_at' => $tanggal[1] ?? '(tidak ada)', 'alasan' => $alasan[1] ?? '(tidak ada)'];
}

function bnpIsiBukan(string $form, int $id): string
{
    preg_match('/<textarea[^>]*id="bukan-pelunasan-'.$id.'-alasan"[^>]*>(.*?)<\/textarea>/s', $form, $alasan);

    return $alasan[1] ?? '(tidak ada)';
}

it('Bukan pelunasan ditolak service: form Bukan pelunasan terbuka dengan alasan lama, form Ubah tetap berisi nominal, tanggal asli baris dan alasan kosong', function () {
    [$pesanan, , $pelunasan] = bnpPesananHargaNaik(['harga' => 500000, 'email' => 'isian-bukan-service@example.test']);
    F::layanan()->catatRefund($pesanan, 1000000, 'Peserta mundur', $this->superAdmin, ['dibayar_at' => '2026-12-01']);
    $this->actingAs($this->superAdmin);
    $indeks = route('admin.pembayaran.rekonsiliasi.index');

    // Ditolak aturan bisnis (refund melebihi sisa uang), bukan validasi isian
    $html = $this->followingRedirects()->from($indeks)
        ->post(route('admin.pembayaran.rekonsiliasi.bukan-pelunasan', $pelunasan), [
            '_baris' => $pelunasan->id, '_aksi' => 'bukan-pelunasan', 'alasan' => 'Alasan lama bukan pelunasan',
        ])
        ->assertOk()->getContent();

    $asli = $pelunasan->fresh();
    $koreksi = bnpIsiKoreksi(bnpForm($html, 'data-form-koreksi', $pelunasan->id), $pelunasan->id);

    expect($html)->toContain('refund yang sudah tercatat melebihi uang yang akan tersisa')
        ->and(bnpIsiBukan(bnpForm($html, 'data-form-bukan-pelunasan', $pelunasan->id), $pelunasan->id))->toBe('Alasan lama bukan pelunasan')
        ->and($html)->toMatch('/class="collapse show" id="bukan-pelunasan-'.$pelunasan->id.'"/')
        // Form Ubah: nilai asli baris, alasan kosong, tidak ikut terbuka
        ->and($koreksi)->toBe([
            'nominal' => (string) (int) $asli->nominal,
            'dibayar_at' => $asli->dibayar_at->format('Y-m-d'),
            'alasan' => '',
        ])
        ->and(bnpForm($html, 'data-form-koreksi', $pelunasan->id))->not->toContain('Alasan lama bukan pelunasan')
        ->and($html)->not->toMatch('/class="collapse show" id="koreksi-'.$pelunasan->id.'"/')
        ->and($html)->toMatch('/data-bs-target="#koreksi-'.$pelunasan->id.'"\s+aria-expanded="false"/')
        ->and($html)->toMatch('/data-bs-target="#bukan-pelunasan-'.$pelunasan->id.'"\s+aria-expanded="true"/');
});

it('Bukan pelunasan ditolak validasi: alasan lama kembali di form Bukan pelunasan, form Ubah tidak ikut terisi alasan itu', function () {
    [, , $pelunasan] = bnpPesananHargaNaik(['email' => 'isian-bukan-validasi@example.test']);
    $this->actingAs($this->superAdmin);
    $indeks = route('admin.pembayaran.rekonsiliasi.index');
    $terlaluPanjang = str_repeat('a', 501);

    $html = $this->followingRedirects()->from($indeks)
        ->post(route('admin.pembayaran.rekonsiliasi.bukan-pelunasan', $pelunasan), [
            '_baris' => $pelunasan->id, '_aksi' => 'bukan-pelunasan', 'alasan' => $terlaluPanjang,
        ])
        ->assertOk()->getContent();

    $asli = $pelunasan->fresh();
    $koreksi = bnpIsiKoreksi(bnpForm($html, 'data-form-koreksi', $pelunasan->id), $pelunasan->id);

    expect(bnpIsiBukan(bnpForm($html, 'data-form-bukan-pelunasan', $pelunasan->id), $pelunasan->id))->toBe($terlaluPanjang)
        ->and($koreksi['nominal'])->toBe((string) (int) $asli->nominal)
        ->and($koreksi['dibayar_at'])->toBe($asli->dibayar_at->format('Y-m-d'))
        ->and($koreksi['alasan'])->toBe('')
        // Pesan "Alasan maksimal" milik form Bukan pelunasan, tidak muncul di form Ubah
        ->and(bnpForm($html, 'data-form-koreksi', $pelunasan->id))->not->toContain('Alasan maksimal 500 karakter.');
});

it('Ubah tanggal/nominal ditolak: form Ubah memuat isian lama, form Bukan pelunasan tetap kosong dan tertutup', function () {
    [, , $pelunasan] = bnpPesananHargaNaik(['email' => 'isian-ubah@example.test']);
    $this->actingAs($this->superAdmin);
    $indeks = route('admin.pembayaran.rekonsiliasi.index');

    // Nominal 1.600.000 melebihi tagihan 1.500.000: ditolak service, isian dikembalikan
    $html = $this->followingRedirects()->from($indeks)
        ->post(route('admin.pembayaran.rekonsiliasi.koreksi', $pelunasan), [
            '_baris' => $pelunasan->id, 'nominal' => 1600000, 'dibayar_at' => '2026-11-21', 'alasan' => 'Alasan lama ubah',
        ])
        ->assertOk()->getContent();

    expect(bnpIsiKoreksi(bnpForm($html, 'data-form-koreksi', $pelunasan->id), $pelunasan->id))->toBe([
        'nominal' => '1600000', 'dibayar_at' => '2026-11-21', 'alasan' => 'Alasan lama ubah',
    ])
        ->and($html)->toMatch('/class="collapse show" id="koreksi-'.$pelunasan->id.'"/')
        ->and(bnpIsiBukan(bnpForm($html, 'data-form-bukan-pelunasan', $pelunasan->id), $pelunasan->id))->toBe('')
        ->and($html)->not->toMatch('/class="collapse show" id="bukan-pelunasan-'.$pelunasan->id.'"/')
        ->and($html)->toMatch('/data-bs-target="#koreksi-'.$pelunasan->id.'"\s+aria-expanded="true"/')
        ->and($html)->toMatch('/data-bs-target="#bukan-pelunasan-'.$pelunasan->id.'"\s+aria-expanded="false"/');
});
