<?php

use App\Exports\PesanProgramExport;
use App\Models\PembayaranPesanan;
use App\Models\PesanProgram;
use App\Support\AmankanSelExcel;
use App\Support\DashboardMetrics;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Excel as TipeExcel;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\PembayaranFixtures as F;

/**
 * Ekspor Excel (spesifikasi 5.6): sheet Pendaftar (kolom lama tetap + total_tagihan, total_dibayar, sisa_tagihan, lunas_at
 * di ujung) dan sheet baru Pembayaran (satu baris per pembayaran, difilter menurut dibayar_at). Dibaca dari berkas .xlsx
 * yang benar-benar dihasilkan, bukan hanya dari objek ekspor.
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

function eksBayar($pesanan, string $jenis, int $nominal, string $waktu, array $tambahan = [])
{
    return F::layanan()->catat($pesanan, $tambahan + [
        'jenis' => $jenis, 'nominal' => $nominal, 'metode' => 'tunai', 'dibayar_at' => $waktu,
    ], test()->admin);
}

/** Hasilkan berkas .xlsx sungguhan dan baca kembali: ['Pendaftar' => baris[], 'Pembayaran' => baris[]] (baris pertama = judul). */
function eksBaca(string $dari = '2026-11-01', string $sampai = '2026-11-30'): array
{
    $biner = Excel::raw(new PesanProgramExport($dari, $sampai), TipeExcel::XLSX);
    $jalur = tempnam(sys_get_temp_dir(), 'eks');
    file_put_contents($jalur, $biner);

    try {
        $buku = IOFactory::load($jalur);
        $hasil = [];
        foreach ($buku->getAllSheets() as $sheet) {
            $hasil[$sheet->getTitle()] = $sheet->toArray(null, false, false, false);
        }
    } finally {
        @unlink($jalur);
    }

    return $hasil;
}

/** Satu set data campuran untuk rentang November 2026. */
function eksSiapkanData(): array
{
    $dp = F::pesanan('DP', ['nama' => 'Ani DP', 'email' => 'ani@example.test', 'created_at' => '2026-11-10 09:00:00']);
    eksBayar($dp, 'dp', 500000, '2026-11-12 10:00:00', ['no_kwitansi' => 'KW-1']);
    eksBayar($dp, 'pelunasan', 300000, '2026-12-01 10:00:00');          // Desember: di luar rentang sheet Pembayaran

    $lunas = F::pesanan('FULL', ['nama' => 'Budi Lunas', 'email' => 'budi@example.test', 'created_at' => '2026-10-20 09:00:00']);
    eksBayar($lunas, 'penuh', 1500000, '2026-11-15 10:00:00');          // dibuat Oktober, dibayar November
    F::layanan()->catatRefund($lunas, 200000, 'Sebagian dikembalikan', test()->superAdmin, ['dibayar_at' => '2026-11-20 09:00:00', 'metode' => 'transfer_langsung']);

    $desember = F::pesanan('FULL', ['nama' => 'Citra Desember', 'email' => 'citra@example.test', 'created_at' => '2026-11-20 09:00:00']);
    eksBayar($desember, 'penuh', 1500000, '2026-12-02 10:00:00');       // dibuat November, dibayar Desember

    $lama = F::lama(['nama' => 'Dedi Lama', 'email' => 'dedi@example.test', 'status' => 'paid_dp', 'harga' => 500000, 'created_at' => '2026-11-05 09:00:00']);

    $batal = F::pesanan('DP', ['nama' => 'Eka Batal', 'email' => 'eka@example.test', 'created_at' => '2026-11-06 09:00:00']);
    eksBayar($batal, 'dp', 500000, '2026-11-07 10:00:00');
    F::layanan()->tandaiBatal($batal, test()->admin);

    $void = F::pesanan('FULL', ['nama' => 'Fani Void', 'email' => 'fani@example.test', 'created_at' => '2026-11-08 09:00:00']);
    $barisVoid = eksBayar($void, 'penuh', 1500000, '2026-11-09 10:00:00');
    F::layanan()->batalkan($barisVoid, 'Salah input pembayaran', test()->superAdmin);

    $dihapus = F::pesanan('FULL', ['nama' => 'Gita Dihapus', 'email' => 'gita@example.test', 'created_at' => '2026-11-03 09:00:00']);
    eksBayar($dihapus, 'penuh', 1500000, '2026-11-04 10:00:00');
    $dihapus->delete();

    return compact('dp', 'lunas', 'desember', 'lama', 'batal', 'void', 'dihapus');
}

// ---------------------------------------------------------------------------------------------------------------------
// Sheet Pendaftar
// ---------------------------------------------------------------------------------------------------------------------

it('sheet Pendaftar: kolom lama tetap di tempatnya dan kolom pembayaran hanya ditambahkan di ujung', function () {
    $lamaJudul = [
        'Nama', 'Email', 'No HP', 'Program', 'Tempat Lahir', 'Tanggal Lahir', 'Jenis Kelamin', 'Profesi', 'Instansi',
        'Pendidikan', 'Nama Sekolah', 'Harga', 'Tanggal', 'Status', 'Alamat KTP', 'Alamat Domisili', 'Created At',
        'Jenis Pembayaran', 'Biaya Layanan', 'Total Bayar', 'Tanggal Lunas', 'Order ID',
    ];

    $judul = (new PesanProgramExport('2026-11-01', '2026-11-30'))->headings();

    // Seluruh ujung heading dikunci (bukan hanya empat kolom riwayat): empat kolom riwayat pembayaran, lalu empat kolom
    // pendaftar manual yang ditambahkan PR Pendaftar Manual. Kolom tak terduga di mana pun di ujung membuat tes ini merah.
    expect(array_slice($judul, 0, 22))->toBe($lamaJudul)
        ->and(array_slice($judul, 22))->toBe([
            'Total Tagihan', 'Total Dibayar', 'Sisa Tagihan', 'Tanggal Lunas Penuh',
            'Sumber', 'Metode Bayar Manual', 'No Kwitansi', 'Diinput Oleh',
        ]);
});

it('sheet Pendaftar memuat total tagihan, dibayar, sisa, dan lunas_at per pesanan', function () {
    eksSiapkanData();

    $sheet = eksBaca()['Pendaftar'];
    $judul = array_shift($sheet);
    $baris = collect($sheet)->mapWithKeys(fn ($b) => [$b[0] => array_combine($judul, $b)]);

    // Rentang November menurut tanggal pesanan DIBUAT; pesanan Oktober dan pesanan terhapus tidak ikut
    expect($baris->keys()->sort()->values()->all())->toBe(['Ani DP', 'Citra Desember', 'Dedi Lama', 'Eka Batal', 'Fani Void']);

    // DP Rp500.000 + pelunasan Rp300.000 dari tagihan Rp1.500.000: sisa Rp700.000, belum lunas penuh
    expect($baris['Ani DP']['Total Tagihan'])->toBe(1500000)
        ->and($baris['Ani DP']['Total Dibayar'])->toBe(800000)
        ->and($baris['Ani DP']['Sisa Tagihan'])->toBe(700000)
        ->and($baris['Ani DP']['Tanggal Lunas Penuh'])->toBeNull()
        // kolom lama tetap benar
        ->and($baris['Ani DP']['Status'])->toBe('paid_dp')
        // kolom harga bertipe decimal di MySQL (angka desimal di berkas), integer di SQLite: bandingkan nilainya
        ->and($baris['Ani DP']['Harga'])->toEqual(500000);

    // Lunas penuh di Desember: lunas_at = tanggal pembayaran yang melunasi
    expect($baris['Citra Desember']['Total Dibayar'])->toBe(1500000)
        ->and($baris['Citra Desember']['Sisa Tagihan'])->toBe(0)
        ->and($baris['Citra Desember']['Tanggal Lunas Penuh'])->toBe('2026-12-02 10:00:00');

    // Pesanan lama yang belum di-backfill (total_tagihan NULL): angka dari rencana resolver, tanpa error dan tanpa menulis
    expect($baris['Dedi Lama']['Total Tagihan'])->toBe(1500000)
        ->and($baris['Dedi Lama']['Total Dibayar'])->toBe(500000)
        ->and($baris['Dedi Lama']['Sisa Tagihan'])->toBe(1000000)
        ->and(PesanProgram::query()->where('email', 'dedi@example.test')->value('total_tagihan'))->toBeNull();

    // Pesanan batal: uang yang masuk tetap terlihat, tetapi tidak ada yang ditagih
    expect($baris['Eka Batal']['Total Dibayar'])->toBe(500000)
        ->and($baris['Eka Batal']['Sisa Tagihan'])->toBe(0);

    // Pembayaran yang di-void tidak dihitung
    expect($baris['Fani Void']['Total Dibayar'])->toBe(0);
});

it('jumlah Sisa Tagihan pesanan paid_dp di sheet sama dengan kartu Piutang DP', function () {
    eksSiapkanData();

    // Piutang DP adalah stok seluruh pesanan paid_dp (tidak mengenal tanggal), jadi rentang sheet harus mencakup semua
    // pesanannya: Budi dibuat Oktober dan turun ke paid_dp setelah refund sebagian (dibayar 1.300.000 dari 1.500.000).
    $sheet = eksBaca('2026-10-01', '2026-11-30')['Pendaftar'];
    $judul = array_shift($sheet);
    $sisaDp = collect($sheet)->map(fn ($b) => array_combine($judul, $b))->where('Status', 'paid_dp')->sum('Sisa Tagihan');

    // Ani DP (700.000) + Dedi Lama (1.000.000) + Budi Lunas setelah refund (200.000)
    expect($sisaDp)->toBe(1900000)
        ->and(DashboardMetrics::ringkasan('bulan-ini', true)['piutang_dp']['nominal'])->toBe(1900000.0);
});

// ---------------------------------------------------------------------------------------------------------------------
// Sheet Pembayaran
// ---------------------------------------------------------------------------------------------------------------------

it('sheet Pembayaran: satu baris per pembayaran, difilter menurut tanggal bayar (bukan tanggal pesanan)', function () {
    eksSiapkanData();

    $sheet = eksBaca()['Pembayaran'];
    $judul = array_shift($sheet);

    expect($judul)->toBe([
        'Order ID', 'Order ID Midtrans', 'Nama', 'Program', 'Jenis', 'Nominal', 'Biaya Layanan', 'Metode', 'Sumber',
        'Tanggal Bayar', 'No Kwitansi', 'Dicatat Oleh', 'Status', 'Alasan Batal', 'Perlu Rekonsiliasi', 'Nilai Omzet',
    ]);

    $baris = collect($sheet)->map(fn ($b) => array_combine($judul, $b));

    // Urut tanggal bayar. Pelunasan Ani (1 Des) dan pembayaran Citra (2 Des) di luar rentang; pesanan Budi dibuat Oktober
    // tetapi dibayar November sehingga ikut; pesanan Gita yang sudah dihapus tetap tercatat uangnya.
    expect($baris->map(fn ($b) => $b['Nama'].'|'.$b['Jenis'].'|'.$b['Tanggal Bayar'])->all())->toBe([
        'Gita Dihapus|penuh|2026-11-04 10:00:00',
        'Eka Batal|dp|2026-11-07 10:00:00',
        'Fani Void|penuh|2026-11-09 10:00:00',
        'Ani DP|dp|2026-11-12 10:00:00',
        'Budi Lunas|penuh|2026-11-15 10:00:00',
        'Budi Lunas|refund|2026-11-20 09:00:00',
    ]);

    $ani = $baris->firstWhere('Nama', 'Ani DP');
    expect($ani['Nominal'])->toBe(500000)
        ->and($ani['Sumber'])->toBe('manual')
        ->and($ani['Metode'])->toBe('tunai')
        ->and($ani['No Kwitansi'])->toBe('KW-1')
        ->and($ani['Dicatat Oleh'])->toBe($this->admin->name)
        ->and($ani['Status'])->toBe('Berlaku')
        ->and($ani['Nilai Omzet'])->toBe(500000)
        ->and($ani['Program'])->toBe('Program Uji Pembayaran')
        ->and($ani['Order ID'])->toBe(PesanProgram::query()->where('email', 'ani@example.test')->value('order_id'));

    $void = $baris->firstWhere('Nama', 'Fani Void');
    expect($void['Status'])->toBe('Dibatalkan')
        ->and($void['Alasan Batal'])->toBe('Salah input pembayaran')
        ->and($void['Nominal'])->toBe(1500000)
        ->and($void['Nilai Omzet'])->toBe(0);

    $refund = $baris->firstWhere('Jenis', 'refund');
    expect($refund['Nominal'])->toBe(200000)->and($refund['Nilai Omzet'])->toBe(-200000);

    // Jumlah Nilai Omzet = omzet dashboard untuk rentang yang sama (November = "bulan lalu" pada 15 Des)
    expect($baris->sum('Nilai Omzet'))->toBe(3800000)
        ->and(DashboardMetrics::ringkasan('bulan-lalu', true)['omzet']['total'])->toBe(3800000.0);
});

it('sheet Pembayaran menandai baris Midtrans dan baris migrasi yang perlu rekonsiliasi', function () {
    $pesanan = F::pesanan('FULL', ['nama' => 'Hana Midtrans']);
    PembayaranPesanan::factory()->penuh(1500000)->midtrans('ORD-HANA-1', 'qris', 7500)
        ->create(['pesan_program_id' => $pesanan->id, 'dibayar_at' => '2026-11-12 08:00:00']);
    PembayaranPesanan::factory()->pelunasan(100000)->perluRekonsiliasi()
        ->create(['pesan_program_id' => $pesanan->id, 'dibayar_at' => '2026-11-13 08:00:00']);

    $sheet = eksBaca()['Pembayaran'];
    $judul = array_shift($sheet);
    $baris = collect($sheet)->map(fn ($b) => array_combine($judul, $b));

    $midtrans = $baris->firstWhere('Sumber', 'midtrans');
    expect($midtrans['Order ID Midtrans'])->toBe('ORD-HANA-1')
        ->and($midtrans['Metode'])->toBe('qris')
        ->and($midtrans['Biaya Layanan'])->toBe(7500)
        ->and($midtrans['Dicatat Oleh'])->toBeNull()
        ->and($midtrans['Perlu Rekonsiliasi'])->toBe('Tidak')
        // biaya layanan tidak masuk nilai omzet
        ->and($midtrans['Nilai Omzet'])->toBe(1500000);

    expect($baris->firstWhere('Sumber', 'migrasi')['Perlu Rekonsiliasi'])->toBe('Ya');
});

it('kolom Perlu Rekonsiliasi di sheet Pembayaran sama dengan halaman rekonsiliasi: baris yang sudah di-void tidak dihitung', function () {
    $pesanan = F::pesanan('DP', ['nama' => 'Ira Void']);
    $bertanda = PembayaranPesanan::factory()->pelunasan(100000)->perluRekonsiliasi()
        ->create(['pesan_program_id' => $pesanan->id, 'dibayar_at' => '2026-11-13 08:00:00']);
    $void = PembayaranPesanan::factory()->pelunasan(200000)->perluRekonsiliasi()
        ->create(['pesan_program_id' => $pesanan->id, 'dibayar_at' => '2026-11-14 08:00:00']);
    F::layanan()->batalkan($void, 'Salah input', test()->superAdmin);

    $sheet = eksBaca()['Pembayaran'];
    $judul = array_shift($sheet);
    $baris = collect($sheet)->map(fn ($b) => array_combine($judul, $b))->keyBy('Nominal');

    expect($baris[100000]['Perlu Rekonsiliasi'])->toBe('Ya')
        ->and($baris[200000]['Status'])->toBe('Dibatalkan')
        ->and($baris[200000]['Perlu Rekonsiliasi'])->toBe('Tidak')
        // jumlah baris "Ya" = yang tampil di halaman rekonsiliasi dan di badge menu
        ->and($baris->where('Perlu Rekonsiliasi', 'Ya'))->toHaveCount(PembayaranPesanan::query()->menungguRekonsiliasi()->count());
});

it('sheet Pembayaran kosong tetap berjudul dan tidak error', function () {
    $hasil = eksBaca('2026-01-01', '2026-01-31');

    expect(array_keys($hasil))->toBe(['Pendaftar', 'Pembayaran'])
        ->and($hasil['Pembayaran'])->toHaveCount(1)   // hanya baris judul
        ->and($hasil['Pendaftar'])->toHaveCount(1);
});

// ---------------------------------------------------------------------------------------------------------------------
// Keamanan sel (formula injection)
// ---------------------------------------------------------------------------------------------------------------------

it('nilai berawalan = + - @ diberi pengaman sehingga tidak pernah menjadi rumus', function () {
    $pesanan = F::pesanan('FULL', ['nama' => '=HYPERLINK("http://evil.test","klik")', 'no_hp' => '+62 812-3456-7890', 'instansi' => '-', 'created_at' => '2026-11-10 09:00:00']);
    $pencatat = F::admin();
    $pencatat->forceFill(['name' => '=cmd|\' /C calc\'!A0'])->save();
    F::layanan()->catat($pesanan, [
        'jenis' => 'penuh', 'nominal' => 1500000, 'metode' => 'tunai', 'dibayar_at' => '2026-11-12 10:00:00',
        'no_kwitansi' => '@SUM(1+1)',
    ], $pencatat);

    $biner = Excel::raw(new PesanProgramExport('2026-11-01', '2026-11-30'), TipeExcel::XLSX);
    $jalur = tempnam(sys_get_temp_dir(), 'eks');
    file_put_contents($jalur, $biner);
    $buku = IOFactory::load($jalur);
    @unlink($jalur);

    $pendaftar = $buku->getSheetByName('Pendaftar');
    $pembayaran = $buku->getSheetByName('Pembayaran');

    // Pendaftar: nama = A2, no_hp = C2, instansi = I2
    expect($pendaftar->getCell('A2')->getDataType())->toBe('s')   // 'f' berarti rumus
        ->and($pendaftar->getCell('A2')->getValue())->toBe("'=HYPERLINK(\"http://evil.test\",\"klik\")")
        // nomor telepon dan pengisi "-" tidak diubah
        ->and($pendaftar->getCell('C2')->getValue())->toBe('+62 812-3456-7890')
        ->and($pendaftar->getCell('I2')->getValue())->toBe('-');

    // Pembayaran: nama = C2, no_kwitansi = K2, dicatat_oleh = L2
    expect($pembayaran->getCell('C2')->getDataType())->toBe('s')
        ->and($pembayaran->getCell('C2')->getValue())->toStartWith("'=")
        ->and($pembayaran->getCell('K2')->getValue())->toBe("'@SUM(1+1)")
        ->and($pembayaran->getCell('L2')->getDataType())->toBe('s')
        ->and($pembayaran->getCell('L2')->getValue())->toStartWith("'=cmd");

    // Tanpa pengaman, PhpSpreadsheet memang menyimpan teks berawalan "=" sebagai rumus (inilah risikonya)
    $mentah = new Spreadsheet;
    $mentah->getActiveSheet()->setCellValue('A1', '=1+1');
    expect($mentah->getActiveSheet()->getCell('A1')->getDataType())->toBe('f');
});

it('AmankanSelExcel: yang berbahaya diberi apostrof, yang aman dibiarkan', function (mixed $masuk, mixed $keluar) {
    expect(AmankanSelExcel::sel($masuk))->toBe($keluar);
})->with([
    'rumus' => ['=1+1', "'=1+1"],
    'plus berisi huruf' => ['+cmd|x', "'+cmd|x"],
    'minus berisi huruf' => ['-cmd', "'-cmd"],
    'at' => ['@SUM(A1)', "'@SUM(A1)"],
    'tab di depan' => ["\t=1+1", "'\t=1+1"],
    'plus dan minus berantai' => ['+1+1', "'+1+1"],
    'telepon internasional' => ['+62 812-3456', '+62 812-3456'],
    'angka negatif' => ['-300000', '-300000'],
    'pengisi satu strip' => ['-', '-'],
    'teks biasa' => ['Budi Santoso', 'Budi Santoso'],
    'kosong' => ['', ''],
    'angka' => [1500000, 1500000],
    'null' => [null, null],
]);

// ---------------------------------------------------------------------------------------------------------------------
// Skala: tanpa N+1 dan dipotong-potong
// ---------------------------------------------------------------------------------------------------------------------

it('jumlah query ekspor tidak bertambah menurut jumlah pembayaran (tanpa N+1)', function () {
    $hitung = function (int $jumlah): int {
        PembayaranPesanan::query()->whereRaw('1 = 1')->toBase()->delete();
        PesanProgram::query()->withTrashed()->toBase()->delete();

        for ($i = 0; $i < $jumlah; $i++) {
            $pesanan = F::pesanan('FULL', ['email' => "n{$i}@example.test", 'created_at' => '2026-11-10 09:00:00']);
            PembayaranPesanan::factory()->penuh()->create([
                'pesan_program_id' => $pesanan->id, 'dibayar_at' => '2026-11-12 08:00:00', 'dicatat_oleh' => test()->admin->id,
            ]);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        Excel::raw(new PesanProgramExport('2026-11-01', '2026-11-30'), TipeExcel::XLSX);
        $query = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $query;
    };

    expect($hitung(3))->toBe($hitung(25));
});

it('ekspor dipotong per potongan tanpa baris hilang atau ganda', function () {
    config(['excel.exports.chunk_size' => 4]);

    for ($i = 1; $i <= 11; $i++) {
        $pesanan = F::pesanan('FULL', ['nama' => sprintf('Peserta %02d', $i), 'email' => "p{$i}@example.test", 'created_at' => '2026-11-10 09:00:00']);
        PembayaranPesanan::factory()->penuh(100000 * $i)->create([
            'pesan_program_id' => $pesanan->id, 'dibayar_at' => Carbon::parse('2026-11-12 08:00:00')->addMinutes($i),
        ]);
    }

    $hasil = eksBaca();

    expect(collect($hasil['Pendaftar'])->slice(1)->pluck(0)->all())
        ->toBe(array_map(fn ($i) => sprintf('Peserta %02d', $i), range(1, 11)))
        ->and(collect($hasil['Pembayaran'])->slice(1)->pluck(5)->all())
        ->toBe(array_map(fn ($i) => 100000 * $i, range(1, 11)));
});

// ---------------------------------------------------------------------------------------------------------------------
// Pemicu ekspor (route) dan jejaknya
// ---------------------------------------------------------------------------------------------------------------------

it('ekspor lewat route mengunduh berkas dua sheet dan mencatat sheet-nya di log', function (string $rute) {
    Excel::fake();
    Activity::query()->delete();

    $this->actingAs($this->admin)
        ->post(route($rute), ['start_date' => '2026-11-01', 'end_date' => '2026-11-30'])
        ->assertSessionHasNoErrors();

    Excel::assertDownloaded('pesan_program2026-11-01_2026-11-30.xlsx', function (PesanProgramExport $export) {
        $sheet = array_map(fn ($s) => $s->title(), $export->sheets());

        return $sheet === ['Pendaftar', 'Pembayaran'];
    });

    $log = Activity::query()->where('event', 'export_data')->get();
    expect($log)->toHaveCount(1)
        ->and($log->first()->properties['sheet'])->toBe(['pendaftar', 'pembayaran']);
})->with(['admin.pesan-program.export', 'admin.pesan-webinar.export']);

it('ekspor tetap hanya untuk admin dan super-admin', function () {
    Excel::fake();

    $this->post(route('admin.pesan-program.export'), ['start_date' => '2026-11-01', 'end_date' => '2026-11-30'])
        ->assertRedirect();

    $alumni = F::superAdmin();
    $alumni->syncRoles(['alumni']);
    $this->actingAs($alumni)
        ->post(route('admin.pesan-program.export'), ['start_date' => '2026-11-01', 'end_date' => '2026-11-30'])
        ->assertForbidden();

    $this->actingAs($this->superAdmin)
        ->post(route('admin.pesan-program.export'), ['start_date' => '2026-11-01', 'end_date' => '2026-11-30'])
        ->assertSessionHasNoErrors();

    Excel::assertDownloaded('pesan_program2026-11-01_2026-11-30.xlsx');
});
