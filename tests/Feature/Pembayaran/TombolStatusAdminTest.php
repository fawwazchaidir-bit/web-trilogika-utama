<?php

use App\Models\PembayaranPesanan;
use App\Models\PesanProgram;
use App\Models\PromoCode;
use App\Services\Payment\MidtransPaymentService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\PembayaranFixtures as F;

/**
 * Tombol status di halaman edit pesanan (PesanProgramController@update, spesifikasi 4.4) pada level HTTP.
 * Mencakup spesifikasi test 5, 6, 7, 12, 13, 15 dan kontrak baru: status TIDAK lagi bisa diatur bebas.
 */
beforeEach(function () {
    F::siapkanPeran();
    $this->travelTo(Carbon::parse('2026-12-08 10:00:00', config('app.timezone')));
    Activity::query()->delete();
    Storage::fake('local');

    $this->superAdmin = F::superAdmin();
    $this->admin = F::admin();

    // Halaman edit menanyakan status ke Midtrans; di tes tidak ada jaringan.
    $this->partialMock(MidtransPaymentService::class, fn ($mock) => $mock->shouldReceive('fetchStatus')->andReturn(null));
});

/** Isian pembayaran yang sah; timpa sebagian lewat $o. */
function tombolIsian(array $o = []): array
{
    return $o + ['nominal' => '500000', 'dibayar_at' => '2026-12-05', 'metode' => 'tunai'];
}

function tombolKirim($uji, $user, PesanProgram $pesanan, array $data)
{
    return $uji->actingAs($user)
        ->from(route('admin.pesan-program.edit', $pesanan))
        ->patch(route('admin.pesan-program.update', $pesanan), $data);
}

/** Pesanan DP yang sudah menerima DP Rp500.000 (sisa Rp1.000.000 dari tagihan Rp1.500.000). */
function tombolPesananDpTerbayar($uji): PesanProgram
{
    $pesanan = F::pesanan('DP');
    F::layanan()->catat($pesanan, F::data(['dibayar_at' => '2026-11-20']), $uji->admin);

    return $pesanan->fresh();
}

// ---------------------------------------------------------------------------------------------------------------------
// Paid Full pada pesanan paid_dp (spesifikasi test 5) dan pelunasan sebagian (test 6)
// ---------------------------------------------------------------------------------------------------------------------

it('Paid Full pada pesanan paid_dp: form menawarkan pelunasan sebesar sisa, bukan Paid DP', function () {
    $pesanan = tombolPesananDpTerbayar($this);

    $html = $this->actingAs($this->admin)->get(route('admin.pesan-program.edit', $pesanan))->assertOk()->getContent();

    expect($html)->toContain('value="paid_full"')
        ->and($html)->not->toContain('value="paid_dp"')
        ->and($html)->toContain('value="canceled"')
        ->and($html)->toContain('var nominalFull = 1000000;')
        ->and($html)->toContain('var jenisPaidFull = "pelunasan";')
        ->and($html)->toContain('Rp 1.000.000');
});

it('simpan Paid Full pada paid_dp: baris pelunasan, paid_full, lunas_at = tanggal pelunasan, paid_at tidak berubah', function () {
    $pesanan = tombolPesananDpTerbayar($this);
    $paidAtDp = $pesanan->paid_at;
    expect($paidAtDp)->toBe('2026-11-20 12:00:00');

    tombolKirim($this, $this->admin, $pesanan, tombolIsian([
        'status' => 'paid_full', 'nominal' => '1000000', 'dibayar_at' => '2026-12-05', 'metode' => 'transfer_langsung', 'no_kwitansi' => 'KW-77', 'catatan' => 'Lunas di kantor',
    ]))->assertRedirect(route('admin.pesan-program.index'))->assertSessionHasNoErrors();

    $segar = $pesanan->fresh();
    expect($segar->status)->toBe('paid_full')
        ->and($segar->total_dibayar)->toBe(1500000)
        ->and($segar->paid_at)->toBe($paidAtDp)
        ->and($segar->lunas_at->format('Y-m-d H:i:s'))->toBe('2026-12-05 12:00:00')
        ->and(F::jenis($segar))->toBe(['dp', 'pelunasan']);

    $baris = PembayaranPesanan::query()->where('jenis', 'pelunasan')->sole();
    expect($baris->nominal)->toBe(1000000)
        ->and($baris->sumber)->toBe('manual')
        ->and($baris->metode)->toBe('transfer_langsung')
        ->and($baris->no_kwitansi)->toBe('KW-77')
        ->and($baris->catatan)->toBe('Lunas di kantor')
        ->and($baris->dicatat_oleh)->toBe($this->admin->id);

    expect(session('success'))->toContain('Pembayaran Pelunasan Rp 1.000.000 berhasil dicatat')
        ->and(session('success'))->toContain('paid_full');
});

it('pelunasan sebagian: status tetap paid_dp dan sisa tagihan benar', function () {
    $pesanan = tombolPesananDpTerbayar($this);

    tombolKirim($this, $this->admin, $pesanan, tombolIsian(['status' => 'paid_full', 'nominal' => '400000']))
        ->assertSessionHasNoErrors();

    $segar = $pesanan->fresh();
    expect($segar->status)->toBe('paid_dp')
        ->and($segar->total_dibayar)->toBe(900000)
        ->and($segar->sisaTagihan())->toBe(600000)
        ->and($segar->lunas_at)->toBeNull()
        ->and(F::jenis($segar))->toBe(['dp', 'pelunasan']);
});

it('status akhir diturunkan dari pembayaran, bukan dari tombol: Paid Full dengan nominal sebagian pada pesanan baru tetap paid_dp', function () {
    $pesanan = F::pesanan('FULL');

    tombolKirim($this, $this->admin, $pesanan, tombolIsian(['status' => 'paid_full', 'nominal' => '600000']))
        ->assertSessionHasNoErrors();

    $segar = $pesanan->fresh();
    expect($segar->status)->toBe('paid_dp')
        ->and(F::jenis($segar))->toBe(['penuh'])
        ->and($segar->sisaTagihan())->toBe(900000);
});

// ---------------------------------------------------------------------------------------------------------------------
// Paid DP dan Paid Full pada pesanan tanpa pembayaran
// ---------------------------------------------------------------------------------------------------------------------

it('Paid DP pada pesanan DP: nominal bawaan = nominal DP pesanan, tercatat sebagai baris dp', function () {
    $pesanan = F::pesanan('DP');

    $html = $this->actingAs($this->admin)->get(route('admin.pesan-program.edit', $pesanan))->assertOk()->getContent();
    expect($html)->toContain('value="paid_dp"')->and($html)->toContain('var nominalDp = 500000;');

    tombolKirim($this, $this->admin, $pesanan, tombolIsian(['status' => 'paid_dp', 'nominal' => '500000', 'dibayar_at' => '2026-12-01']))
        ->assertRedirect(route('admin.pesan-program.index'));

    $segar = $pesanan->fresh();
    expect($segar->status)->toBe('paid_dp')
        ->and($segar->paid_at)->toBe('2026-12-01 12:00:00')
        ->and($segar->lunas_at)->toBeNull()
        ->and(F::jenis($segar))->toBe(['dp']);
});

it('Paid DP pada pesanan FULL memakai harga DP program sebagai nominal bawaan', function () {
    $pesanan = F::pesanan('FULL');

    expect($this->actingAs($this->admin)->get(route('admin.pesan-program.edit', $pesanan))->getContent())
        ->toContain('var nominalDp = 500000;')
        ->toContain('var nominalFull = 1500000;')
        ->toContain('var jenisPaidFull = "penuh";');
});

it('Paid Full pada pesanan tanpa pembayaran mencatat pembayaran penuh dan melunasi', function () {
    $pesanan = F::pesanan('FULL');

    tombolKirim($this, $this->admin, $pesanan, tombolIsian(['status' => 'paid_full', 'nominal' => '1500000']))
        ->assertRedirect(route('admin.pesan-program.index'));

    $segar = $pesanan->fresh();
    expect($segar->status)->toBe('paid_full')
        ->and(F::jenis($segar))->toBe(['penuh'])
        ->and($segar->lunas_at->format('Y-m-d'))->toBe('2026-12-05');
});

it('Paid DP ditolak untuk pesanan yang sudah punya pembayaran, dengan pesan jelas dan tanpa baris baru', function () {
    $pesanan = tombolPesananDpTerbayar($this);

    tombolKirim($this, $this->admin, $pesanan, tombolIsian(['status' => 'paid_dp']))
        ->assertRedirect(route('admin.pesan-program.edit', $pesanan))
        ->assertSessionHasErrors(['jenis']);

    expect(F::jenis($pesanan))->toBe(['dp']);
});

// ---------------------------------------------------------------------------------------------------------------------
// Nominal melebihi sisa (spesifikasi test 7) dan validasi isian
// ---------------------------------------------------------------------------------------------------------------------

it('nominal melebihi sisa ditolak dengan pesan, tidak ada baris baru, dan isian dipertahankan', function () {
    $pesanan = tombolPesananDpTerbayar($this);

    tombolKirim($this, $this->admin, $pesanan, tombolIsian(['status' => 'paid_full', 'nominal' => '1000001']))
        ->assertRedirect(route('admin.pesan-program.edit', $pesanan))
        ->assertSessionHasErrors(['nominal' => 'Nominal melebihi sisa tagihan (Rp 1.000.000).'])
        ->assertSessionHasInput('nominal', '1000001');

    $segar = $pesanan->fresh();
    expect(F::jenis($segar))->toBe(['dp'])
        ->and($segar->status)->toBe('paid_dp')
        ->and($segar->total_dibayar)->toBe(500000);

    // Pesan juga tampil di halaman edit (bukan 500)
    $this->actingAs($this->admin)->withSession(['errors' => session('errors')])
        ->get(route('admin.pesan-program.edit', $pesanan))->assertOk();
});

it('klik ganda pada Paid Full (pelunasan sebagian dikirim dua kali) hanya tercatat sekali dan pesannya tampil di halaman edit', function () {
    $pesanan = tombolPesananDpTerbayar($this);
    $isian = tombolIsian(['status' => 'paid_full', 'nominal' => '350000']);

    tombolKirim($this, $this->admin, $pesanan, $isian)->assertSessionHasNoErrors();
    tombolKirim($this, $this->admin, $pesanan->fresh(), $isian)
        ->assertRedirect(route('admin.pesan-program.edit', $pesanan))
        ->assertSessionHasErrors('pembayaran');

    expect(PembayaranPesanan::query()->count())->toBe(2)
        ->and($pesanan->fresh()->total_dibayar)->toBe(850000);

    $this->actingAs($this->admin)->withSession(['errors' => session('errors')])
        ->get(route('admin.pesan-program.edit', $pesanan))->assertOk()->assertSee('baru saja dicatat');
});

it('isian pembayaran wajib dan harus masuk akal: nominal, tanggal, metode', function (array $ubah, string $kolom) {
    $pesanan = F::pesanan('FULL');

    tombolKirim($this, $this->admin, $pesanan, array_merge(tombolIsian(['status' => 'paid_full', 'nominal' => '1500000']), $ubah))
        ->assertSessionHasErrors($kolom);

    expect(PembayaranPesanan::count())->toBe(0)
        ->and($pesanan->fresh()->status)->toBe('process_full');
})->with([
    'nominal kosong' => [['nominal' => ''], 'nominal'],
    'nominal nol' => [['nominal' => '0'], 'nominal'],
    'nominal negatif' => [['nominal' => '-5000'], 'nominal'],
    'nominal desimal' => [['nominal' => '1500000.5'], 'nominal'],
    'nominal huruf' => [['nominal' => 'lima ratus'], 'nominal'],
    'tanggal kosong' => [['dibayar_at' => ''], 'dibayar_at'],
    'tanggal masa depan' => [['dibayar_at' => '2026-12-09'], 'dibayar_at'],
    'tanggal bukan tanggal' => [['dibayar_at' => 'kemarin'], 'dibayar_at'],
    'tanggal tahun 1 (ditolak MySQL strict)' => [['dibayar_at' => '0001-01-01'], 'dibayar_at'],
    'tanggal tahun tiga digit diketik di kolom tanggal' => [['dibayar_at' => '0026-05-01'], 'dibayar_at'],
    'tanggal sebelum tahun 2000' => [['dibayar_at' => '1999-12-31'], 'dibayar_at'],
    'metode kosong' => [['metode' => ''], 'metode'],
    'metode asing' => [['metode' => 'bitcoin'], 'metode'],
    'kwitansi terlalu panjang' => [['no_kwitansi' => str_repeat('K', 101)], 'no_kwitansi'],
    'catatan terlalu panjang' => [['catatan' => str_repeat('c', 2001)], 'catatan'],
]);

it('nominal boleh diketik dengan titik ribuan atau awalan Rp', function (string $ketikan) {
    $pesanan = F::pesanan('FULL');

    tombolKirim($this, $this->admin, $pesanan, tombolIsian(['status' => 'paid_full', 'nominal' => $ketikan]))
        ->assertSessionHasNoErrors();

    expect(PembayaranPesanan::query()->sole()->nominal)->toBe(1500000);
})->with(['1.500.000', 'Rp 1.500.000', 'rp1.500.000', '1500000', ' 1500000 ']);

it('pesan validasi berbahasa Indonesia', function () {
    $pesanan = F::pesanan('FULL');

    $kirim = tombolKirim($this, $this->admin, $pesanan, ['status' => 'paid_full']);
    $kirim->assertSessionHasErrors(['nominal', 'dibayar_at', 'metode']);

    $pesan = collect(session('errors')->all())->implode(' | ');
    expect($pesan)->toContain('Nominal wajib diisi.')
        ->and($pesan)->toContain('Tanggal bayar wajib diisi.')
        ->and($pesan)->toContain('Metode pembayaran wajib dipilih.');
});

// ---------------------------------------------------------------------------------------------------------------------
// Kontrak baru: status mentah dari klien ditolak/diabaikan
// ---------------------------------------------------------------------------------------------------------------------

it('status mentah dari klien ditolak dan pesanan tidak berubah sama sekali', function (mixed $status) {
    $pesanan = tombolPesananDpTerbayar($this);
    $sebelum = $pesanan->fresh()->only(['status', 'paid_at', 'lunas_at', 'total_dibayar', 'total_tagihan', 'harga']);

    tombolKirim($this, $this->superAdmin, $pesanan, tombolIsian(['status' => $status, 'nominal' => '1000000']))
        ->assertRedirect(route('admin.pesan-program.edit', $pesanan))
        ->assertSessionHasErrors('status');

    expect($pesanan->fresh()->only(['status', 'paid_at', 'lunas_at', 'total_dibayar', 'total_tagihan', 'harga']))->toBe($sebelum)
        ->and(F::jenis($pesanan))->toBe(['dp']);
})->with([
    'process_dp' => ['process_dp'],
    'process_full' => ['process_full'],
    'dp lama' => ['dp'],
    'full lama' => ['full'],
    'settlement' => ['settlement'],
    'huruf besar' => ['PAID_FULL'],
    'kosong' => [''],
    'array' => [['paid_full']],
]);

it('kolom ringkasan yang dikirim klien diabaikan: total_dibayar, total_tagihan, paid_at, lunas_at, harga, discount_amount, status turunan', function () {
    $pesanan = F::pesanan('FULL');

    tombolKirim($this, $this->superAdmin, $pesanan, tombolIsian([
        'status' => 'paid_full', 'nominal' => '600000',
        'total_dibayar' => '99999999', 'total_tagihan' => '1', 'paid_at' => '2020-01-01 00:00:00', 'lunas_at' => '2020-01-01 00:00:00',
        'harga' => '1', 'discount_amount' => '1400000', 'payment_type' => 'free', 'admin_fee' => '0', 'sumber' => 'midtrans', 'midtrans_order_id' => 'palsu-1',
    ]))->assertSessionHasNoErrors();

    $segar = $pesanan->fresh();
    expect($segar->status)->toBe('paid_dp')
        ->and($segar->total_dibayar)->toBe(600000)
        ->and($segar->total_tagihan)->toBe(1500000)
        ->and($segar->paid_at)->toBe('2026-12-05 12:00:00')
        ->and($segar->lunas_at)->toBeNull()
        ->and((int) $segar->harga)->toBe(1500000)
        ->and((float) $segar->discount_amount)->toBe(0.0)
        ->and($segar->payment_type)->toBeNull();

    $baris = PembayaranPesanan::query()->sole();
    expect($baris->sumber)->toBe('manual')->and($baris->midtrans_order_id)->toBeNull();
});

it('tombol yang tidak dikenal atau tanpa pilihan ditolak', function () {
    $pesanan = F::pesanan('FULL');

    tombolKirim($this, $this->admin, $pesanan, [])->assertSessionHasErrors('status');
    expect(session('errors')->first('status'))->toBe('Pilih salah satu: Paid DP, Paid Full, atau Canceled.');

    tombolKirim($this, $this->admin, $pesanan, ['status' => 'process_full'])->assertSessionHasErrors('status');
    expect(session('errors')->first('status'))->toContain('Status pesanan tidak bisa diatur bebas');
});

// ---------------------------------------------------------------------------------------------------------------------
// Canceled (spesifikasi test 12)
// ---------------------------------------------------------------------------------------------------------------------

it('Canceled pada pesanan yang sudah bayar: status canceled, pembayaran tetap ada, peringatan refund tampil', function () {
    $pesanan = tombolPesananDpTerbayar($this);

    tombolKirim($this, $this->admin, $pesanan, ['status' => 'canceled'])
        ->assertRedirect(route('admin.pesan-program.index'))
        ->assertSessionHas('success', 'Program berhasil diperbarui')
        ->assertSessionHas('peringatan', 'Pesanan ini sudah menerima Rp 500.000. Bila uang dikembalikan, super-admin mencatat refund.');

    $segar = $pesanan->fresh();
    expect($segar->status)->toBe('canceled')
        ->and($segar->total_dibayar)->toBe(500000)
        ->and(F::jenis($segar))->toBe(['dp'])
        ->and(PembayaranPesanan::query()->where('pesan_program_id', $pesanan->id)->berlaku()->count())->toBe(1);

    // Peringatan tetap terlihat di halaman daftar sebagai kotak yang tidak hilang sendiri
    $this->actingAs($this->admin)->withSession(['peringatan' => session('peringatan')])
        ->get(route('admin.pesan-program.index'))
        ->assertOk()
        ->assertSee('Pesanan ini sudah menerima Rp 500.000. Bila uang dikembalikan, super-admin mencatat refund.')
        ->assertSee('data-peringatan-pembayaran', false);
});

it('halaman edit pesanan yang sudah bayar menampilkan peringatan batal; pesanan tanpa uang tidak', function () {
    $dibayar = tombolPesananDpTerbayar($this);
    $kosong = F::pesanan('FULL');

    $this->actingAs($this->admin)->get(route('admin.pesan-program.edit', $dibayar))
        ->assertOk()
        ->assertSee('data-peringatan-batal', false)
        ->assertSee('Pesanan ini sudah menerima Rp 500.000. Bila uang dikembalikan, super-admin mencatat refund.');

    $this->actingAs($this->admin)->get(route('admin.pesan-program.edit', $kosong))
        ->assertOk()
        ->assertDontSee('data-peringatan-batal', false);
});

it('Canceled pada pesanan tanpa uang tidak menampilkan peringatan', function () {
    $pesanan = F::pesanan('FULL');

    tombolKirim($this, $this->admin, $pesanan, ['status' => 'canceled'])
        ->assertRedirect(route('admin.pesan-program.index'))
        ->assertSessionHas('success', 'Program berhasil diperbarui')
        ->assertSessionMissing('peringatan');

    expect($pesanan->fresh()->status)->toBe('canceled');
});

it('pesanan canceled tidak bisa dicatat pembayaran baru lewat tombol (dan tombol Paid tidak ditawarkan)', function () {
    $pesanan = F::pesanan('FULL', ['status' => 'canceled']);

    $html = $this->actingAs($this->admin)->get(route('admin.pesan-program.edit', $pesanan))->assertOk()->getContent();
    expect($html)->not->toContain('value="paid_full"')->and($html)->not->toContain('value="paid_dp"')->and($html)->not->toContain('value="canceled"');

    tombolKirim($this, $this->admin, $pesanan, tombolIsian(['status' => 'paid_full', 'nominal' => '1500000']))
        ->assertSessionHasErrors('pesanan');

    expect(PembayaranPesanan::count())->toBe(0)->and($pesanan->fresh()->status)->toBe('canceled');
});

// ---------------------------------------------------------------------------------------------------------------------
// Anggap lunas (spesifikasi test 13)
// ---------------------------------------------------------------------------------------------------------------------

it('super-admin: Paid Full + anggap lunas mencatat pembayaran lalu menutup sisa sebagai potongan', function () {
    $pesanan = tombolPesananDpTerbayar($this);

    tombolKirim($this, $this->superAdmin, $pesanan, tombolIsian([
        'status' => 'paid_full', 'nominal' => '400000', 'anggap_lunas' => '1', 'alasan_anggap_lunas' => 'Diskon kesepakatan dengan peserta',
    ]))->assertRedirect(route('admin.pesan-program.index'))->assertSessionHasNoErrors();

    $segar = $pesanan->fresh();
    expect($segar->status)->toBe('paid_full')
        ->and($segar->total_tagihan)->toBe(900000)
        ->and($segar->total_dibayar)->toBe(900000)
        ->and((float) $segar->discount_amount)->toBe(600000.0)
        ->and($segar->lunas_at)->not->toBeNull()
        ->and(F::jenis($segar))->toBe(['dp', 'pelunasan']);

    $log = F::log('pembayaran_anggap_lunas')->sole();
    expect($log->causer_id)->toBe($this->superAdmin->id)
        ->and($log->properties['alasan'])->toBe('Diskon kesepakatan dengan peserta')
        ->and($log->properties['sisa_dijadikan_potongan'])->toBe(600000);

    expect(session('success'))->toContain('Sisa tagihan dijadikan potongan');
});

it('super-admin: anggap lunas tanpa nominal baru hanya menutup sisa', function () {
    $pesanan = tombolPesananDpTerbayar($this);

    tombolKirim($this, $this->superAdmin, $pesanan, [
        'status' => 'paid_full', 'anggap_lunas' => '1', 'alasan_anggap_lunas' => 'Sisa dihapuskan',
    ])->assertSessionHasNoErrors();

    $segar = $pesanan->fresh();
    expect($segar->status)->toBe('paid_full')
        ->and($segar->total_tagihan)->toBe(500000)
        ->and(F::jenis($segar))->toBe(['dp']);
});

it('admin biasa yang mengirim anggap lunas mendapat 403 dan tidak ada yang tercatat', function () {
    $pesanan = tombolPesananDpTerbayar($this);

    tombolKirim($this, $this->admin, $pesanan, tombolIsian([
        'status' => 'paid_full', 'nominal' => '400000', 'anggap_lunas' => '1', 'alasan_anggap_lunas' => 'Coba-coba',
    ]))->assertForbidden();

    $segar = $pesanan->fresh();
    expect($segar->status)->toBe('paid_dp')
        ->and($segar->total_tagihan)->toBe(1500000)
        ->and((float) $segar->discount_amount)->toBe(0.0)
        ->and(F::jenis($segar))->toBe(['dp'])
        ->and(F::log('pembayaran_anggap_lunas'))->toHaveCount(0);
});

it('anggap lunas wajib beralasan, dan hanya bersama Paid Full', function () {
    $pesanan = tombolPesananDpTerbayar($this);

    tombolKirim($this, $this->superAdmin, $pesanan, tombolIsian(['status' => 'paid_full', 'nominal' => '400000', 'anggap_lunas' => '1']))
        ->assertSessionHasErrors('alasan_anggap_lunas');
    expect(session('errors')->first('alasan_anggap_lunas'))->toBe('Alasan menganggap lunas wajib diisi.');

    tombolKirim($this, $this->superAdmin, F::pesanan('DP'), tombolIsian(['status' => 'paid_dp', 'anggap_lunas' => '1', 'alasan_anggap_lunas' => 'x']))
        ->assertSessionHasErrors('anggap_lunas');

    expect(F::jenis($pesanan))->toBe(['dp'])->and($pesanan->fresh()->status)->toBe('paid_dp');
});

it('anggap lunas yang ditolak service membatalkan juga pembayaran di langkah pertama dan menghapus bukti yang terlanjur tersimpan', function () {
    // Pesanan baru Rp1.500.000, dibayar penuh Rp1.500.000 pada langkah pertama; langkah kedua (tutup sisa) ditolak karena
    // tidak ada sisa. Hasil akhir harus seolah tidak terjadi apa-apa.
    $pesanan = F::pesanan('FULL');

    tombolKirim($this, $this->superAdmin, $pesanan, tombolIsian([
        'status' => 'paid_full', 'nominal' => '1500000', 'anggap_lunas' => '1', 'alasan_anggap_lunas' => 'Sisa dihapus',
        'bukti_bayar' => UploadedFile::fake()->image('bukti.png', 40, 40),
    ]))->assertSessionHasErrors();

    expect(PembayaranPesanan::count())->toBe(0)
        ->and($pesanan->fresh()->status)->toBe('process_full')
        ->and($pesanan->fresh()->total_dibayar)->toBe(0)
        ->and(Storage::disk('local')->allFiles())->toBe([]);
});

it('opsi anggap lunas hanya tampil untuk super-admin dan hanya bila ada sisa setelah pembayaran', function () {
    $pesanan = tombolPesananDpTerbayar($this);
    $baru = F::pesanan('FULL');

    $this->actingAs($this->superAdmin)->get(route('admin.pesan-program.edit', $pesanan))
        ->assertOk()->assertSee('Anggap lunas (sisa', false)->assertSee('name="alasan_anggap_lunas"', false);

    $this->actingAs($this->admin)->get(route('admin.pesan-program.edit', $pesanan))
        ->assertOk()->assertDontSee('Anggap lunas (sisa', false)->assertDontSee('alasan_anggap_lunas', false);

    // Belum ada pembayaran: tidak ada yang bisa "dianggap lunas"
    $this->actingAs($this->superAdmin)->get(route('admin.pesan-program.edit', $baru))
        ->assertOk()->assertDontSee('Anggap lunas (sisa', false);
});

// ---------------------------------------------------------------------------------------------------------------------
// Kuota kode promo tetap sekali (spesifikasi test 15) dan Enrollment/regresi lain
// ---------------------------------------------------------------------------------------------------------------------

it('kuota kode promo dihitung sekali walau admin mencatat DP, pelunasan, lalu membatalkan', function () {
    $promo = PromoCode::create([
        'code' => 'HEMAT50', 'name' => 'Hemat', 'value' => 50000, 'is_percentage' => false,
        'is_active' => true, 'max_usage' => null, 'used_count' => 0, 'created_by' => $this->admin->id,
    ]);
    $pesanan = F::pesanan('FULL', ['promo_code_id' => $promo->id]);

    tombolKirim($this, $this->admin, $pesanan, tombolIsian(['status' => 'paid_dp', 'nominal' => '500000']))->assertSessionHasNoErrors();
    expect($promo->fresh()->used_count)->toBe(1);

    tombolKirim($this, $this->admin, $pesanan, tombolIsian(['status' => 'paid_full', 'nominal' => '1000000']))->assertSessionHasNoErrors();
    expect($pesanan->fresh()->status)->toBe('paid_full')->and($promo->fresh()->used_count)->toBe(1);

    tombolKirim($this, $this->admin, $pesanan, ['status' => 'canceled'])->assertSessionHasNoErrors();
    expect($promo->fresh()->used_count)->toBe(1)->and($pesanan->fresh()->code_usage_counted_at)->not->toBeNull();
});

// ---------------------------------------------------------------------------------------------------------------------
// Otorisasi
// ---------------------------------------------------------------------------------------------------------------------

it('matriks otorisasi tombol status: tamu ke login, alumni dan guest 403, admin dan super-admin boleh', function () {
    $pesanan = F::pesanan('FULL');
    $alumni = F::superAdmin();
    $alumni->syncRoles(['alumni']);
    $guest = F::superAdmin();
    $guest->syncRoles(['guest']);

    $this->patch(route('admin.pesan-program.update', $pesanan), tombolIsian(['status' => 'paid_full']))->assertRedirect(route('login'));
    $this->actingAs($alumni)->patch(route('admin.pesan-program.update', $pesanan), tombolIsian(['status' => 'paid_full']))->assertForbidden();
    $this->actingAs($guest)->patch(route('admin.pesan-program.update', $pesanan), tombolIsian(['status' => 'paid_full']))->assertForbidden();

    $this->actingAs($alumni)->get(route('admin.pesan-program.edit', $pesanan))->assertForbidden();

    expect(PembayaranPesanan::count())->toBe(0);

    tombolKirim($this, $this->admin, $pesanan, tombolIsian(['status' => 'paid_dp', 'nominal' => '500000']))->assertSessionHasNoErrors();
    expect(PembayaranPesanan::count())->toBe(1);
});

it('pesanan lama yang belum di-backfill: halaman edit tampil tanpa error dan pencatatan memigrasikannya lebih dulu', function () {
    // paid_dp lama: DP Rp500.000 dari program Rp1.500.000, total_tagihan NULL, total_dibayar 0 palsu
    $lama = F::lama(['status' => 'paid_dp', 'harga' => 500000, 'paid_at' => '2026-10-05 10:00:00']);
    expect($lama->total_tagihan)->toBeNull();

    $this->actingAs($this->admin)->get(route('admin.pesan-program.edit', $lama))
        ->assertOk()
        ->assertSee('data-belum-dimigrasi', false)
        ->assertSee('var nominalFull = 1000000;', false)
        ->assertSee('var jenisPaidFull = "pelunasan";', false);

    tombolKirim($this, $this->admin, $lama, tombolIsian(['status' => 'paid_full', 'nominal' => '1000000']))->assertSessionHasNoErrors();

    $segar = $lama->fresh();
    expect($segar->status)->toBe('paid_full')
        ->and($segar->total_tagihan)->toBe(1500000)
        ->and($segar->total_dibayar)->toBe(1500000)
        ->and(F::jenis($segar))->toBe(['dp', 'pelunasan']);
});

// ---------------------------------------------------------------------------------------------------------------------
// Penolakan bisnis harus TERLIHAT admin, bukan hanya ada di sesi (kunci error tanpa isian sendiri di form)
// ---------------------------------------------------------------------------------------------------------------------

it('penolakan aturan jenis dari service tampil di halaman edit setelah redirect, bukan hanya di sesi', function () {
    $pesanan = tombolPesananDpTerbayar($this);

    // Paid DP pada pesanan yang sudah menerima DP (permintaan manual / formulir basi): pesan ada di kunci "jenis",
    // yang tidak punya kolom isian di halaman edit.
    $this->actingAs($this->admin)
        ->followingRedirects()
        ->from(route('admin.pesan-program.edit', $pesanan))
        ->patch(route('admin.pesan-program.update', $pesanan), tombolIsian(['status' => 'paid_dp']))
        ->assertOk()
        ->assertSee('DP hanya bisa dicatat bila belum ada pembayaran lain yang berlaku.', false)
        ->assertSee('data-error-pembayaran="jenis"', false);
});

it('anggap lunas tanpa pembayaran apa pun: penolakan service tampil di halaman edit dan tidak ada yang tercatat', function () {
    $pesanan = F::pesanan('FULL');

    $this->actingAs($this->superAdmin)
        ->followingRedirects()
        ->from(route('admin.pesan-program.edit', $pesanan))
        ->patch(route('admin.pesan-program.update', $pesanan), [
            'status' => 'paid_full', 'anggap_lunas' => '1', 'alasan_anggap_lunas' => 'Diskon kesepakatan',
        ])
        ->assertOk()
        ->assertSee('Belum ada pembayaran yang diterima.', false)
        ->assertSee('data-error-pembayaran="pesanan"', false);

    expect(PembayaranPesanan::count())->toBe(0)
        ->and($pesanan->fresh()->status)->toBe('process_full');
});
