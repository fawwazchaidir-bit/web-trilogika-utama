<?php

use App\DataTables\PesanProgramDataTable;
use App\Models\PesanProgram;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\PembayaranFixtures as F;

/**
 * Daftar pesanan (DataTable): kolom "Dibayar / Tagihan", badge "Sisa Rp X", filter ada_sisa=1 (spesifikasi 5.2).
 * Pesanan lama yang total_tagihan-nya masih NULL tidak boleh membuat error (jendela antara migrate dan backfill).
 */
beforeEach(function () {
    F::siapkanPeran();
    $this->travelTo(Carbon::parse('2026-12-08 10:00:00', config('app.timezone')));
    $this->superAdmin = F::superAdmin();
    $this->admin = F::admin();
});

/** Parameter DataTables persis seperti kolom di resources/views/pesan_program/index.blade.php. */
function daftarParam(array $tambahan = [], int $length = 100, string $cari = ''): array
{
    $kolom = [
        ['data' => 'DT_RowIndex', 'orderable' => false, 'searchable' => false],
        ['data' => 'nama'],
        ['data' => 'created_at'],
        ['data' => 'program.title'],
        ['data' => 'status'],
        ['data' => 'pembayaran', 'orderable' => false, 'searchable' => false],
        ['data' => 'action', 'orderable' => false, 'searchable' => false],
    ];

    return array_merge([
        'draw' => 1,
        'start' => 0,
        'length' => $length,
        'search' => ['value' => $cari, 'regex' => 'false'],
        'columns' => array_map(fn ($k) => [
            'data' => $k['data'], 'name' => '',
            'searchable' => ($k['searchable'] ?? true) ? 'true' : 'false',
            'orderable' => ($k['orderable'] ?? true) ? 'true' : 'false',
            'search' => ['value' => '', 'regex' => 'false'],
        ], $kolom),
        'order' => [['column' => 2, 'dir' => 'desc']],
    ], $tambahan);
}

/** Isi sel tanpa tag dan spasi rangkap, mis. "Rp 500.000 / Rp 1.500.000 Sisa Rp 1.000.000". */
function daftarTeks(string $html): string
{
    return trim(preg_replace('/\s+/', ' ', strip_tags($html)));
}

function daftarAmbil($uji, string $rute, array $param, ?array &$jumlahQuery = null)
{
    app()->forgetInstance('datatables.request');
    app()->forgetInstance('datatables');

    DB::flushQueryLog();
    DB::enableQueryLog();
    $respons = $uji->actingAs($uji->admin)
        ->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'])
        ->get(route($rute).'?'.http_build_query($param));
    $jumlahQuery = [count(DB::getQueryLog())];
    DB::disableQueryLog();

    return $respons;
}

function daftarBaris($respons, string $nama): array
{
    $baris = collect($respons->json('data'))->firstWhere('nama', $nama);
    expect($baris)->not->toBeNull("Baris '{$nama}' tidak ada di respons");

    return $baris;
}

function daftarNama($respons): array
{
    return collect($respons->json('data'))->pluck('nama')->sort()->values()->all();
}

/** Satu set pesanan dengan keadaan pembayaran berbeda. Mengembalikan peta nama => pesanan. */
function daftarSiapkanData($uji): array
{
    $layanan = F::layanan();
    $semua = [];

    $semua['dp'] = F::pesanan('DP', ['nama' => 'Peserta DP Migrasi']);
    $layanan->catat($semua['dp'], F::data(['dibayar_at' => '2026-11-20']), $uji->admin);

    $semua['cicil'] = F::pesanan('DP', ['nama' => 'Peserta Cicil']);
    $layanan->catat($semua['cicil'], F::data(['dibayar_at' => '2026-11-20']), $uji->admin);
    $layanan->catat($semua['cicil']->fresh(), F::data(['jenis' => 'pelunasan', 'nominal' => 400000, 'dibayar_at' => '2026-12-01']), $uji->admin);

    $semua['lunas'] = F::pesanan('FULL', ['nama' => 'Peserta Lunas']);
    $layanan->catat($semua['lunas'], F::data(['jenis' => 'penuh', 'nominal' => 1500000]), $uji->admin);

    $semua['proses'] = F::pesanan('FULL', ['nama' => 'Peserta Proses']);

    $semua['batal'] = F::pesanan('DP', ['nama' => 'Peserta Batal Berduit']);
    $layanan->catat($semua['batal'], F::data(['dibayar_at' => '2026-11-20']), $uji->admin);
    $layanan->tandaiBatal($semua['batal']->fresh(), $uji->admin);

    $semua['gratis'] = PesanProgram::factory()->gratis()->create(['id_program' => F::program()->id, 'nama' => 'Peserta Gratis']);

    $semua['lamaDp'] = F::lama(['nama' => 'Peserta Lama Dp', 'status' => 'paid_dp', 'harga' => 500000]);
    $semua['lamaDpPenuh'] = F::lama(['nama' => 'Peserta Lama Dp Penuh', 'status' => 'paid_dp', 'harga' => 1500000]);
    $semua['lamaLunas'] = F::lama(['nama' => 'Peserta Lama Lunas']);

    $semua['terhapus'] = F::pesanan('DP', ['nama' => 'Peserta Terhapus']);
    $layanan->catat($semua['terhapus'], F::data(['dibayar_at' => '2026-11-20']), $uji->admin);
    $semua['terhapus']->fresh()->delete();

    return $semua;
}

// ---------------------------------------------------------------------------------------------------------------------
// Kolom "Dibayar / Tagihan"
// ---------------------------------------------------------------------------------------------------------------------

it('kolom pembayaran menampilkan dibayar / tagihan, badge Sisa hanya untuk paid_dp yang masih punya sisa', function () {
    daftarSiapkanData($this);

    $r = daftarAmbil($this, 'admin.pesan-program.index', daftarParam())->assertOk();

    $dp = daftarTeks(daftarBaris($r, 'Peserta DP Migrasi')['pembayaran']);
    expect($dp)->toContain('Rp 500.000 / Rp 1.500.000')
        ->and($dp)->toContain('Sisa Rp 1.000.000')
        ->and($dp)->not->toContain('*');

    $cicil = daftarTeks(daftarBaris($r, 'Peserta Cicil')['pembayaran']);
    expect($cicil)->toContain('Rp 900.000 / Rp 1.500.000')->and($cicil)->toContain('Sisa Rp 600.000');

    $lunas = daftarTeks(daftarBaris($r, 'Peserta Lunas')['pembayaran']);
    expect($lunas)->toContain('Rp 1.500.000 / Rp 1.500.000')->and($lunas)->not->toContain('Sisa');

    $proses = daftarTeks(daftarBaris($r, 'Peserta Proses')['pembayaran']);
    expect($proses)->toContain('Rp 0 / Rp 1.500.000')->and($proses)->not->toContain('Sisa');

    // Dibatalkan tetapi sudah menerima uang: jumlahnya tetap terlihat (untuk refund), tanpa badge sisa
    $batal = daftarTeks(daftarBaris($r, 'Peserta Batal Berduit')['pembayaran']);
    expect($batal)->toContain('Rp 500.000 / Rp 1.500.000')->and($batal)->not->toContain('Sisa');

    expect(daftarBaris($r, 'Peserta Gratis')['pembayaran'])->toContain('Gratis')->and(daftarBaris($r, 'Peserta Gratis')['pembayaran'])->not->toContain('Rp');
});

it('sel Dibayar / Tagihan terdiri dari dua baris, bukan satu baris "Rp X / Rp Y", agar kolomnya sempit dan Aksi tidak terpotong pada 1280px', function () {
    daftarSiapkanData($this);

    $r = daftarAmbil($this, 'admin.pesan-program.index', daftarParam())->assertOk();

    $dp = daftarBaris($r, 'Peserta DP Migrasi')['pembayaran'];
    // Dibayar di baris pertama, "/ tagihan" di baris kedua, badge Sisa sesudahnya
    expect($dp)->toContain('<div class="text-nowrap">Rp 500.000</div>')
        ->and($dp)->toContain('<div class="text-nowrap text-muted">/ Rp 1.500.000</div>')
        ->and($dp)->toContain('badge bg-warning text-dark">Sisa Rp 1.000.000')
        // Kedua angka tidak pernah berdampingan dalam satu elemen: itu yang melebarkan kolom menjadi ~210px
        ->and($dp)->not->toMatch('/Rp 500\.000\s*\/\s*Rp 1\.500\.000/');

    // Penanda perkiraan (pesanan lama) ikut baris kedua, tidak menambah baris ketiga
    $lama = daftarBaris($r, 'Peserta Lama Lunas')['pembayaran'];
    expect($lama)->toMatch('/<div class="text-nowrap text-muted">\/ Rp 1\.500\.000 <span title="[^"]+">\*<\/span><\/div>/');
});

it('pesanan lama yang belum di-backfill tampil tanpa error, ditandai perkiraan (*)', function () {
    daftarSiapkanData($this);

    $r = daftarAmbil($this, 'admin.pesan-program.index', daftarParam())->assertOk();

    $lamaDp = daftarTeks(daftarBaris($r, 'Peserta Lama Dp')['pembayaran']);
    expect($lamaDp)->toContain('Rp 500.000 / Rp 1.500.000')->and($lamaDp)->toContain('*')->and($lamaDp)->toContain('Sisa Rp 1.000.000');

    $lamaLunas = daftarTeks(daftarBaris($r, 'Peserta Lama Lunas')['pembayaran']);
    expect($lamaLunas)->toContain('Rp 1.500.000 / Rp 1.500.000')->and($lamaLunas)->toContain('*')->and($lamaLunas)->not->toContain('Sisa');

    $penuh = daftarTeks(daftarBaris($r, 'Peserta Lama Dp Penuh')['pembayaran']);
    expect($penuh)->toContain('Rp 1.500.000 / Rp 1.500.000')->and($penuh)->not->toContain('Sisa');

    // Daftar tidak menulis apa pun ke database
    expect(PesanProgram::query()->where('nama', 'like', 'Peserta Lama%')->whereNotNull('total_tagihan')->count())->toBe(0);
});

it('pesanan lama yang programnya sudah hilang dari tabel tidak membuat daftar error', function () {
    $yatim = F::lama(['nama' => 'Peserta Yatim', 'status' => 'paid_dp', 'harga' => 500000]);
    DB::table('pesan_programs')->where('id', $yatim->id)->update(['id_program' => 987654]);

    $r = daftarAmbil($this, 'admin.pesan-program.index', daftarParam())->assertOk();

    expect(daftarBaris($r, 'Peserta Yatim')['pembayaran'])->toContain('Rp');
});

it('kolom pembayaran tidak ikut dicari atau diurutkan di SQL, dan pencarian/pengurutan lama tetap jalan', function () {
    daftarSiapkanData($this);

    $cari = daftarAmbil($this, 'admin.pesan-program.index', daftarParam([], 100, 'Cicil'))->assertOk();
    expect(daftarNama($cari))->toBe(['Peserta Cicil']);

    // Klik kolom "Dibayar / Tagihan" (index 5, tidak orderable) tidak boleh menjadi ORDER BY pada kolom yang tidak ada
    $urut = daftarAmbil($this, 'admin.pesan-program.index', daftarParam(['order' => [['column' => 5, 'dir' => 'asc']]]))->assertOk();
    expect($urut->json('recordsTotal'))->toBeGreaterThan(5);

    $nama = daftarAmbil($this, 'admin.pesan-program.index', daftarParam(['order' => [['column' => 1, 'dir' => 'asc']]]))->assertOk();
    $namaUrut = collect($nama->json('data'))->pluck('nama')->all();
    $diurut = $namaUrut;
    sort($diurut, SORT_STRING | SORT_FLAG_CASE);
    expect($namaUrut)->toBe($diurut);
});

// ---------------------------------------------------------------------------------------------------------------------
// Filter ada_sisa
// ---------------------------------------------------------------------------------------------------------------------

it('filter ada_sisa=1 hanya memuat paid_dp yang masih punya sisa (migrasi dan lama)', function () {
    daftarSiapkanData($this);

    $r = daftarAmbil($this, 'admin.pesan-program.index', daftarParam(['ada_sisa' => 1]))->assertOk();

    expect(daftarNama($r))->toBe(['Peserta Cicil', 'Peserta DP Migrasi', 'Peserta Lama Dp'])
        ->and($r->json('recordsFiltered'))->toBe(3);
});

it('filter ada_sisa mengecualikan lunas, proses, batal berduit, gratis, lama-lunas, dan pesanan terhapus', function () {
    daftarSiapkanData($this);

    $r = daftarAmbil($this, 'admin.pesan-program.index', daftarParam(['ada_sisa' => 1]))->assertOk();

    foreach (['Peserta Lunas', 'Peserta Proses', 'Peserta Batal Berduit', 'Peserta Gratis', 'Peserta Lama Lunas', 'Peserta Lama Dp Penuh', 'Peserta Terhapus'] as $nama) {
        expect(daftarNama($r))->not->toContain($nama);
    }
});

it('tanpa parameter ada_sisa (atau bernilai 0) semua pesanan tampil', function (array $tambahan) {
    daftarSiapkanData($this);

    $r = daftarAmbil($this, 'admin.pesan-program.index', daftarParam($tambahan))->assertOk();

    // 9 pesanan hidup (satu lagi sudah dihapus lunak)
    expect($r->json('recordsFiltered'))->toBe(9);
})->with([[[]], [['ada_sisa' => 0]], [['ada_sisa' => '']]]);

it('filter ada_sisa mengikuti perubahan: pelunasan penuh mengeluarkan pesanan dari daftar', function () {
    $data = daftarSiapkanData($this);
    F::layanan()->catat($data['dp']->fresh(), F::data(['jenis' => 'pelunasan', 'nominal' => 1000000, 'dibayar_at' => '2026-12-05']), $this->admin);

    $r = daftarAmbil($this, 'admin.pesan-program.index', daftarParam(['ada_sisa' => 1]))->assertOk();

    expect(daftarNama($r))->toBe(['Peserta Cicil', 'Peserta Lama Dp']);
});

it('filter ada_sisa digabung dengan pencarian dan dengan filter LMS tetap benar', function () {
    daftarSiapkanData($this);

    $r = daftarAmbil($this, 'admin.pesan-program.index', daftarParam(['ada_sisa' => 1], 100, 'Lama'))->assertOk();
    expect(daftarNama($r))->toBe(['Peserta Lama Dp']);

    // Program uji tidak ber-LMS: filter non_lms mempertahankan semuanya, filter lms mengosongkan
    $nonLms = daftarAmbil($this, 'admin.pesan-program.index', daftarParam(['ada_sisa' => 1, 'lms_type' => 'non_lms']))->assertOk();
    $lms = daftarAmbil($this, 'admin.pesan-program.index', daftarParam(['ada_sisa' => 1, 'lms_type' => 'lms']))->assertOk();
    expect($nonLms->json('recordsFiltered'))->toBe(3)->and($lms->json('recordsFiltered'))->toBe(0);
});

it('filter ada_sisa berlaku juga di daftar webinar', function () {
    DB::table('categories')->where('slug', 'webinar')->update(['id' => PesanProgramDataTable::WEBINAR_CATEGORY_ID]);
    $program = F::program(1500000, 500000, 'Webinar Uji Pembayaran');
    DB::table('programs')->where('id', $program->id)->update(['category_id' => PesanProgramDataTable::WEBINAR_CATEGORY_ID]);

    $dp = F::pesanan('DP', ['id_program' => $program->id, 'nama' => 'Peserta Webinar Dp']);
    F::layanan()->catat($dp, F::data(['dibayar_at' => '2026-11-20']), $this->admin);
    $lunas = F::pesanan('FULL', ['id_program' => $program->id, 'nama' => 'Peserta Webinar Lunas']);
    F::layanan()->catat($lunas, F::data(['jenis' => 'penuh', 'nominal' => 1500000]), $this->admin);
    F::pesanan('DP', ['nama' => 'Peserta PBK Dp']); // bukan webinar

    $r = daftarAmbil($this, 'admin.pesan-webinar.index', daftarParam(['ada_sisa' => 1]))->assertOk();

    expect(daftarNama($r))->toBe(['Peserta Webinar Dp']);
    expect(daftarBaris($r, 'Peserta Webinar Dp')['pembayaran'])->toContain('Sisa Rp 1.000.000');
});

it('definisi sisa satu sumber: scope adaSisaTagihan sama dengan badge Sisa di kolom', function () {
    daftarSiapkanData($this);

    $r = daftarAmbil($this, 'admin.pesan-program.index', daftarParam())->assertOk();
    $berBadge = collect($r->json('data'))->filter(fn ($b) => str_contains($b['pembayaran'], 'Sisa Rp'))->pluck('nama')->sort()->values()->all();
    $dariScope = PesanProgram::query()->adaSisaTagihan()->pluck('nama')->sort()->values()->all();

    expect($berBadge)->toBe($dariScope)->and($berBadge)->toHaveCount(3);
});

// ---------------------------------------------------------------------------------------------------------------------
// Jumlah query
// ---------------------------------------------------------------------------------------------------------------------

it('jumlah query DataTable tidak bertambah dengan jumlah baris (tanpa N+1), termasuk pesanan lama', function () {
    $hitung = function () {
        daftarAmbil($this, 'admin.pesan-program.index', daftarParam(['ada_sisa' => 0]), $jumlah)->assertOk();

        return $jumlah[0];
    };

    // Set kecil: satu pesanan baru dan satu lama
    $a = F::pesanan('DP', ['nama' => 'Kecil Baru']);
    F::layanan()->catat($a, F::data(['dibayar_at' => '2026-11-20']), $this->admin);
    F::lama(['nama' => 'Kecil Lama', 'status' => 'paid_dp', 'harga' => 500000]);
    $hitung(); // pemanasan: peran/izin dimuat sekali per proses, bukan per baris
    $kecil = $hitung();

    // Set besar: 24 pesanan lagi, campuran baru (satu program) dan lama (program berbeda)
    foreach (range(1, 12) as $i) {
        $p = F::pesanan('DP', ['nama' => "Besar Baru {$i}"]);
        F::layanan()->catat($p, F::data(['dibayar_at' => '2026-11-20']), $this->admin);
        $lama = F::lama(['nama' => "Besar Lama {$i}", 'status' => 'paid_dp', 'harga' => 500000, 'id_program' => F::program(1500000, 500000, "Program Lain {$i}")->id]);
        expect($lama->total_tagihan)->toBeNull();
    }
    $besar = $hitung();

    expect(PesanProgram::count())->toBe(26)->and($besar)->toBe($kecil);
});

// ---------------------------------------------------------------------------------------------------------------------
// Halaman daftar (non-ajax)
// ---------------------------------------------------------------------------------------------------------------------

it('halaman daftar memuat kolom Dibayar / Tagihan dan kotak centang Ada sisa tagihan', function (string $rute) {
    $html = $this->actingAs($this->admin)->get(route($rute))->assertOk()->getContent();

    expect($html)->toContain('<th>Dibayar / Tagihan</th>')
        ->and($html)->toContain("data: 'pembayaran'")
        ->and($html)->toContain('id="filter-ada-sisa"')
        ->and($html)->toContain('Ada sisa tagihan')
        ->and($html)->toContain('d.ada_sisa')
        ->and($html)->not->toContain('id="filter-ada-sisa" value="1" checked');
})->with(['admin.pesan-program.index', 'admin.pesan-webinar.index']);

it('tabel daftar dibungkus .table-responsive supaya kolom Dibayar / Tagihan tidak melebarkan halaman (tombol Aksi keluar dari kartu)', function (string $rute) {
    $html = $this->actingAs($this->admin)->get(route($rute))->assertOk()->getContent();

    // Diukur di peramban (Playwright, 1280 dan 390 px): tanpa pembungkus, scrollWidth halaman 1360 dan 1060 px.
    expect($html)->toMatch('/<div class="table-responsive">\s*<table id="tbl_list"/');
})->with(['admin.pesan-program.index', 'admin.pesan-webinar.index']);

it('skrip halaman daftar tetap mengikat aksi yang kini berada di dalam dropdown (delegasi pada tbody, bukan pada tombol)', function (string $rute) {
    $html = $this->actingAs($this->admin)->get(route($rute))->assertOk()->getContent();

    // Aksi sekunder dirender ulang DataTables pada setiap draw: pengikatnya harus delegasi, kalau tidak, klik sesudah
    // ganti halaman/cari/urut tidak berbuat apa-apa.
    expect($html)->toContain("\$('#tbl_list tbody').on('click', '.export-to-peserta'")
        ->and($html)->toContain("\$('#tbl_list tbody').on('click', '.promote-to-alumni'")
        ->and($html)->toContain('function deletePost')
        // Tabel tetap dalam .table-responsive: menu dropdown fixed keluar dari pemotongannya, tombol Lihat/Ubah tetap di dalam
        ->and($html)->toMatch('/<div class="table-responsive">\s*<table id="tbl_list"/');
})->with(['admin.pesan-program.index', 'admin.pesan-webinar.index']);

it('tautan ?ada_sisa=1 (dari dasbor) membuat kotak centang langsung tercentang', function (string $rute) {
    $html = $this->actingAs($this->admin)->get(route($rute, ['ada_sisa' => 1]))->assertOk()->getContent();

    expect($html)->toMatch('/id="filter-ada-sisa"[^>]*checked/');
})->with(['admin.pesan-program.index', 'admin.pesan-webinar.index']);

it('tamu ke login dan alumni 403 pada daftar berfilter', function () {
    $alumni = F::superAdmin();
    $alumni->syncRoles(['alumni']);

    $this->get(route('admin.pesan-program.index', ['ada_sisa' => 1]))->assertRedirect(route('login'));
    $this->actingAs($alumni)->get(route('admin.pesan-program.index', ['ada_sisa' => 1]))->assertForbidden();
});
