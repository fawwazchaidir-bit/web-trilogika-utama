<?php

use App\Http\Controllers\Admin\ActivityLogController;
use App\Models\PembayaranPesanan;
use App\Services\Payment\MidtransPaymentService;
use App\Services\Payment\PembayaranService;
use Illuminate\Support\Carbon;
use Tests\Support\PembayaranFixtures as F;

/**
 * "Satu pintu tulis": hanya PembayaranService yang boleh menulis status lunas, paid_at, total_tagihan, total_dibayar,
 * lunas_at, dan baris pembayaran. Tes ini membaca SUMBER kode (komentar dibuang) dan gagal bila ada penulis lain di luar
 * daftar kecualian bernama di bawah. Daftar itu sengaja sempit dan setiap kecualian harus masih benar-benar dipakai:
 * begitu penulisnya dialihkan ke service, tes memaksa kecualiannya dihapus.
 *
 * Yang SENGAJA tidak dijaga di sini (dan alasannya):
 *  - status `canceled`: bukan status lunas dan tidak menyentuh uang. Penulisnya: MidtransPaymentService::markFailed
 *    (transaksi gagal/expire), RequestSnapToken (Snap gagal dibuat), DashboardMetrics::tandaiBatalMenggantung (massal,
 *    hanya pesanan tanpa uang masuk yang sudah dicek ke Midtrans), dan PembayaranService::tandaiBatal (tombol Canceled);
 *  - kode di tests/ dan database/factories: fixture memang menulis langsung.
 */

/** File yang boleh menulis, dengan aturan yang dikecualikan dan alasannya. Hapus entri begitu penulisnya dialihkan. */
const KECUALIAN_SATU_PINTU = [
    'app/Actions/Checkout/CreateRegistration.php' => [
        'aturan' => ['status_lunas', 'ringkasan'],
        'alasan' => 'Pesanan BARU: total_tagihan diisi sekali saat pesanan dibuat; jalur pesanan gratis (Rp0) langsung paid_full + paid_at tanpa Midtrans dan tanpa baris pembayaran (total_tagihan 0).',
    ],
];

/** Pintu itu sendiri. */
const PINTU_SATU_PINTU = 'app/Services/Payment/PembayaranService.php';

/** @return array<string, string> aturan => pola regex (pada kode TANPA komentar) */
function aturanSatuPintu(): array
{
    $lunas = "(?:[\\w\\\\]*::)?STATUS_PAID_(?:FULL|DP)|['\"](?:paid_full|paid_dp|full|dp)['\"]";
    $kolom = 'paid_at|total_dibayar|lunas_at|total_tagihan';

    return [
        // status lunas ditulis lewat array atau assignment
        'status_lunas' => "/(?:['\"]status['\"]\\s*=>\\s*|->status\\s*=\\s*)(?:{$lunas})/",
        // kolom ringkasan pembayaran ditulis (array, assignment, atau increment)
        'ringkasan' => "/(?:['\"](?:{$kolom})['\"]\\s*=>(?!\\s*['\"](?:integer|int|datetime|date|timestamp)['\"])|->(?:{$kolom})\\s*(?:=(?!=)|\\+=|-=)|->(?:increment|decrement)\\(\\s*['\"](?:total_dibayar|total_tagihan)['\"])/",
        // pengisian massal dari variabel pada pesanan (status bisa ikut tanpa terlihat)
        'massal' => '/\\$(?:pesan\\w*|order\\w*|locked)\\s*->\\s*(?:forceFill|fill|update)\\(\\s*\\$/i',
        // baris pembayaran dibuat/diubah/dihapus di luar service
        'tabel_pembayaran' => '/(?:new\\s+PembayaranPesanan\\b'
            .'|PembayaranPesanan::(?:create|insert|upsert|updateOrCreate|firstOrCreate|forceCreate|destroy|truncate)\\b'
            .'|PembayaranPesanan::query\\(\\)(?:(?!;).)*?->(?:update|delete|insert|forceDelete|truncate)\\('
            .'|table\\(\\s*[\'"]pembayaran_pesanan[\'"]\\s*\\)(?:(?!;).)*?->(?:insert|update|delete|truncate|upsert)\\()/s',
    ];
}

/** Buang semua komentar (baris, blok, dan docblock) tetapi pertahankan nomor baris dan string. */
function tanpaKomentar(string $kode): string
{
    $hasil = '';
    foreach (token_get_all($kode) as $token) {
        if (is_array($token)) {
            $hasil .= in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)
                ? str_repeat("\n", substr_count($token[1], "\n"))
                : $token[1];
        } else {
            $hasil .= $token;
        }
    }

    return $hasil;
}

/** @return list<string> nama aturan yang dilanggar oleh potongan kode ini */
function pelanggaranSatuPintu(string $kode): array
{
    $bersih = tanpaKomentar($kode);
    $dilanggar = [];

    foreach (aturanSatuPintu() as $nama => $pola) {
        if (preg_match($pola, $bersih) === 1) {
            $dilanggar[] = $nama;
        }
    }

    return $dilanggar;
}

/** @return array<string, list<string>> path relatif => aturan yang dilanggar, untuk seluruh sumber aplikasi */
function pemindaiSatuPintu(): array
{
    $hasil = [];

    foreach (['app', 'routes', 'database/seeders'] as $folder) {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path($folder), FilesystemIterator::SKIP_DOTS));

        foreach ($iterator as $berkas) {
            if ($berkas->getExtension() !== 'php') {
                continue;
            }

            $relatif = str_replace('\\', '/', substr($berkas->getPathname(), strlen(base_path()) + 1));
            $pelanggaran = pelanggaranSatuPintu(file_get_contents($berkas->getPathname()));

            if ($pelanggaran !== []) {
                $hasil[$relatif] = $pelanggaran;
            }
        }
    }

    return $hasil;
}

it('tidak ada kode di luar PembayaranService yang menulis status lunas, paid_at, total_tagihan, total_dibayar, lunas_at, atau baris pembayaran', function () {
    $liar = [];

    foreach (pemindaiSatuPintu() as $berkas => $aturan) {
        if ($berkas === PINTU_SATU_PINTU) {
            continue;
        }

        $diizinkan = KECUALIAN_SATU_PINTU[$berkas]['aturan'] ?? [];
        $selisih = array_diff($aturan, $diizinkan);

        if ($selisih !== []) {
            $liar[] = $berkas.' ('.implode(', ', $selisih).')';
        }
    }

    expect($liar)->toBe([], "Penulis di luar PembayaranService:\n - ".implode("\n - ", $liar)
        ."\nAlihkan ke PembayaranService, atau daftarkan sebagai kecualian bernama dengan alasan di KECUALIAN_SATU_PINTU.");
});

it('setiap kecualian masih benar-benar dipakai, supaya daftar tidak membusuk', function () {
    $dipindai = pemindaiSatuPintu();

    foreach (KECUALIAN_SATU_PINTU as $berkas => $kecualian) {
        expect(file_exists(base_path($berkas)))->toBeTrue("Kecualian untuk berkas yang tidak ada: {$berkas}");
        expect($kecualian['alasan'])->not->toBe('');

        foreach ($kecualian['aturan'] as $aturan) {
            expect(in_array($aturan, $dipindai[$berkas] ?? [], true))
                ->toBeTrue("Kecualian {$berkas} untuk aturan [{$aturan}] sudah tidak terpakai; hapus dari KECUALIAN_SATU_PINTU.");
        }
    }
});

it('menjaga kecualian tetap sempit: hanya CreateRegistration, dan MidtransPaymentService tidak termasuk', function () {
    // Menghapus entri boleh; menambah entri baru harus disengaja dengan mengubah tes ini juga, sehingga terlihat di
    // review. PesanProgramController sudah dialihkan ke PembayaranService (tombol status halaman edit) dan tidak boleh
    // kembali menjadi kecualian.
    expect(array_diff(array_keys(KECUALIAN_SATU_PINTU), [
        'app/Actions/Checkout/CreateRegistration.php',
    ]))->toBe([]);

    // Penulis baru di tahap B (controller dan Form Request pembayaran) harus bersih tanpa kecualian.
    foreach ([
        'app/Http/Controllers/PesanProgramController.php',
        'app/Http/Controllers/Admin/PembayaranPesananController.php',
        'app/Http/Controllers/CheckoutController.php',
        'app/DataTables/PesanProgramDataTable.php',
    ] as $berkas) {
        expect(pelanggaranSatuPintu(file_get_contents(base_path($berkas))))->toBe([], "{$berkas} tidak boleh menulis status lunas/ringkasan pembayaran");
    }

    // Jalur Midtrans harus bersih: status lunas hanya lewat PembayaranService::catatDariMidtrans
    $kode = file_get_contents(base_path('app/Services/Payment/MidtransPaymentService.php'));
    expect(pelanggaranSatuPintu($kode))->toBe([]);
});

it('mendeteksi penulis liar pada potongan kode buruk', function (string $kode, string $aturan) {
    expect(pelanggaranSatuPintu("<?php\n".$kode))->toContain($aturan);
})->with([
    'forceFill status paid_full' => ["\$p->forceFill(['status' => 'paid_full'])->save();", 'status_lunas'],
    'forceFill status paid_dp via konstanta' => ["\$p->forceFill(['status' => MidtransPaymentService::STATUS_PAID_DP]);", 'status_lunas'],
    'assignment status konstanta' => ['$order->status = MidtransPaymentService::STATUS_PAID_FULL;', 'status_lunas'],
    'assignment status string' => ["\$order->status = 'paid_dp';", 'status_lunas'],
    'update massal status lunas' => ["PesanProgram::query()->update(['status' => 'paid_full']);", 'status_lunas'],
    'status legacy full' => ["\$x->update(['status' => 'full']);", 'status_lunas'],
    'paid_at array' => ["\$x->update(['paid_at' => now()]);", 'ringkasan'],
    'paid_at assignment' => ['$x->paid_at = now();', 'ringkasan'],
    'total_dibayar assignment' => ['$x->total_dibayar = 5;', 'ringkasan'],
    'total_dibayar increment' => ["\$x->increment('total_dibayar', 5);", 'ringkasan'],
    'lunas_at array' => ["['lunas_at' => now()]", 'ringkasan'],
    'total_tagihan array' => ["['total_tagihan' => 0]", 'ringkasan'],
    'forceFill dari variabel pada pesanan' => ['$pesanProgram->forceFill($validatedData);', 'massal'],
    'update dari variabel pada order' => ['$order->update($data);', 'massal'],
    'baris baru' => ['$b = new PembayaranPesanan;', 'tabel_pembayaran'],
    'create statis' => ['PembayaranPesanan::create([]);', 'tabel_pembayaran'],
    'update massal lewat query' => ["PembayaranPesanan::query()->where('id', 1)->update(['nominal' => 1]);", 'tabel_pembayaran'],
    'delete massal lewat query' => ['PembayaranPesanan::query()->delete();', 'tabel_pembayaran'],
    'insert lewat DB::table' => ["DB::table('pembayaran_pesanan')->insert([]);", 'tabel_pembayaran'],
    'delete lewat DB::table' => ["DB::table(\"pembayaran_pesanan\")->where('id', 1)->delete();", 'tabel_pembayaran'],
]);

it('tidak salah menuduh kode yang hanya membaca, berkomentar, atau menulis status non-lunas', function (string $kode) {
    expect(pelanggaranSatuPintu("<?php\n".$kode))->toBe([]);
})->with([
    'komentar baris' => ["// \$x->status = 'paid_full';"],
    'komentar blok' => ["/* \$x->forceFill(['status' => 'paid_full']); */"],
    'docblock' => ["/**\n * 'paid_at' => now() ditulis service\n */\nfunction f() {}"],
    'whereIn status lunas' => ["\$q->whereIn('status', ['paid_full', 'paid_dp']);"],
    'where paid_at' => ["\$q->whereBetween('paid_at', [\$a, \$b])->whereNull('paid_at');"],
    'perbandingan status' => ["if (\$x->status === 'paid_full' || \$x->status == 'paid_dp') {}"],
    'perbandingan paid_at' => ['if ($x->paid_at == null || $x->total_dibayar === 0) {}'],
    'status canceled' => ["\$x->forceFill(['status' => MidtransPaymentService::STATUS_CANCELED])->save();"],
    'update canceled' => ["\$q->update(['status' => 'canceled']);"],
    'status process' => ["\$order->status = 'process_full';"],
    'baca pembayaran' => ["PembayaranPesanan::query()->berlaku()->sum('nominal');"],
    'exists lewat DB::table' => ["DB::table('pembayaran_pesanan')->where('x', 1)->exists();"],
    'definisi cast kolom ringkasan' => ["protected \$casts = ['total_tagihan' => 'integer', 'total_dibayar' => 'integer', 'lunas_at' => 'datetime', 'paid_at' => 'date'];"],
    'model lain bernama status' => ["\$program->status = 'active'; \$response->status();"],
]);

it('menolak penghapusan baris pembayaran lewat model', function () {
    $pesanan = F::pesanan();
    $baris = PembayaranPesanan::factory()->create(['pesan_program_id' => $pesanan->id]);

    expect(fn () => $baris->delete())->toThrow(LogicException::class, 'tidak boleh dihapus');
    expect(PembayaranPesanan::query()->whereKey($baris->id)->exists())->toBeTrue();
});

// ---------------------------------------------------------------------------------------------------------------------
// Event log: tidak boleh ada event yatim
// ---------------------------------------------------------------------------------------------------------------------

/** Nilai konstanta event yang ditulis `self::EVENT_X` atau `Kelas::EVENT_X` di sebuah berkas (kelas dicari dari namespace/use). */
function nilaiKonstantaEvent(string $kode, string $kelas, string $konstanta): string
{
    preg_match('/^namespace\s+([\w\\\\]+);/m', $kode, $ns);
    preg_match('/^(?:final\s+|abstract\s+)?class\s+(\w+)/m', $kode, $nama);

    if (in_array($kelas, ['self', 'static'], true)) {
        $fqcn = ($ns[1] ?? '').'\\'.($nama[1] ?? '');
    } elseif (preg_match('/^use\s+([\w\\\\]*\\\\'.preg_quote($kelas, '/').');/m', $kode, $impor) === 1) {
        $fqcn = $impor[1];
    } else {
        $fqcn = ($ns[1] ?? '').'\\'.$kelas;
    }

    return constant($fqcn.'::'.$konstanta);
}

it('mendaftarkan semua event PembayaranService di ActivityLogController::EVENTS', function () {
    $konstanta = collect((new ReflectionClass(PembayaranService::class))->getConstants())
        ->filter(fn ($nilai, $nama) => str_starts_with($nama, 'EVENT_'))
        ->values()->all();

    expect($konstanta)->toEqualCanonicalizing(PembayaranService::EVENTS);

    $yatim = array_values(array_diff(PembayaranService::EVENTS, ActivityLogController::EVENTS));
    expect($yatim)->toBe([], 'Event belum didaftarkan di ActivityLogController::EVENTS: '.implode(', ', $yatim));
});

it('semua event yang dicatat lewat AuditLog::record di kode aplikasi terdaftar di EVENTS', function () {
    $dipakai = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path('app'), FilesystemIterator::SKIP_DOTS));

    foreach ($iterator as $berkas) {
        if ($berkas->getExtension() !== 'php') {
            continue;
        }

        $kode = tanpaKomentar(file_get_contents($berkas->getPathname()));
        preg_match_all('/AuditLog::record\(\s*(?:\'([a-z0-9_]+)\'|"([a-z0-9_]+)"|([A-Za-z_\\\\]+)::(EVENT_[A-Z_]+))/', $kode, $cocok, PREG_SET_ORDER);

        foreach ($cocok as $c) {
            if ($c[1] !== '' || ($c[2] ?? '') !== '') {
                $dipakai[$c[1] !== '' ? $c[1] : $c[2]] = $berkas->getPathname();

                continue;
            }

            $dipakai[nilaiKonstantaEvent($kode, $c[3], $c[4])] = $berkas->getPathname();
        }
    }

    // Event yang dikirim lewat variabel tidak terjangkau pemindaian ini; yang literal dan konstanta wajib terdaftar
    expect($dipakai)->not->toBe([]);

    $yatim = array_values(array_diff(array_keys($dipakai), ActivityLogController::EVENTS));
    expect($yatim)->toBe([], 'Event yatim (dicatat tetapi tidak ada di EVENTS): '.implode(', ', $yatim));
});

it('setiap event pembayaran benar-benar dihasilkan oleh aksi service (tidak ada event mati)', function () {
    F::siapkanPeran();
    $this->travelTo(Carbon::parse('2026-12-08 10:00:00', config('app.timezone')));
    $super = F::superAdmin();
    $admin = F::admin();
    $layanan = F::layanan();

    $pesanan = F::pesanan('DP');
    $dp = $layanan->catat($pesanan, F::data(), $admin);                                         // pembayaran_dicatat
    $layanan->koreksi($dp, 450000, '2026-12-01 09:00:00', 'Sesuai kwitansi', $super);            // pembayaran_dikoreksi
    $layanan->catatRefund($pesanan, 50000, 'Kelebihan transfer', $super);                       // pembayaran_refund
    $layanan->anggapLunas($pesanan, 'Keringanan', $super);                                      // pembayaran_anggap_lunas
    $lain = F::pesanan();
    $layanan->batalkan($layanan->catat($lain, F::data(['jenis' => 'penuh', 'nominal' => 1500000]), $admin), 'Salah input', $super); // pembayaran_dibatalkan + status_pesanan_diturunkan
    $layanan->tandaiBatal(F::pesanan(), $admin);                                                // pesanan_dibatalkan
    $baris = PembayaranPesanan::factory()->perluRekonsiliasi()->create(['pesan_program_id' => F::pesanan()->id]);
    $layanan->konfirmasiRekonsiliasi($baris, $super);                                           // pembayaran_dikonfirmasi
    $layanan->hitungUlang(F::lama());                                                           // pembayaran_backfill (sentuhan pertama)
    $sudahLunas = F::pesanan();
    $layanan->catat($sudahLunas, F::data(['jenis' => 'penuh', 'nominal' => 1500000]), $admin);
    app(MidtransPaymentService::class)->apply($sudahLunas->fresh(), (object) [                  // pembayaran_midtrans_perlu_ditinjau
        'order_id' => $sudahLunas->order_id, 'transaction_status' => 'settlement', 'fraud_status' => 'accept',
        'gross_amount' => '1500000.00', 'payment_type' => 'qris',
    ]);

    $tercatat = Spatie\Activitylog\Models\Activity::query()->pluck('event')->unique()->all();

    expect(array_diff(PembayaranService::EVENTS, $tercatat))->toBe([], 'Event tidak pernah dihasilkan: '.implode(', ', array_diff(PembayaranService::EVENTS, $tercatat)));
});
