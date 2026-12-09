<?php

use App\Exceptions\PembayaranDitolak;
use App\Models\PembayaranPesanan;
use App\Models\PesanProgram;
use App\Models\PromoCode;
use App\Models\User;
use App\Services\Payment\PembayaranService;
use App\Support\DashboardMetrics;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\PembayaranFixtures as F;

/**
 * PembayaranService: satu-satunya pintu tulis pembayaran, status lunas, paid_at, lunas_at, dan total_dibayar.
 * Mencakup spesifikasi test 5, 6, 7, 10, 11, 13 dan 15 pada level service.
 */
beforeEach(function () {
    F::siapkanPeran();
    $this->travelTo(Carbon::parse('2026-12-08 10:00:00', config('app.timezone')));
    Activity::query()->delete();

    $this->superAdmin = F::superAdmin();
    $this->admin = F::admin();
});

// ---------------------------------------------------------------------------------------------------------------------
// catat(): DP, pelunasan, penuh
// ---------------------------------------------------------------------------------------------------------------------

it('mencatat DP: total_dibayar, status paid_dp, paid_at terisi, lunas_at kosong, dan log', function () {
    $pesanan = F::pesanan('DP');

    $baris = F::layanan()->catat($pesanan, F::data(['dibayar_at' => '2026-11-20 09:00:00', 'no_kwitansi' => 'KW-001', 'catatan' => 'DP awal']), $this->admin);

    expect($baris->jenis)->toBe('dp')
        ->and($baris->sumber)->toBe('manual')
        ->and($baris->metode)->toBe('tunai')
        ->and($baris->nominal)->toBe(500000)
        ->and($baris->no_kwitansi)->toBe('KW-001')
        ->and($baris->dicatat_oleh)->toBe($this->admin->id);

    $segar = $pesanan->fresh();
    expect($segar->total_dibayar)->toBe(500000)
        ->and($segar->status)->toBe('paid_dp')
        ->and($segar->paid_at)->toBe('2026-11-20 09:00:00')
        ->and($segar->lunas_at)->toBeNull()
        ->and($segar->sisaTagihan())->toBe(1000000);

    // objek yang dipegang pemanggil ikut menyala tanpa fresh()
    expect($pesanan->total_dibayar)->toBe(500000)->and($pesanan->status)->toBe('paid_dp');

    $log = F::log('pembayaran_dicatat');
    expect($log)->toHaveCount(1)
        ->and($log->first()->properties['nominal'])->toBe(500000)
        ->and($log->first()->properties['status_sesudahnya'])->toBe('paid_dp')
        ->and($log->first()->causer_id)->toBe($this->admin->id);
});

it('mencatat pelunasan setelah DP: paid_full, lunas_at = tanggal pelunasan, paid_at tidak berubah (test 5)', function () {
    $pesanan = F::pesanan('DP');
    F::layanan()->catat($pesanan, F::data(['dibayar_at' => '2026-11-20 09:00:00']), $this->admin);

    // form admin mengisi nominal bawaan = sisa tagihan
    $sisa = $pesanan->fresh()->sisaTagihan();
    F::layanan()->catat($pesanan, F::data(['jenis' => 'pelunasan', 'nominal' => $sisa, 'dibayar_at' => '2026-12-05 14:30:00']), $this->admin);

    $segar = $pesanan->fresh();
    expect($sisa)->toBe(1000000)
        ->and($segar->status)->toBe('paid_full')
        ->and($segar->total_dibayar)->toBe(1500000)
        ->and($segar->paid_at)->toBe('2026-11-20 09:00:00')
        ->and($segar->lunas_at->format('Y-m-d H:i:s'))->toBe('2026-12-05 14:30:00')
        ->and(F::jenis($segar))->toBe(['dp', 'pelunasan']);
});

it('menahan status paid_dp dan menghitung sisa dengan benar pada pelunasan sebagian (test 6)', function () {
    $pesanan = F::pesanan('DP');
    F::layanan()->catat($pesanan, F::data(), $this->admin);

    F::layanan()->catat($pesanan, F::data(['jenis' => 'pelunasan', 'nominal' => 400000]), $this->admin);

    $segar = $pesanan->fresh();
    expect($segar->status)->toBe('paid_dp')
        ->and($segar->total_dibayar)->toBe(900000)
        ->and($segar->sisaTagihan())->toBe(600000)
        ->and($segar->lunas_at)->toBeNull();
});

it('menolak nominal melebihi sisa tagihan dengan pesan rupiah dan tanpa baris baru (test 7)', function () {
    $pesanan = F::pesanan('DP');
    F::layanan()->catat($pesanan, F::data(), $this->admin);

    $e = F::tolak(fn () => F::layanan()->catat($pesanan, F::data(['jenis' => 'pelunasan', 'nominal' => 1000001]), $this->admin));

    expect($e->getMessage())->toBe('Nominal melebihi sisa tagihan (Rp 1.000.000).')
        ->and($e->field)->toBe('nominal')
        ->and($e->kode)->toBe(PembayaranDitolak::KODE_MELEBIHI_SISA)
        ->and($e->httpStatus)->toBe(422)
        ->and(PembayaranPesanan::query()->where('pesan_program_id', $pesanan->id)->count())->toBe(1)
        ->and($pesanan->fresh()->total_dibayar)->toBe(500000);
});

it('mencatat pembayaran penuh pada pesanan FULL dan menaikkan status ke paid_full', function () {
    $pesanan = F::pesanan();

    F::layanan()->catat($pesanan, F::data(['jenis' => 'penuh', 'nominal' => 1500000, 'metode' => 'transfer_langsung']), $this->admin);

    $segar = $pesanan->fresh();
    expect($segar->status)->toBe('paid_full')
        ->and($segar->total_dibayar)->toBe(1500000)
        ->and($segar->lunas_at)->not->toBeNull()
        ->and($segar->paid_at)->not->toBeNull();
});

it('menolak nominal nol, negatif, desimal, dan non-angka', function (mixed $nominal) {
    $pesanan = F::pesanan();

    $e = F::tolak(fn () => F::layanan()->catat($pesanan, F::data(['jenis' => 'penuh', 'nominal' => $nominal]), $this->admin));

    expect($e->field)->toBe('nominal')
        ->and(PembayaranPesanan::query()->count())->toBe(0);
})->with([0, -5, '12.5', 'abc', null, 1000.5]);

it('menolak aturan jenis: DP kedua, penuh setelah ada pembayaran, pelunasan tanpa pembayaran', function () {
    $pesanan = F::pesanan('DP');

    $e1 = F::tolak(fn () => F::layanan()->catat($pesanan, F::data(['jenis' => 'pelunasan', 'nominal' => 100000]), $this->admin));
    expect($e1->kode)->toBe(PembayaranDitolak::KODE_ATURAN_JENIS);

    F::layanan()->catat($pesanan, F::data(), $this->admin);

    $e2 = F::tolak(fn () => F::layanan()->catat($pesanan, F::data(['jenis' => 'dp', 'nominal' => 100000]), $this->admin));
    $e3 = F::tolak(fn () => F::layanan()->catat($pesanan, F::data(['jenis' => 'penuh', 'nominal' => 100000]), $this->admin));

    expect($e2->kode)->toBe(PembayaranDitolak::KODE_ATURAN_JENIS)
        ->and($e3->kode)->toBe(PembayaranDitolak::KODE_ATURAN_JENIS)
        ->and(PembayaranPesanan::query()->count())->toBe(1);
});

it('mengizinkan DP baru setelah seluruh pembayaran sebelumnya di-void (tidak ada pembayaran yang berlaku)', function () {
    $pesanan = F::pesanan('DP');
    $pertama = F::layanan()->catat($pesanan, F::data(), $this->admin);
    F::layanan()->batalkan($pertama, 'Salah input', $this->superAdmin);

    F::layanan()->catat($pesanan, F::data(['nominal' => 600000]), $this->admin);

    expect($pesanan->fresh()->total_dibayar)->toBe(600000)
        ->and(F::jenis($pesanan, semua: true))->toBe(['dp', 'dp'])
        ->and(F::jenis($pesanan))->toBe(['dp']);
});

it('menolak tanggal bayar di masa depan dan tanggal yang tidak valid', function () {
    $pesanan = F::pesanan();

    $depan = F::tolak(fn () => F::layanan()->catat($pesanan, F::data(['jenis' => 'penuh', 'nominal' => 1000, 'dibayar_at' => '2026-12-09 10:00:00']), $this->admin));
    $tidakSah = F::tolak(fn () => F::layanan()->catat($pesanan, F::data(['jenis' => 'penuh', 'nominal' => 1000, 'dibayar_at' => '2026-02-31']), $this->admin));

    expect($depan->field)->toBe('dibayar_at')
        ->and($depan->getMessage())->toBe('Tanggal bayar tidak boleh di masa depan.')
        ->and($tidakSah->field)->toBe('dibayar_at')
        ->and(PembayaranPesanan::query()->count())->toBe(0);
});

it('menolak tanggal bayar sebelum batas bawah (tahun 2000), apa pun bentuk masukannya, sebelum menyentuh database', function (mixed $tanggal) {
    // MySQL/MariaDB strict menolak datetime di bawah tahun 1000 dengan error SQL (500 di halaman); tanggal setua apa pun
    // sebelum usaha ini ada juga hanya merusak grafik omzet. Penolakan harus berupa PembayaranDitolak di field dibayar_at.
    $pesanan = F::pesanan();

    $e = F::tolak(fn () => F::layanan()->catat($pesanan, F::data(['jenis' => 'penuh', 'nominal' => 1000, 'dibayar_at' => $tanggal]), $this->admin));

    expect($e->field)->toBe('dibayar_at')
        ->and($e->getMessage())->toBe('Tanggal bayar tidak boleh sebelum 1 Januari 2000.')
        ->and(PembayaranPesanan::query()->count())->toBe(0);
})->with([
    'string tahun 1' => ['0001-01-01'],
    'string tahun 1899' => ['1899-12-31'],
    'string batas tepat sebelum' => ['1999-12-31'],
    'string dengan jam' => ['1999-12-31 23:59:59'],
    'objek tanggal' => [fn () => Carbon::parse('1900-01-01')],
]);

it('menerima tanggal bayar tepat pada batas bawah (1 Januari 2000)', function () {
    $pesanan = F::pesanan();

    $baris = F::layanan()->catat($pesanan, F::data(['jenis' => 'penuh', 'nominal' => 1000, 'dibayar_at' => '2000-01-01']), $this->admin);

    expect($baris->dibayar_at->format('Y-m-d'))->toBe('2000-01-01');
});

it('membaca tanggal tanpa jam sebagai tengah hari dan membatasi hari ini sampai sekarang', function () {
    $pesanan = F::pesanan('DP');
    F::layanan()->catat($pesanan, F::data(['dibayar_at' => '2026-11-20']), $this->admin);

    // hari ini jam 10:00 (sebelum 12:00): dibatasi sampai sekarang, bukan ditolak sebagai masa depan
    F::layanan()->catat($pesanan, F::data(['jenis' => 'pelunasan', 'nominal' => 100000, 'dibayar_at' => '2026-12-08']), $this->admin);

    $tanggal = PembayaranPesanan::query()->orderBy('id')->pluck('dibayar_at')->map->format('Y-m-d H:i:s')->all();
    expect($tanggal)->toBe(['2026-11-20 12:00:00', '2026-12-08 10:00:00']);
});

it('menolak pembayaran kembar yang baru saja dicatat (klik ganda atau formulir terkirim dua kali), tetapi tidak yang berbeda', function () {
    $pesanan = F::pesanan('DP');
    F::layanan()->catat($pesanan, F::data(['dibayar_at' => '2026-11-20']), $this->admin);
    $pelunasan = F::data(['jenis' => 'pelunasan', 'nominal' => 350000, 'dibayar_at' => '2026-12-05']);

    F::layanan()->catat($pesanan, $pelunasan, $this->admin);
    $kembar = F::tolak(fn () => F::layanan()->catat($pesanan, $pelunasan, $this->admin));

    // Nominal sebagian sama dengan sisa yang masih cukup: aturan sisa saja tidak menahannya, hanya penjaga kembar
    expect($kembar->field)->toBe('pembayaran')
        ->and($kembar->getMessage())->toContain('baru saja dicatat')
        ->and(F::jenis($pesanan))->toBe(['dp', 'pelunasan'])
        ->and($pesanan->fresh()->total_dibayar)->toBe(850000)
        ->and(F::log('pembayaran_dicatat'))->toHaveCount(2);

    // Beda nominal, beda tanggal, atau beda metode = pembayaran lain yang sah (cicilan)
    F::layanan()->catat($pesanan, [...$pelunasan, 'nominal' => 100000], $this->admin);
    F::layanan()->catat($pesanan, [...$pelunasan, 'dibayar_at' => '2026-12-06'], $this->admin);
    F::layanan()->catat($pesanan, [...$pelunasan, 'nominal' => 50000, 'metode' => 'edc'], $this->admin);
    F::layanan()->catat($pesanan, [...$pelunasan, 'nominal' => 50000, 'metode' => 'edc', 'dibayar_at' => '2026-12-04'], $this->admin);

    expect(F::jenis($pesanan))->toHaveCount(6);
});

it('mengizinkan pembayaran yang sama lagi setelah jendela kembar lewat, dan setelah pembayaran kembarnya di-void', function () {
    $pesanan = F::pesanan('DP');
    F::layanan()->catat($pesanan, F::data(['dibayar_at' => '2026-11-20']), $this->admin);
    $cicilan = F::data(['jenis' => 'pelunasan', 'nominal' => 100000, 'dibayar_at' => '2026-12-05']);

    $pertama = F::layanan()->catat($pesanan, $cicilan, $this->admin);
    $this->travel(PembayaranService::JENDELA_KEMBAR_DETIK + 1)->seconds();
    $kedua = F::layanan()->catat($pesanan, $cicilan, $this->admin);

    F::layanan()->batalkan($kedua, 'Salah input', $this->superAdmin);
    $ketiga = F::layanan()->catat($pesanan, $cicilan, $this->admin);

    expect($pertama->getKey())->not->toBe($kedua->getKey())
        ->and($ketiga->exists)->toBeTrue()
        ->and($pesanan->fresh()->total_dibayar)->toBe(700000);
});

it('penjaga kembar juga berlaku untuk refund, dan menghapus bukti yang terlanjur diunggah', function () {
    Storage::fake('local');
    $pesanan = F::pesanan();
    F::layanan()->catat($pesanan, F::data(['jenis' => 'penuh', 'nominal' => 1500000]), $this->admin);
    F::layanan()->catatRefund($pesanan, 100000, 'Kelebihan', $this->superAdmin);

    $e = F::tolak(fn () => F::layanan()->catat($pesanan, [
        'jenis' => 'refund', 'nominal' => 100000, 'catatan' => 'Kelebihan', 'dibayar_at' => now()->toDateTimeString(),
        'bukti_bayar' => UploadedFile::fake()->image('bukti.jpg'),
    ], $this->superAdmin));

    expect($e->getMessage())->toContain('baru saja dicatat')
        ->and($pesanan->fresh()->total_dibayar)->toBe(1400000)
        ->and(Storage::disk('local')->allFiles())->toBe([]);
});

it('mewajibkan metode dari daftar yang dikenal', function () {
    $pesanan = F::pesanan();

    $kosong = F::tolak(fn () => F::layanan()->catat($pesanan, F::data(['jenis' => 'penuh', 'nominal' => 1000, 'metode' => null]), $this->admin));
    $asing = F::tolak(fn () => F::layanan()->catat($pesanan, F::data(['jenis' => 'penuh', 'nominal' => 1000, 'metode' => 'bitcoin']), $this->admin));

    expect($kosong->field)->toBe('metode')->and($asing->field)->toBe('metode');
});

it('menolak sumber selain manual lewat catat() karena baris midtrans/migrasi hanya dibuat jalur sendiri', function () {
    $pesanan = F::pesanan();

    $e = F::tolak(fn () => F::layanan()->catat($pesanan, F::data(['jenis' => 'penuh', 'nominal' => 1000, 'sumber' => 'midtrans']), $this->admin));

    expect($e->field)->toBe('sumber')->and(PembayaranPesanan::query()->count())->toBe(0);
});

it('menolak pencatatan pada pesanan canceled, gratis, dan yang sudah dihapus', function () {
    $batal = F::pesanan('FULL', ['status' => 'canceled']);
    $gratis = PesanProgram::factory()->gratis()->create();
    $terhapus = F::pesanan();
    $terhapus->delete();

    $e1 = F::tolak(fn () => F::layanan()->catat($batal, F::data(['jenis' => 'penuh', 'nominal' => 1000]), $this->admin));
    $e2 = F::tolak(fn () => F::layanan()->catat($gratis, F::data(['jenis' => 'penuh', 'nominal' => 1000]), $this->admin));
    $e3 = F::tolak(fn () => F::layanan()->catat($terhapus, F::data(['jenis' => 'penuh', 'nominal' => 1000]), $this->admin));

    expect($e1->kode)->toBe(PembayaranDitolak::KODE_STATUS_PESANAN)
        ->and($e1->getMessage())->toContain('dibatalkan')
        ->and($e2->kode)->toBe(PembayaranDitolak::KODE_STATUS_PESANAN)
        ->and($e3->kode)->toBe(PembayaranDitolak::KODE_STATUS_PESANAN)
        ->and(PembayaranPesanan::query()->count())->toBe(0)
        ->and($batal->fresh()->status)->toBe('canceled');
});

it('menyimpan bukti bayar di disk private dan menolak berkas yang bukan JPG/PNG/PDF', function () {
    Storage::fake('local');
    $pesanan = F::pesanan();

    $baris = F::layanan()->catat($pesanan, F::data([
        'jenis' => 'penuh', 'nominal' => 1500000,
        'bukti_bayar' => UploadedFile::fake()->image('bukti.png', 100, 100),
    ]), $this->admin);

    expect($baris->bukti_bayar)->toStartWith('bukti-bayar/');
    Storage::disk('local')->assertExists($baris->bukti_bayar);

    // Berkas sungguhan (bukan fake): isi diperiksa, jadi program berekstensi .png yang isinya bukan gambar ditolak
    $berkas = tempnam(sys_get_temp_dir(), 'bukti');
    file_put_contents($berkas, "MZ\x90\x00\x03 ini bukan gambar, ini program");

    try {
        $pesanan2 = F::pesanan();
        $e = F::tolak(fn () => F::layanan()->catat($pesanan2, F::data([
            'jenis' => 'penuh', 'nominal' => 1500000,
            'bukti_bayar' => new UploadedFile($berkas, 'bukti.png', null, null, true),
        ]), $this->admin));
    } finally {
        @unlink($berkas);
    }

    expect($e->field)->toBe('bukti_bayar')
        ->and(PembayaranPesanan::query()->where('pesan_program_id', $pesanan2->id)->count())->toBe(0)
        ->and(Storage::disk('local')->allFiles('bukti-bayar'))->toHaveCount(1);
});

it('menghapus bukti bayar yang sudah terlanjur disimpan bila pencatatan ditolak', function () {
    Storage::fake('local');
    $pesanan = F::pesanan();

    F::tolak(fn () => F::layanan()->catat($pesanan, F::data([
        'jenis' => 'penuh', 'nominal' => 9999999, // melebihi sisa
        'bukti_bayar' => UploadedFile::fake()->image('bukti.jpg'),
    ]), $this->admin));

    expect(Storage::disk('local')->allFiles('bukti-bayar'))->toBe([]);
});

it('menolak path bukti yang keluar dari folder bukti-bayar', function () {
    $pesanan = F::pesanan();

    $e = F::tolak(fn () => F::layanan()->catat($pesanan, F::data([
        'jenis' => 'penuh', 'nominal' => 1000, 'bukti_bayar' => 'bukti-bayar/../../.env',
    ]), $this->admin));

    expect($e->field)->toBe('bukti_bayar');
});

// ---------------------------------------------------------------------------------------------------------------------
// batalkan() / void (test 10)
// ---------------------------------------------------------------------------------------------------------------------

it('mem-void pembayaran: baris tetap ada, total_dibayar dan status turun, log tercatat (test 10)', function () {
    $pesanan = F::pesanan('DP');
    $dp = F::layanan()->catat($pesanan, F::data(['dibayar_at' => '2026-11-20 09:00:00']), $this->admin);
    $pelunasan = F::layanan()->catat($pesanan, F::data(['jenis' => 'pelunasan', 'nominal' => 1000000, 'dibayar_at' => '2026-12-05 09:00:00']), $this->admin);
    expect($pesanan->fresh()->status)->toBe('paid_full');

    F::layanan()->batalkan($pelunasan, 'Salah input nominal', $this->superAdmin);

    $segar = $pesanan->fresh();
    $barisVoid = PembayaranPesanan::query()->findOrFail($pelunasan->id);
    expect($barisVoid->dibatalkan_at)->not->toBeNull()
        ->and($barisVoid->dibatalkan_oleh)->toBe($this->superAdmin->id)
        ->and($barisVoid->alasan_batal)->toBe('Salah input nominal')
        ->and(PembayaranPesanan::query()->where('pesan_program_id', $pesanan->id)->count())->toBe(2)
        ->and($segar->total_dibayar)->toBe(500000)
        ->and($segar->status)->toBe('paid_dp')
        ->and($segar->lunas_at)->toBeNull()
        ->and($segar->paid_at)->toBe('2026-11-20 09:00:00');

    $log = F::log('pembayaran_dibatalkan');
    expect($log)->toHaveCount(1)
        ->and($log->first()->properties['alasan'])->toBe('Salah input nominal')
        ->and($log->first()->causer_id)->toBe($this->superAdmin->id);
    expect($dp->fresh()->dibatalkan_at)->toBeNull();
});

it('void mengosongkan flag perlu_rekonsiliasi pada baris yang di-void saja, dan mencatatnya di log perubahan baris', function () {
    $pesanan = F::pesanan('DP', ['total_tagihan' => 1500000]);
    PembayaranPesanan::factory()->migrasi()->dp(500000)->create(['pesan_program_id' => $pesanan->id, 'dibayar_at' => '2026-11-05 10:00:00']);
    $pelunasan = PembayaranPesanan::factory()->perluRekonsiliasi()->pelunasan(1000000)->create(['pesan_program_id' => $pesanan->id, 'dibayar_at' => '2026-11-20 12:00:00']);
    $lain = PembayaranPesanan::factory()->perluRekonsiliasi()->pelunasan(1)->create([
        'pesan_program_id' => F::pesanan('DP', ['order_id' => 'ORD-LAIN-1', 'email' => 'lain@example.test'])->id,
        'dibayar_at' => '2026-11-21 12:00:00',
    ]);
    F::layanan()->hitungUlang($pesanan);
    expect(PembayaranPesanan::query()->menungguRekonsiliasi()->count())->toBe(2);
    Activity::query()->delete();

    F::layanan()->batalkan($pelunasan, 'Pelunasan keliru', $this->superAdmin);

    // Baris void tidak perlu direkonsiliasi lagi (tidak ada yang bisa dikonfirmasi atau dikoreksi pada baris yang sudah gugur),
    // tetapi baris milik pesanan lain tidak disentuh.
    expect($pelunasan->fresh()->perlu_rekonsiliasi)->toBeFalse()
        ->and($pelunasan->fresh()->dibatalkan_at)->not->toBeNull()
        ->and($lain->fresh()->perlu_rekonsiliasi)->toBeTrue()
        ->and(PembayaranPesanan::query()->perluRekonsiliasi()->count())->toBe(1)
        ->and(PembayaranPesanan::query()->menungguRekonsiliasi()->count())->toBe(1);

    // Perubahan flag ikut tercatat pada log perubahan baris (audit)
    $logBaris = Activity::query()
        ->where('subject_type', (new PembayaranPesanan)->getMorphClass())
        ->where('subject_id', $pelunasan->id)
        ->where('event', 'updated')
        ->get();
    expect($logBaris)->toHaveCount(1)
        ->and($logBaris->first()->properties['attributes']['perlu_rekonsiliasi'])->toBeFalse();
});

it('menolak void oleh admin biasa dengan status 403 dan tidak mengubah apa pun (test 10)', function () {
    $pesanan = F::pesanan();
    $baris = F::layanan()->catat($pesanan, F::data(['jenis' => 'penuh', 'nominal' => 1500000]), $this->admin);

    $e = F::tolak(fn () => F::layanan()->batalkan($baris, 'Coba-coba', $this->admin));

    expect($e->httpStatus)->toBe(403)
        ->and($e->kode)->toBe(PembayaranDitolak::KODE_TIDAK_BERWENANG)
        ->and($baris->fresh()->dibatalkan_at)->toBeNull()
        ->and($pesanan->fresh()->status)->toBe('paid_full');
});

it('mewajibkan alasan void dan menolak void ganda', function () {
    $pesanan = F::pesanan();
    $baris = F::layanan()->catat($pesanan, F::data(['jenis' => 'penuh', 'nominal' => 1500000]), $this->admin);

    $tanpaAlasan = F::tolak(fn () => F::layanan()->batalkan($baris, '   ', $this->superAdmin));
    expect($tanpaAlasan->kode)->toBe(PembayaranDitolak::KODE_ALASAN_WAJIB);

    F::layanan()->batalkan($baris, 'Salah catat', $this->superAdmin);
    $ganda = F::tolak(fn () => F::layanan()->batalkan($baris, 'Sekali lagi', $this->superAdmin));

    expect($ganda->kode)->toBe(PembayaranDitolak::KODE_ATURAN_JENIS);
});

it('mengembalikan pesanan ke process_dp / process_full sesuai jenis awal bila seluruh pembayaran gugur, dengan log', function (string $jenis, string $statusAwal, string $statusSesudah) {
    $pesanan = F::pesanan($jenis);
    $baris = F::layanan()->catat($pesanan, F::data(['jenis' => $jenis === 'DP' ? 'dp' : 'penuh', 'nominal' => $jenis === 'DP' ? 500000 : 1500000]), $this->admin);
    expect($pesanan->fresh()->status)->toBe($statusAwal);

    F::layanan()->batalkan($baris, 'Uang tidak pernah masuk', $this->superAdmin);

    $segar = $pesanan->fresh();
    expect($segar->status)->toBe($statusSesudah)
        ->and($segar->total_dibayar)->toBe(0)
        ->and($segar->paid_at)->toBeNull()
        ->and($segar->lunas_at)->toBeNull();

    $log = F::log('status_pesanan_diturunkan');
    expect($log)->toHaveCount(1)
        ->and($log->first()->properties['status_sebelumnya'])->toBe($statusAwal)
        ->and($log->first()->properties['status_sesudahnya'])->toBe($statusSesudah);
})->with([
    'DP' => ['DP', 'paid_dp', 'process_dp'],
    'FULL' => ['FULL', 'paid_full', 'process_full'],
]);

it('tidak menurunkan status pesanan canceled ketika pembayarannya di-void', function () {
    $pesanan = F::pesanan();
    $baris = F::layanan()->catat($pesanan, F::data(['jenis' => 'penuh', 'nominal' => 1500000]), $this->admin);
    F::layanan()->tandaiBatal($pesanan, $this->admin);

    F::layanan()->batalkan($baris, 'Salah catat', $this->superAdmin);

    expect($pesanan->fresh()->status)->toBe('canceled')
        ->and($pesanan->fresh()->total_dibayar)->toBe(0);
});

it('menolak void yang membuat total dibayar negatif (pembayaran yang sudah di-refund)', function () {
    $pesanan = F::pesanan();
    $baris = F::layanan()->catat($pesanan, F::data(['jenis' => 'penuh', 'nominal' => 1500000]), $this->admin);
    F::layanan()->catatRefund($pesanan, 1500000, 'Peserta mundur', $this->superAdmin);

    $e = F::tolak(fn () => F::layanan()->batalkan($baris, 'Salah', $this->superAdmin));

    expect($e->kode)->toBe(PembayaranDitolak::KODE_ATURAN_JENIS)
        ->and($pesanan->fresh()->total_dibayar)->toBe(0);
});

// ---------------------------------------------------------------------------------------------------------------------
// Refund (test 11)
// ---------------------------------------------------------------------------------------------------------------------

it('mencatat refund oleh super-admin: nilai bersih berkurang dan status turun (test 11)', function () {
    $pesanan = F::pesanan();
    F::layanan()->catat($pesanan, F::data(['jenis' => 'penuh', 'nominal' => 1500000]), $this->admin);

    $refund = F::layanan()->catatRefund($pesanan, 500000, 'Sebagian dikembalikan', $this->superAdmin);

    $segar = $pesanan->fresh();
    expect($refund->jenis)->toBe('refund')
        ->and($refund->nominal)->toBe(500000)
        ->and($refund->nilai_bersih)->toBe(-500000)
        ->and($refund->catatan)->toBe('Sebagian dikembalikan')
        ->and($segar->total_dibayar)->toBe(1000000)
        ->and($segar->status)->toBe('paid_dp')
        ->and($segar->lunas_at)->toBeNull();

    expect(F::log('pembayaran_refund'))->toHaveCount(1);
});

it('menolak refund oleh admin biasa dengan 403 (test 11)', function () {
    $pesanan = F::pesanan();
    F::layanan()->catat($pesanan, F::data(['jenis' => 'penuh', 'nominal' => 1500000]), $this->admin);

    $e = F::tolak(fn () => F::layanan()->catatRefund($pesanan, 100000, 'Alasan', $this->admin));
    $melaluiCatat = F::tolak(fn () => F::layanan()->catat($pesanan, F::data(['jenis' => 'refund', 'nominal' => 100000, 'catatan' => 'Alasan']), $this->admin));

    expect($e->httpStatus)->toBe(403)
        ->and($melaluiCatat->httpStatus)->toBe(403)
        ->and(PembayaranPesanan::query()->where('jenis', 'refund')->count())->toBe(0);
});

it('menolak refund lebih besar dari total dibayar dan refund tanpa alasan (test 11)', function () {
    $pesanan = F::pesanan();
    F::layanan()->catat($pesanan, F::data(['jenis' => 'penuh', 'nominal' => 1500000]), $this->admin);

    $berlebih = F::tolak(fn () => F::layanan()->catatRefund($pesanan, 1500001, 'Alasan', $this->superAdmin));
    $tanpaAlasan = F::tolak(fn () => F::layanan()->catatRefund($pesanan, 1000, '', $this->superAdmin));

    expect($berlebih->getMessage())->toBe('Nominal refund melebihi total yang sudah dibayar (Rp 1.500.000).')
        ->and($tanpaAlasan->kode)->toBe(PembayaranDitolak::KODE_ALASAN_WAJIB)
        ->and($pesanan->fresh()->total_dibayar)->toBe(1500000);
});

it('menolak refund pada pesanan tanpa pembayaran', function () {
    $pesanan = F::pesanan();

    $e = F::tolak(fn () => F::layanan()->catatRefund($pesanan, 1000, 'Alasan', $this->superAdmin));

    expect($e->field)->toBe('nominal');
});

it('mengizinkan refund pada pesanan canceled tanpa mengubah statusnya', function () {
    $pesanan = F::pesanan();
    F::layanan()->catat($pesanan, F::data(['jenis' => 'penuh', 'nominal' => 1500000]), $this->admin);
    F::layanan()->tandaiBatal($pesanan, $this->admin);

    F::layanan()->catatRefund($pesanan, 1500000, 'Pesanan dibatalkan, dana dikembalikan', $this->superAdmin);

    $segar = $pesanan->fresh();
    expect($segar->status)->toBe('canceled')->and($segar->total_dibayar)->toBe(0);
});

it('menyimpan lunas_at terakhir bila pesanan lunas, di-refund, lalu dilunasi lagi', function () {
    $pesanan = F::pesanan();
    F::layanan()->catat($pesanan, F::data(['jenis' => 'penuh', 'nominal' => 1500000, 'dibayar_at' => '2026-11-01 09:00:00']), $this->admin);
    F::layanan()->catatRefund($pesanan, 500000, 'Koreksi', $this->superAdmin, ['dibayar_at' => '2026-11-10 09:00:00']);
    F::layanan()->catat($pesanan, F::data(['jenis' => 'pelunasan', 'nominal' => 500000, 'dibayar_at' => '2026-11-20 09:00:00']), $this->admin);

    $segar = $pesanan->fresh();
    expect($segar->status)->toBe('paid_full')
        ->and($segar->lunas_at->format('Y-m-d H:i:s'))->toBe('2026-11-20 09:00:00')
        ->and($segar->paid_at)->toBe('2026-11-01 09:00:00');
});

// ---------------------------------------------------------------------------------------------------------------------
// Anggap lunas (test 13)
// ---------------------------------------------------------------------------------------------------------------------

it('menutup sisa tagihan sebagai potongan: tagihan turun, diskon naik, paid_full, lunas_at, log (test 13)', function () {
    $pesanan = F::pesanan('DP', ['discount_amount' => 0]);
    F::layanan()->catat($pesanan, F::data(['dibayar_at' => '2026-11-20 09:00:00']), $this->admin);

    F::layanan()->anggapLunas($pesanan, 'Peserta mendapat keringanan dari direktur', $this->superAdmin);

    $segar = $pesanan->fresh();
    expect($segar->total_tagihan)->toBe(500000)
        ->and((int) $segar->discount_amount)->toBe(1000000)
        ->and($segar->total_dibayar)->toBe(500000)
        ->and($segar->status)->toBe('paid_full')
        ->and($segar->lunas_at->format('Y-m-d H:i:s'))->toBe('2026-12-08 10:00:00')
        ->and($segar->paid_at)->toBe('2026-11-20 09:00:00')
        ->and($segar->sisaTagihan())->toBe(0);

    $log = F::log('pembayaran_anggap_lunas');
    expect($log)->toHaveCount(1)
        ->and($log->first()->properties['sisa_dijadikan_potongan'])->toBe(1000000)
        ->and($log->first()->properties['alasan'])->toBe('Peserta mendapat keringanan dari direktur');
});

it('menolak anggap lunas oleh admin biasa (403), tanpa alasan, tanpa pembayaran, atau tanpa sisa (test 13)', function () {
    $pesanan = F::pesanan('DP');

    $admin = F::tolak(fn () => F::layanan()->anggapLunas($pesanan, 'Alasan', $this->admin));
    expect($admin->httpStatus)->toBe(403);

    $belumBayar = F::tolak(fn () => F::layanan()->anggapLunas($pesanan, 'Alasan', $this->superAdmin));
    expect($belumBayar->kode)->toBe(PembayaranDitolak::KODE_ATURAN_JENIS);

    F::layanan()->catat($pesanan, F::data(), $this->admin);
    $tanpaAlasan = F::tolak(fn () => F::layanan()->anggapLunas($pesanan, '', $this->superAdmin));
    expect($tanpaAlasan->kode)->toBe(PembayaranDitolak::KODE_ALASAN_WAJIB);

    F::layanan()->catat($pesanan, F::data(['jenis' => 'pelunasan', 'nominal' => 1000000]), $this->admin);
    $tanpaSisa = F::tolak(fn () => F::layanan()->anggapLunas($pesanan, 'Alasan', $this->superAdmin));
    expect($tanpaSisa->kode)->toBe(PembayaranDitolak::KODE_ATURAN_JENIS)
        ->and($pesanan->fresh()->total_tagihan)->toBe(1500000);
});

// ---------------------------------------------------------------------------------------------------------------------
// Koreksi dan rekonsiliasi
// ---------------------------------------------------------------------------------------------------------------------

it('mengoreksi nominal dan tanggal, menghitung ulang, dan mencatat log (hanya super-admin)', function () {
    $pesanan = F::pesanan('DP');
    $dp = F::layanan()->catat($pesanan, F::data(['dibayar_at' => '2026-11-20 09:00:00']), $this->admin);

    $admin = F::tolak(fn () => F::layanan()->koreksi($dp, 600000, '2026-11-21', 'Alasan', $this->admin));
    expect($admin->httpStatus)->toBe(403);

    F::layanan()->koreksi($dp, 600000, '2026-11-21 08:00:00', 'Nominal di kwitansi Rp600.000', $this->superAdmin);

    $segar = $pesanan->fresh();
    expect($dp->fresh()->nominal)->toBe(600000)
        ->and($dp->fresh()->dibayar_at->format('Y-m-d H:i:s'))->toBe('2026-11-21 08:00:00')
        ->and($segar->total_dibayar)->toBe(600000)
        ->and($segar->paid_at)->toBe('2026-11-21 08:00:00');

    expect(F::log('pembayaran_dikoreksi'))->toHaveCount(1);
});

it('menjaga invarian pada koreksi: nominal positif, tidak melebihi tagihan, tanggal bukan masa depan', function () {
    $pesanan = F::pesanan('DP');
    $dp = F::layanan()->catat($pesanan, F::data(), $this->admin);

    $nol = F::tolak(fn () => F::layanan()->koreksi($dp, 0, '2026-11-21', 'Alasan', $this->superAdmin));
    $lebih = F::tolak(fn () => F::layanan()->koreksi($dp, 1500001, '2026-11-21', 'Alasan', $this->superAdmin));
    $depan = F::tolak(fn () => F::layanan()->koreksi($dp, 500000, '2026-12-25', 'Alasan', $this->superAdmin));

    expect($nol->field)->toBe('nominal')
        ->and($lebih->kode)->toBe(PembayaranDitolak::KODE_MELEBIHI_SISA)
        ->and($depan->field)->toBe('dibayar_at')
        ->and($dp->fresh()->nominal)->toBe(500000);
});

it('menolak koreksi pembayaran Midtrans dan pembayaran yang sudah di-void', function () {
    $pesanan = F::pesanan();
    $midtrans = PembayaranPesanan::factory()->midtrans('ORDER-X')->create(['pesan_program_id' => $pesanan->id, 'nominal' => 1500000]);
    $manual = F::pesanan();
    $baris = F::layanan()->catat($manual, F::data(['jenis' => 'penuh', 'nominal' => 1500000]), $this->admin);
    F::layanan()->batalkan($baris, 'Salah', $this->superAdmin);

    $e1 = F::tolak(fn () => F::layanan()->koreksi($midtrans, 1000000, '2026-11-21', 'Alasan', $this->superAdmin));
    $e2 = F::tolak(fn () => F::layanan()->koreksi($baris, 1000000, '2026-11-21', 'Alasan', $this->superAdmin));

    expect($e1->kode)->toBe(PembayaranDitolak::KODE_ATURAN_JENIS)
        ->and($e2->kode)->toBe(PembayaranDitolak::KODE_ATURAN_JENIS);
});

it('mengonfirmasi rekonsiliasi: tanda dilepas, log dicatat, dan hanya super-admin', function () {
    $pesanan = F::pesanan();
    $baris = PembayaranPesanan::factory()->perluRekonsiliasi()->create(['pesan_program_id' => $pesanan->id, 'nominal' => 1500000]);

    $admin = F::tolak(fn () => F::layanan()->konfirmasiRekonsiliasi($baris, $this->admin));
    expect($admin->httpStatus)->toBe(403);

    F::layanan()->konfirmasiRekonsiliasi($baris, $this->superAdmin);

    expect($baris->fresh()->perlu_rekonsiliasi)->toBeFalse()
        ->and(F::log('pembayaran_dikonfirmasi'))->toHaveCount(1);

    $lagi = F::tolak(fn () => F::layanan()->konfirmasiRekonsiliasi($baris, $this->superAdmin));
    expect($lagi->kode)->toBe(PembayaranDitolak::KODE_ATURAN_JENIS);
});

it('menyelesaikan rekonsiliasi sekaligus saat baris dikoreksi', function () {
    $pesanan = F::pesanan();
    $baris = PembayaranPesanan::factory()->perluRekonsiliasi()->create(['pesan_program_id' => $pesanan->id, 'nominal' => 1500000]);

    F::layanan()->koreksi($baris, 1400000, '2026-11-21 08:00:00', 'Sesuai kwitansi', $this->superAdmin);

    expect($baris->fresh()->perlu_rekonsiliasi)->toBeFalse();
});

// ---------------------------------------------------------------------------------------------------------------------
// tandaiBatal()
// ---------------------------------------------------------------------------------------------------------------------

it('menandai pesanan batal tanpa menghapus pembayaran yang sudah masuk, dengan log, dan idempoten', function () {
    $pesanan = F::pesanan();
    F::layanan()->catat($pesanan, F::data(['jenis' => 'penuh', 'nominal' => 1500000]), $this->admin);

    F::layanan()->tandaiBatal($pesanan, $this->admin);
    F::layanan()->tandaiBatal($pesanan, $this->admin);

    $segar = $pesanan->fresh();
    expect($segar->status)->toBe('canceled')
        ->and($segar->total_dibayar)->toBe(1500000)
        ->and(PembayaranPesanan::query()->count())->toBe(1);

    $log = F::log('pesanan_dibatalkan');
    expect($log)->toHaveCount(1)
        ->and($log->first()->properties['ada_pembayaran'])->toBeTrue();
});

// ---------------------------------------------------------------------------------------------------------------------
// hitungUlang()
// ---------------------------------------------------------------------------------------------------------------------

it('menghitung paid_at dari pembayaran pertama yang berlaku, bukan yang dicatat pertama', function () {
    $pesanan = F::pesanan('DP');
    // dicatat berurutan, tetapi tanggal bayar pelunasan lebih awal dari DP (input susulan)
    F::layanan()->catat($pesanan, F::data(['dibayar_at' => '2026-11-25 09:00:00']), $this->admin);
    PembayaranPesanan::factory()->pelunasan(100000)->create(['pesan_program_id' => $pesanan->id, 'dibayar_at' => '2026-11-10 09:00:00']);

    F::layanan()->hitungUlang($pesanan);

    expect($pesanan->fresh()->paid_at)->toBe('2026-11-10 09:00:00');
});

it('tidak menimpa status canceled tetapi tetap menghitung uang yang sudah masuk, tanpa log palsu pada hitung ulang berulang', function () {
    $pesanan = F::pesanan('FULL', ['status' => 'canceled']);
    PembayaranPesanan::factory()->create(['pesan_program_id' => $pesanan->id, 'nominal' => 1500000, 'dibayar_at' => '2026-12-01 09:00:00']);

    F::layanan()->hitungUlang($pesanan);
    Activity::query()->delete();
    F::layanan()->hitungUlang($pesanan);

    $segar = $pesanan->fresh();
    // status milik tombol Canceled; total_dibayar tetap menggambarkan uang yang diterima (dikembalikan lewat refund)
    expect($segar->status)->toBe('canceled')
        ->and($segar->total_dibayar)->toBe(1500000)
        ->and($segar->paid_at)->toBe('2026-12-01 09:00:00')
        ->and(Activity::query()->count())->toBe(0);
});

it('melewati pesanan gratis: status dan paid_at tidak disentuh', function () {
    $gratis = PesanProgram::factory()->gratis()->create(['paid_at' => '2026-11-01 09:00:00']);

    F::layanan()->hitungUlang($gratis);

    $segar = $gratis->fresh();
    expect($segar->status)->toBe('paid_full')
        ->and($segar->paid_at)->toBe('2026-11-01 09:00:00')
        ->and($segar->total_tagihan)->toBe(0)
        ->and($segar->total_dibayar)->toBe(0);
});

it('hitung ulang berulang tidak menulis log perubahan atau mengubah updated_at saat tidak ada perubahan', function () {
    $pesanan = F::pesanan();
    F::layanan()->catat($pesanan, F::data(['jenis' => 'penuh', 'nominal' => 1500000]), $this->admin);
    Activity::query()->delete();
    $updatedAt = $pesanan->fresh()->updated_at;

    $this->travelTo(now()->addHour());
    F::layanan()->hitungUlang($pesanan);

    expect(Activity::query()->count())->toBe(0)
        ->and($pesanan->fresh()->updated_at->equalTo($updatedAt))->toBeTrue();
});

// ---------------------------------------------------------------------------------------------------------------------
// Kuota kode promo (test 15)
// ---------------------------------------------------------------------------------------------------------------------

it('menghitung kuota kode promo tepat sekali walau pesanan lunas lewat DP lalu pelunasan (test 15)', function () {
    $promo = PromoCode::create([
        'code' => 'KUOTA', 'name' => 'Kuota', 'value' => 10, 'is_percentage' => true,
        'is_active' => true, 'max_usage' => null, 'used_count' => 0,
        'created_by' => User::factory()->create()->id,
    ]);
    $pesanan = F::pesanan('DP', ['promo_code_id' => $promo->id]);
    expect($pesanan->fresh()->code_usage_counted_at)->toBeNull();

    F::layanan()->catat($pesanan, F::data(), $this->admin);
    $setelahDp = $pesanan->fresh()->code_usage_counted_at;
    F::layanan()->catat($pesanan, F::data(['jenis' => 'pelunasan', 'nominal' => 1000000]), $this->admin);
    F::layanan()->hitungUlang($pesanan);

    expect($setelahDp)->not->toBeNull()
        ->and($pesanan->fresh()->code_usage_counted_at)->toBe($setelahDp)
        ->and($promo->fresh()->used_count)->toBe(1);
});

it('tidak menghitung kuota kode selama pesanan belum menerima pembayaran, dan tidak menghitung ulang setelah void lalu bayar lagi', function () {
    $promo = PromoCode::create([
        'code' => 'KUOTA2', 'name' => 'Kuota', 'value' => 10, 'is_percentage' => true,
        'is_active' => true, 'max_usage' => null, 'used_count' => 0,
        'created_by' => User::factory()->create()->id,
    ]);
    $pesanan = F::pesanan('FULL', ['promo_code_id' => $promo->id]);
    F::layanan()->hitungUlang($pesanan);
    expect($promo->fresh()->used_count)->toBe(0);

    $baris = F::layanan()->catat($pesanan, F::data(['jenis' => 'penuh', 'nominal' => 1500000]), $this->admin);
    F::layanan()->batalkan($baris, 'Salah', $this->superAdmin);
    F::layanan()->catat($pesanan, F::data(['jenis' => 'penuh', 'nominal' => 1500000]), $this->admin);

    expect($promo->fresh()->used_count)->toBe(1);
});

// ---------------------------------------------------------------------------------------------------------------------
// Pesanan lama yang disentuh sebelum backfill
// ---------------------------------------------------------------------------------------------------------------------

it('memigrasikan pesanan lama pada sentuhan pertama sebelum aksi dijalankan, sama seperti backfill', function () {
    $program = F::program(1500000, 500000);
    $lama = F::lama(['id_program' => $program->id, 'harga' => 1500000, 'status' => 'paid_full', 'paid_at' => '2026-10-05 10:00:00']);
    expect($lama->total_tagihan)->toBeNull();

    // tanpa migrasi pertama, refund akan ditolak ("belum ada pembayaran") dan status akan salah turun
    F::layanan()->catatRefund($lama, 200000, 'Pengembalian sebagian', $this->superAdmin);

    $segar = $lama->fresh();
    expect($segar->total_tagihan)->toBe(1500000)
        ->and($segar->total_dibayar)->toBe(1300000)
        ->and($segar->status)->toBe('paid_dp')
        ->and($segar->paid_at)->toBe('2026-10-05 10:00:00')
        ->and(F::jenis($segar))->toBe(['penuh', 'refund'])
        ->and(F::log('pembayaran_backfill'))->toHaveCount(1)
        ->and(PembayaranPesanan::query()->where('sumber', 'migrasi')->count())->toBe(1);
});

it('tidak menurunkan pesanan lunas lama menjadi belum bayar hanya karena disentuh hitung ulang sebelum backfill', function () {
    $lama = F::lama(['status' => 'paid_full', 'harga' => 1500000]);

    F::layanan()->hitungUlang($lama);

    $segar = $lama->fresh();
    expect($segar->status)->toBe('paid_full')
        ->and($segar->total_dibayar)->toBe(1500000)
        ->and($segar->lunas_at)->not->toBeNull();
});

// ---------------------------------------------------------------------------------------------------------------------
// Cache dashboard dan atomisitas
// ---------------------------------------------------------------------------------------------------------------------

it('tidak membiarkan angka dashboard basi setelah pembayaran dicatat', function () {
    $pesanan = F::pesanan();
    $sebelum = DashboardMetrics::ringkasan('bulan-ini', true);
    expect($sebelum['lunas']['jumlah'])->toBe(0);

    F::layanan()->catat($pesanan, F::data(['jenis' => 'penuh', 'nominal' => 1500000, 'dibayar_at' => now()->toDateTimeString()]), $this->admin);

    expect(DashboardMetrics::ringkasan('bulan-ini', true)['lunas']['jumlah'])->toBe(1);
});

it('membatalkan seluruh perubahan bila log atau langkah di tengah gagal (atomik)', function () {
    $pesanan = F::pesanan('DP');
    F::layanan()->catat($pesanan, F::data(), $this->admin);

    // melebihi sisa ditolak SETELAH pesanan terkunci dan diperiksa; tidak boleh ada setengah perubahan
    F::tolak(fn () => F::layanan()->catat($pesanan, F::data(['jenis' => 'pelunasan', 'nominal' => 9999999]), $this->admin));

    $segar = $pesanan->fresh();
    expect($segar->total_dibayar)->toBe(500000)
        ->and($segar->status)->toBe('paid_dp')
        ->and(PembayaranPesanan::query()->count())->toBe(1);
});

it('dapat dipanggil dari dalam transaksi pemanggil (transaksi bersarang) dan ikut dibatalkan bersamanya', function () {
    $pesanan = F::pesanan();

    try {
        DB::transaction(function () use ($pesanan) {
            PesanProgram::query()->whereKey($pesanan->id)->lockForUpdate()->first();
            F::layanan()->catat($pesanan, F::data(['jenis' => 'penuh', 'nominal' => 1500000]), $this->admin);
            throw new RuntimeException('batalkan semua');
        });
    } catch (RuntimeException) {
        // diharapkan
    }

    expect(PembayaranPesanan::query()->count())->toBe(0)
        ->and($pesanan->fresh()->status)->toBe('process_full')
        ->and($pesanan->fresh()->total_dibayar)->toBe(0);
});

it('resolve PembayaranService dari container tanpa konfigurasi tambahan', function () {
    expect(app(PembayaranService::class))->toBeInstanceOf(PembayaranService::class);
});
