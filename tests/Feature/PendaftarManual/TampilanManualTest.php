<?php

use App\Models\PesanProgram;
use App\Services\Payment\MidtransPaymentService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ManualFixtures as M;
use Tests\Support\PembayaranFixtures as F;

/**
 * Tampilan pendaftar manual di panel admin: tombol "Tambah Pendaftar Manual" di halaman Pendaftaran PBK dan Webinar,
 * filter sumber, badge "Manual" di DataTable, halaman detail (metode, no. kwitansi, bukti, penginput, catatan; tanpa
 * informasi Midtrans), dan label halaman edit. Aturan bisnis dan kolom ekspor diuji di berkas lain.
 */
beforeEach(function () {
    F::siapkanPeran();
    $this->travelTo(Carbon::parse('2026-12-14 10:00:00', config('app.timezone')));
    Cache::flush();
    Storage::fake('local');

    $this->admin = F::admin();
    $this->superAdmin = F::superAdmin();
    $this->program = M::program();
    $this->jadwal = M::jadwal($this->program);

    // Halaman detail pesanan online menyinkronkan ke Midtrans; di tes jangan sampai menyentuh jaringan.
    $this->partialMock(MidtransPaymentService::class, fn ($mock) => $mock->shouldReceive('fetchStatus')->andReturn(null)->shouldReceive('sync')->andReturn('pending'));
});

function tampilanManualBuat($uji, array $o = []): PesanProgram
{
    return M::pesananManual($uji->admin, $o + ['email' => 'tampil.'.uniqid().'@domain-tidak-ada-xyz.test'], $uji->program, $uji->jadwal);
}

/** Baris DataTable (kolom status dan kawan-kawan) per nama peserta, lewat permintaan ajax yang sama dengan halaman. */
function tampilanBarisDt($uji, array $filter = []): array
{
    app()->forgetInstance('datatables.request');
    app()->forgetInstance('datatables');

    $kolom = ['DT_RowIndex', 'nama', 'created_at', 'program.title', 'status', 'pembayaran', 'action'];
    $param = array_merge([
        'draw' => 1, 'start' => 0, 'length' => 100,
        'search' => ['value' => '', 'regex' => 'false'],
        'columns' => array_map(fn ($k) => [
            'data' => $k, 'name' => '',
            'searchable' => in_array($k, ['DT_RowIndex', 'pembayaran', 'action'], true) ? 'false' : 'true',
            'orderable' => in_array($k, ['DT_RowIndex', 'pembayaran', 'action'], true) ? 'false' : 'true',
            'search' => ['value' => '', 'regex' => 'false'],
        ], $kolom),
        'order' => [['column' => 2, 'dir' => 'desc']],
    ], $filter);

    $respons = $uji->actingAs($uji->admin)
        ->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'])
        ->get(route('admin.pesan-program.index').'?'.http_build_query($param))
        ->assertOk();

    return collect($respons->json('data'))->keyBy('nama')->all();
}

// ---------------------------------------------------------------------------------------------------------------------
// Tombol dan filter di halaman daftar
// ---------------------------------------------------------------------------------------------------------------------

it('tombol Tambah Pendaftar Manual hadir untuk admin dan super-admin di halaman PBK dan Webinar', function (string $peran) {
    $pengguna = $peran === 'super-admin' ? $this->superAdmin : $this->admin;

    $pbk = $this->actingAs($pengguna)->get(route('admin.pesan-program.index'))->assertOk()
        ->assertSee('Tambah Pendaftar Manual')
        ->assertSee('Export Excel')
        ->assertSee('href="'.route('admin.pesan-program.create').'"', false)
        ->getContent();

    $webinar = $this->actingAs($pengguna)->get(route('admin.pesan-webinar.index'))->assertOk()
        ->assertSee('Tambah Pendaftar Manual')
        ->assertSee('Export Excel')
        ->assertSee('href="'.route('admin.pesan-program.create', ['jenis' => 'webinar']).'"', false)
        ->getContent();

    // Tombol PBK tidak membawa ?jenis=webinar; tombol Webinar membawanya
    expect($pbk)->not->toContain('jenis=webinar')
        ->and($webinar)->toContain('jenis=webinar');
})->with(['admin', 'super-admin']);

it('tombol Tambah Pendaftar Manual membuka form create (juga ?jenis=webinar) untuk admin dan super-admin', function (string $peran) {
    $pengguna = $peran === 'super-admin' ? $this->superAdmin : $this->admin;

    $this->actingAs($pengguna)->get(route('admin.pesan-program.create'))->assertOk()->assertSee('Tambah Pendaftar Manual');
    $this->actingAs($pengguna)->get(route('admin.pesan-program.create', ['jenis' => 'webinar']))->assertOk()->assertSee('Tambah Pendaftar Manual (Webinar)');
})->with(['admin', 'super-admin']);

it('halaman daftar memuat filter sumber (Semua, Online, Manual) di PBK dan Webinar', function () {
    foreach ([route('admin.pesan-program.index'), route('admin.pesan-webinar.index')] as $url) {
        $html = $this->actingAs($this->admin)->get($url)->assertOk()->getContent();

        expect($html)->toContain('id="filter-sumber"')
            ->and($html)->toContain('Semua Sumber')
            ->and($html)->toContain('Online (Midtrans)')
            ->and($html)->toContain('<option value="online"')
            ->and($html)->toContain('<option value="manual"')
            ->and($html)->toContain('id="filter-belum-bayar"')
            ->and($html)->not->toContain('<option value="manual" selected');
    }
});

it('tautan kartu dasbor (?sumber=manual&belum_bayar=1) memilih filter sumber dan Belum bayar di halaman daftar', function () {
    foreach ([route('admin.pesan-program.index'), route('admin.pesan-webinar.index')] as $url) {
        $html = $this->actingAs($this->admin)->get($url.'?sumber=manual&belum_bayar=1')->assertOk()->getContent();

        expect($html)->toMatch('/<option value="manual"\s+selected>/')
            ->and($html)->toMatch('/id="filter-belum-bayar" value="1"\s+checked>/');
    }
});

it('filter sumber dikirim ke DataTable dari kontrolnya (bukan nilai tetap dari URL)', function () {
    $html = $this->actingAs($this->admin)->get(route('admin.pesan-program.index'))->assertOk()->getContent();

    expect($html)->toContain("d.sumber = $('#filter-sumber').val();")
        ->and($html)->toContain("d.belum_bayar = $('#filter-belum-bayar').is(':checked') ? 1 : '';")
        ->and($html)->toContain('#filter-sumber, #filter-belum-bayar');
});

// ---------------------------------------------------------------------------------------------------------------------
// Badge Manual di DataTable
// ---------------------------------------------------------------------------------------------------------------------

it('kolom status DataTable memberi badge Manual untuk pesanan manual saja, apa pun statusnya', function () {
    tampilanManualBuat($this, ['nama' => 'Manual Lunas']);
    tampilanManualBuat($this, ['nama' => 'Manual Belum', 'status_bayar' => 'belum', 'metode_bayar_manual' => null, 'tanggal_bayar' => null]);
    $batal = tampilanManualBuat($this, ['nama' => 'Manual Batal']);
    $batal->forceFill(['status' => 'canceled'])->saveQuietly();
    F::pesanan('FULL', ['payment_type' => 'qris', 'status' => 'paid_full', 'nama' => 'Online Lunas', 'id_program' => $this->program->id]);
    F::pesanan('FULL', ['payment_type' => null, 'nama' => 'Online Menunggu', 'id_program' => $this->program->id]);

    $baris = tampilanBarisDt($this);

    foreach (['Manual Lunas', 'Manual Belum', 'Manual Batal'] as $nama) {
        expect($baris[$nama]['status'])->toContain('>Manual</span>')->and($baris[$nama]['status'])->toContain('badge bg-light-primary');
    }
    foreach (['Online Lunas', 'Online Menunggu'] as $nama) {
        expect($baris[$nama]['status'])->not->toContain('Manual');
    }

    // Badge status yang lama tetap ada di samping badge Manual
    expect($baris['Manual Lunas']['status'])->toContain('paid full')
        ->and($baris['Manual Batal']['status'])->toContain('canceled')
        ->and($baris['Online Lunas']['status'])->toContain('paid full');
});

it('filter sumber di DataTable: manual, online, dan nilai asing', function () {
    tampilanManualBuat($this, ['nama' => 'Manual Satu']);
    F::pesanan('FULL', ['payment_type' => 'qris', 'status' => 'paid_full', 'nama' => 'Online Satu', 'id_program' => $this->program->id]);

    expect(array_keys(tampilanBarisDt($this, ['sumber' => 'manual'])))->toBe(['Manual Satu'])
        ->and(array_keys(tampilanBarisDt($this, ['sumber' => 'online'])))->toBe(['Online Satu'])
        ->and(tampilanBarisDt($this, ['sumber' => '']))->toHaveCount(2)
        ->and(tampilanBarisDt($this, ['sumber' => 'sembarang']))->toHaveCount(2);
});

// ---------------------------------------------------------------------------------------------------------------------
// Halaman detail dan edit
// ---------------------------------------------------------------------------------------------------------------------

it('detail pesanan manual memuat metode, no. kwitansi, catatan, penginput, dan tautan unduh bukti; tanpa informasi Midtrans', function () {
    $png = tempnam(sys_get_temp_dir(), 'bm');
    file_put_contents($png, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));

    try {
        $pesanan = tampilanManualBuat($this, [
            'nama' => 'Peserta Detail', 'metode_bayar_manual' => 'edc', 'no_kwitansi' => 'KW-DETAIL-77',
            'catatan_admin' => 'Bayar di lokasi Bandung, diterima Sdr. X',
            'bukti_bayar' => new UploadedFile($png, 'bukti.png', 'image/png', null, true),
        ]);
    } finally {
        @unlink($png);
    }

    $baris = $pesanan->pembayaran()->sole();
    $html = $this->actingAs($this->superAdmin)->get(route('admin.pesan-program.show', $pesanan))->assertOk()
        ->assertSee('Metode bayar manual')
        ->assertSee('EDC')
        ->assertSee('No. kwitansi')
        ->assertSee('KW-DETAIL-77')
        ->assertSee('Catatan admin')
        ->assertSee('Bayar di lokasi Bandung, diterima Sdr. X')
        ->assertSee('Diinput oleh')
        ->assertSee($this->admin->name)
        ->assertSee('Unduh bukti')
        ->assertSee('data-sumber-manual', false)
        ->assertDontSee('Midtrans Status')
        ->getContent();

    $tautan = route('admin.pesan-program.pembayaran.bukti', [$pesanan, $baris]);
    expect($html)->toContain('href="'.$tautan.'"');

    // Tautan itu berfungsi untuk pesanan manual (admin dan super-admin) dan menyajikan berkas dari disk privat
    $this->actingAs($this->admin)->get($tautan)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
    $this->actingAs($this->superAdmin)->get($tautan)->assertOk();
});

it('detail pesanan manual belum bayar: belum ada pembayaran dicatat, tanpa tautan bukti', function () {
    $pesanan = tampilanManualBuat($this, ['status_bayar' => 'belum', 'metode_bayar_manual' => null, 'tanggal_bayar' => null, 'catatan_admin' => 'Janji bayar Jumat']);

    $this->actingAs($this->admin)->get(route('admin.pesan-program.show', $pesanan))->assertOk()
        ->assertSee('Belum ada pembayaran yang dicatat')
        ->assertSee('Janji bayar Jumat')
        ->assertDontSee('Unduh bukti')
        ->assertDontSee('Midtrans Status');
});

it('detail pesanan manual: isian pengguna di-escape (catatan, kwitansi, nama penginput)', function () {
    $pesanan = tampilanManualBuat($this, ['no_kwitansi' => '<b>KW</b>', 'catatan_admin' => "<script>alert('x')</script>\nbaris dua"]);

    $html = $this->actingAs($this->admin)->get(route('admin.pesan-program.show', $pesanan))->assertOk()->getContent();

    expect($html)->not->toContain("<script>alert('x')</script>")
        ->and($html)->not->toContain('<b>KW</b>')
        ->and($html)->toContain('&lt;b&gt;KW&lt;/b&gt;')
        ->and($html)->toContain('&lt;script&gt;alert(')
        // baris baru pada catatan dipertahankan lewat CSS (white-space: pre-line), bukan HTML mentah
        ->and($html)->toContain('white-space: pre-line')
        ->and($html)->toMatch('/&lt;\/script&gt;\s*baris dua/');
});

it('detail pendaftaran gratis (Rp 0) yang diinput admin tetap menampilkan penginput dan catatannya, tetap bertipe free', function () {
    $gratis = M::pesananManual($this->superAdmin, [
        'email' => 'gratis.tampil@domain-tidak-ada-xyz.test', 'harga_khusus' => 0, 'alasan_harga_khusus' => 'Beasiswa', 'catatan_admin' => 'Peserta beasiswa',
    ], $this->program, $this->jadwal);

    expect($gratis->payment_type)->toBe(MidtransPaymentService::PAYMENT_TYPE_FREE)->and($gratis->dibuat_oleh)->toBe($this->superAdmin->id);

    $this->actingAs($this->admin)->get(route('admin.pesan-program.show', $gratis))->assertOk()
        ->assertSee('Diinput oleh')
        ->assertSee($this->superAdmin->name)
        ->assertSee('Peserta beasiswa')
        ->assertSee('Beasiswa');
});

it('detail pesanan online tetap menampilkan Midtrans Status dan tanpa baris metode bayar manual', function () {
    $online = F::pesanan('FULL', ['payment_type' => 'qris', 'status' => 'paid_full', 'midtrans_status' => 'settlement', 'id_program' => $this->program->id]);

    $this->actingAs($this->admin)->get(route('admin.pesan-program.show', $online))->assertOk()
        ->assertSee('Midtrans Status')
        ->assertDontSee('Metode bayar manual')
        ->assertDontSee('Diinput oleh')
        ->assertDontSee('data-sumber-manual', false);
});

it('halaman edit pesanan manual berlabel Manual (tanpa Midtrans) dan tidak menulis "Midtrans Status"', function () {
    $pesanan = tampilanManualBuat($this);

    $this->actingAs($this->admin)->get(route('admin.pesan-program.edit', $pesanan))->assertOk()
        ->assertSee('Manual (tanpa Midtrans)')
        ->assertSee('data-sumber-manual', false)
        ->assertDontSee('Midtrans Status');
});

it('halaman edit pesanan online tetap menampilkan Midtrans Status', function () {
    $online = F::pesanan('FULL', ['payment_type' => 'qris', 'id_program' => $this->program->id]);

    $this->actingAs($this->admin)->get(route('admin.pesan-program.edit', $online))->assertOk()
        ->assertSee('Midtrans Status')
        ->assertDontSee('Manual (tanpa Midtrans)');
});

it('kolom ekspor sumber, metode, no. kwitansi, dan diinput oleh tersedia di sheet Pendaftar (urutan di ujung)', function () {
    expect(array_slice(\App\Exports\Sheets\PendaftarSheet::HEADINGS, -4))->toBe(['Sumber', 'Metode Bayar Manual', 'No Kwitansi', 'Diinput Oleh']);
});

it('tampilan manual tidak memakai HTML mentah untuk isian pengguna dan tidak memakai confirm() bawaan peramban', function () {
    foreach (['create.blade.php', 'partials/info-input-admin.blade.php'] as $berkas) {
        $isi = file_get_contents(resource_path('views/pesan_program/'.$berkas));

        expect($isi)->not->toContain('{!!')->and($isi)->not->toContain('confirm(');
    }

    // Blok manual di detail pesanan juga bebas {!! !!}
    $show = file_get_contents(resource_path('views/pesan_program/show.blade.php'));
    expect(substr_count($show, '{!!'))->toBe(0);
});

it('ringkasan konfirmasi memeriksa total Rp0 sebelum status belum bayar, dan DP dengan harga khusus Rp0 diblokir di browser', function () {
    // Tidak ada infrastruktur tes JS: perilaku diverifikasi di Chromium (lihat deskripsi PR); urutan cabangnya dikunci di sini.
    $isi = file_get_contents(resource_path('views/pesan_program/create.blade.php'));

    $awal = strpos($isi, 'function statusRingkas(h)');
    $badan = substr($isi, $awal, strpos($isi, 'function periksaKhususDp', $awal) - $awal);

    expect($awal)->not->toBeFalse()
        ->and(strpos($badan, 'h.total === 0'))->toBeLessThan(strpos($badan, 'Belum bayar (tagihan'))
        ->and($badan)->toContain('Tidak bisa disimpan: harga khusus DP harus lebih dari Rp 0');

    // Kotak harga khusus ditandai tidak valid untuk DP di luar Rp1 sampai harga program (aturan yang sama dengan server)
    expect($isi)->toContain('function periksaKhususDp(h)')
        ->and($isi)->toContain('hargaKhusus.setCustomValidity(')
        ->and($isi)->toContain('periksaKhususDp(h);');
});

it('super-admin melihat peringatan jadwal tertutup utuh di bawah kotak pilihan (label di dalam kotak bisa terpotong)', function () {
    $this->actingAs($this->superAdmin)->get(route('admin.pesan-program.create'))
        ->assertOk()
        ->assertSee('id="peringatan-jadwal-tertutup"', false)
        ->assertSee('Jadwal yang dipilih sudah ditutup atau lewat: dicatat sebagai input susulan.');
});
