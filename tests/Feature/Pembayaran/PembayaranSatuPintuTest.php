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
 * PEMINDAI INI JARING PENGAMAN, BUKAN JAMINAN. Ia membaca teks (regex pada kode tanpa komentar), jadi tidak bisa melihat
 * penulisan lewat nama kolom/kelas yang dirakit di runtime, lewat variabel perantara, atau kode yang dimuat dinamis. Bentuk
 * yang sudah diketahui lolos dan kini ditangkap (FQCN, relasi pembayaran(), alias variabel dari PembayaranPesanan::..., SQL
 * mentah, index array, setAttribute, penulisan bersyarat) dikunci oleh dataset "mendeteksi penulis liar" di bawah. Bentuk
 * baru yang ditemukan reviewer harus ditambahkan ke dataset itu bersama aturannya. Kepastian sesungguhnya datang dari
 * review kode dan dari tes perilaku (PembayaranServiceTest, PembayaranMidtransTest).
 *
 * Aturan "dinamis" (aturanSatuPintuDinamis) menangani penulisan yang kolomnya tidak terlihat dari teks: array isian dari
 * variabel/permintaan (`fill(request()->all())`, `update($data)`, `DB::table('pesan_programs')->update(...)`), `'status' =>`
 * dari nilai dinamis, dan nama properti yang dirakit (`$p->$kol = 5`). Karena tipe penerimanya tidak terlihat, aturan itu
 * berlaku untuk SEMUA penerima di berkas yang menyebut PesanProgram/pesan_programs/PembayaranPesanan/`->pesanan`. Berkas
 * yang sah melakukannya harus terdaftar di KECUALIAN_SATU_PINTU dengan alasan. Yang masih lolos dari pemindai ini: penulisan
 * lewat berkas yang tidak menyebut pesanan sama sekali, nama kolom yang dirakit di dalam array literal
 * (`['total_'.'dibayar' => 5]`), dan kode yang dimuat dinamis.
 *
 * Pelengkapnya di RUNTIME adalah PesanProgramObserver::updating (diuji di PenjagaSatuPintuRuntimeTest): penulisan ringkasan
 * lewat model dari kode aplikasi di luar PembayaranService dicatat sebagai peringatan di log aplikasi dengan berkas:baris
 * penulisnya. Ia hanya melihat penulisan lewat instance model (bukan query massal atau DB::table) dan tidak menolak.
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
        'aturan' => ['status_lunas', 'status_dinamis', 'ringkasan'],
        'alasan' => 'Pesanan BARU: total_tagihan diisi sekali saat pesanan dibuat, status awal datang dari hitungan harga server (quote->status: process_*); jalur pesanan gratis (Rp0) langsung paid_full + paid_at tanpa Midtrans dan tanpa baris pembayaran (total_tagihan 0).',
    ],
    'database/seeders/PesanProgramSeeder.php' => [
        'aturan' => ['massal_dinamis'],
        'alasan' => 'Restore backup JSON (dev/staging, bukan alur produksi): baris diisi dari berkas. Kolom ringkasan pembayaran (total_tagihan, total_dibayar, lunas_at) dibuang sebelum diisi (PesanProgram::KOLOM_RINGKASAN_PEMBAYARAN) karena riwayatnya tidak ikut; `pembayaran:backfill` membangunnya. Dijaga SeederImporPembayaranTest.',
    ],
    'database/seeders/JsonDataSeeder.php' => [
        'aturan' => ['massal_dinamis'],
        'alasan' => 'Restore backup phpMyAdmin (dev/staging, bukan alur produksi): DB::table($tabel)->insert($baris) untuk banyak tabel. Untuk pesan_programs kolom ringkasan pembayaran dibuang dan pembayaran_pesanan dikosongkan; `pembayaran:backfill` membangunnya. Dijaga SeederImporPembayaranTest.',
    ],
];

/** Pintu itu sendiri. */
const PINTU_SATU_PINTU = 'app/Services/Payment/PembayaranService.php';

/** @return array<string, string> aturan => pola regex (pada kode TANPA komentar) */
function aturanSatuPintu(): array
{
    $lunas = "(?:[\\w\\\\]*::)?STATUS_PAID_(?:FULL|DP)|['\"](?:paid_full|paid_dp|full|dp)['\"]";
    $kolom = 'paid_at|total_dibayar|lunas_at|total_tagihan';
    $tulisRelasi = 'create|createMany|forceCreate|save|saveMany|saveQuietly|insert|insertOrIgnore|upsert|update|updateOrCreate|firstOrCreate|'
        .'delete|forceDelete|truncate|increment|decrement|forceFill|fill|sync|attach';

    return [
        // status lunas ditulis lewat array, assignment, setAttribute, index array, atau SQL mentah (nilainya boleh bersyarat)
        'status_lunas' => "/(?:['\"]status['\"]\\s*=>[^,;\\]]*?(?:{$lunas})"
            ."|->status\\s*=(?!=)[^;]*?(?:{$lunas})"
            ."|->\\s*\\{\\s*['\"]status['\"]\\s*\\}\\s*=(?!=)[^;]*?(?:{$lunas})"
            ."|->\\s*(?:setAttribute|offsetSet)\\(\\s*['\"]status['\"]\\s*,[^;]*?(?:{$lunas})"
            ."|\\[\\s*['\"]status['\"]\\s*\\]\\s*=(?!=)[^;]*?(?:{$lunas})"
            ."|\\bSET\\b[^;]*?\\bstatus\\s*=\\s*\\\\?['\"]?(?:paid_full|paid_dp|full|dp)\\b)/is",
        // kolom ringkasan pembayaran ditulis (array, assignment, increment, setAttribute, index array, atau SQL mentah)
        'ringkasan' => "/(?:['\"](?:{$kolom})['\"]\\s*=>(?!\\s*['\"](?:integer|int|datetime|date|timestamp)['\"])"
            ."|->(?:{$kolom})\\s*(?:=(?!=)|\\+=|-=|\\*=|\\/=|\\.=|\\?\\?=|\\+\\+|--)"
            ."|(?:\\+\\+|--)\\s*\\$\\w+\\s*->\\s*(?:{$kolom})\\b"
            ."|->\\s*\\{\\s*['\"](?:{$kolom})['\"]\\s*\\}\\s*(?:=(?!=)|\\+=|-=|\\+\\+|--)"
            ."|->\\s*(?:setAttribute|offsetSet)\\(\\s*['\"](?:{$kolom})['\"]"
            ."|\\[\\s*['\"](?:{$kolom})['\"]\\s*\\]\\s*(?:=(?!=)|\\+=|-=|\\.=)"
            ."|->(?:increment|decrement)(?:Each)?\\(\\s*(?:\\[\\s*)?['\"](?:total_dibayar|total_tagihan)['\"]"
            ."|\\bUPDATE\\b[^;]*?\\bSET\\b[^;]*?\\b(?:{$kolom})\\s*=)/is",
        // pengisian massal dari variabel pada pesanan (status bisa ikut tanpa terlihat)
        'massal' => '/\\$(?:pesan\\w*|order\\w*|locked)\\s*->\\s*(?:forceFill|fill|update)\\(\\s*\\$/i',
        // baris pembayaran dibuat/diubah/dihapus di luar service
        'tabel_pembayaran' => '/(?:new\\s+(?:\\\\?\\w+\\\\)*PembayaranPesanan\\b'
            .'|(?:app|resolve)\\(\\s*(?:\\\\?\\w+\\\\)*PembayaranPesanan::class\\b'
            .'|PembayaranPesanan::(?:create|insert|upsert|updateOrCreate|firstOrCreate|forceCreate|destroy|truncate)\\b'
            .'|PembayaranPesanan::(?!factory\\b)\\w+\\((?:(?!;).)*?->(?:'.$tulisRelasi.')\\('
            .'|->\\s*pembayaran\\s*\\(\\s*\\)(?:(?!;).)*?->(?:'.$tulisRelasi.')\\('
            .'|table\\(\\s*[\'"]pembayaran_pesanan[\'"]\\s*\\)(?:(?!;).)*?->(?:insert|insertOrIgnore|update|delete|truncate|upsert|increment|decrement)\\('
            .'|\\b(?:UPDATE|INSERT\\s+INTO|DELETE\\s+FROM|REPLACE\\s+INTO|TRUNCATE(?:\\s+TABLE)?|ALTER\\s+TABLE|DROP\\s+TABLE)\\s+`?pembayaran_pesanan\\b)/is',
    ];
}

/**
 * Berkas yang menyentuh pesanan atau pembayaran. Aturan "dinamis" di bawah hanya berlaku di sini: di berkas yang tidak
 * pernah menyebut PesanProgram/pesan_programs, `$article->update($validated)` bukan urusan satu pintu tulis dan tidak
 * boleh dituduh. Relasi `->pesanan` ikut karena pembayaran bisa menjangkau pesanan lewat itu tanpa menyebut kelasnya.
 */
function menyentuhPesanan(string $bersih): bool
{
    return preg_match('/\b(?:PesanProgram|PembayaranPesanan)\b|pesan_programs|pembayaran_pesanan|->\s*pesanan\b/', $bersih) === 1;
}

/**
 * Penulisan yang TIDAK bisa dinilai dari teksnya karena nama kolom atau isinya baru diketahui saat dijalankan: array
 * isian dari variabel/permintaan (`fill(request()->all())`, `forceFill(Arr::except(...))`, `update($data)`), status dari
 * nilai dinamis, dan nama properti/atribut yang dirakit. Daripada menebak, berkas pesanan yang melakukannya harus
 * menjelaskan diri sebagai kecualian bernama (atau dialihkan ke PembayaranService).
 *
 * @return array<string, string> aturan => pola regex (pada kode TANPA komentar), hanya untuk berkas yang menyentuhPesanan()
 */
function aturanSatuPintuDinamis(): array
{
    $tulis = 'forceFill|fill|update|updateOrCreate|firstOrCreate|forceCreate|create|upsert|insert|insertOrIgnore|updateOrInsert|'
        .'updateQuietly|createQuietly|forceCreateQuietly';
    $op = '(?:=(?![=>])|\+=|-=|\*=|\/=|\.=|\?\?=|\+\+|--)';
    // Panggilan statis hanya dinilai pada PesanProgram (Peserta::create($data) di berkas yang sama bukan urusan kita);
    // panggilan berantai (->update(...)) dinilai apa pun penerimanya karena tipenya tidak terlihat dari teks.
    $penerima = '(?:->\s*|\bPesanProgram::\s*)';

    return [
        // argumen bukan array literal (variabel, request()->all(), Arr::except(...), array_merge(...)): kolomnya tak terlihat
        // (\s*+ posesif: tanpa itu \s* mundur ke nol spasi lalu lookahead melihat spasi dan lolos begitu saja)
        'massal_dinamis' => '/'.$penerima.'(?:'.$tulis.')\s*\(\s*+(?!\[|\)|array\s*\()/i',
        // 'status' => nilai yang bukan literal dan bukan konstanta non-lunas. Ternary yang cabangnya literal dinilai aturan
        // status_lunas (cabang lunas ditangkap di sana), jadi tidak dituduh di sini.
        'status_dinamis' => '/'.$penerima.'(?:'.$tulis.')\s*\([^;]*?[\'"]status[\'"]\s*=>\s*+'
            .'(?![\'"]|[\w\\\\]+::STATUS_(?:CANCELED|PROCESS_FULL|PROCESS_DP)\b|[^,\]]*(?<!\?)\?(?!\?)[^,\]]*[\'"])/is',
        // nama properti/atribut dirakit: $p->$kol = 5; $p->{$kol} = 5; $p->{'total_'.'dibayar'} = 5; setAttribute($kol, 5)
        'properti_dinamis' => '/(?:->\s*\$\w+\s*'.$op
            .'|->\s*\{(?!\s*[\'"][^\'"}]*[\'"]\s*\})[^}]*\}\s*'.$op
            .'|->\s*(?:setAttribute|offsetSet)\s*\(\s*(?![\'"]))/is',
    ];
}

/**
 * Variabel perantara: $b = PembayaranPesanan::...; atau $b = $pesanan->pembayaran()...; atau foreach (... as $b) lalu
 * $b->update(...) di tempat lain. Kedua bentuk itu lolos dari pola satu-rantai di atas.
 */
function penulisLewatAliasPembayaran(string $bersih): bool
{
    $tulis = 'update|delete|forceDelete|insert|upsert|truncate|save|saveQuietly|forceFill|fill|create|createMany|forceCreate|firstOrCreate|updateOrCreate|increment|decrement';
    $alias = [];

    if (preg_match_all('/(\\$\\w+)\\s*=(?!=)\\s*(?:(?:\\\\?\\w+\\\\)*PembayaranPesanan::(?!factory\\b)|\\$\\w+\\s*->\\s*pembayaran\\s*\\(\\s*\\))[^;]*;/s', $bersih, $cocok)) {
        $alias = array_merge($alias, $cocok[1]);
    }

    if (preg_match_all('/foreach\\s*\\(\\s*(?:(?:\\\\?\\w+\\\\)*PembayaranPesanan::|\\$\\w+\\s*->\\s*pembayaran\\b)[^)]*?\\bas\\s+(?:\\$\\w+\\s*=>\\s*)?(\\$\\w+)/s', $bersih, $cocok)) {
        $alias = array_merge($alias, $cocok[1]);
    }

    foreach (array_unique($alias) as $variabel) {
        if (preg_match('/'.preg_quote($variabel, '/').'\\s*->\\s*(?:'.$tulis.')\\s*\\(/', $bersih) === 1) {
            return true;
        }
    }

    return false;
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

    if (menyentuhPesanan($bersih)) {
        foreach (aturanSatuPintuDinamis() as $nama => $pola) {
            if (preg_match($pola, $bersih) === 1) {
                $dilanggar[] = $nama;
            }
        }
    }

    if (! in_array('tabel_pembayaran', $dilanggar, true) && penulisLewatAliasPembayaran($bersih)) {
        $dilanggar[] = 'tabel_pembayaran';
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

it('menjaga kecualian tetap sempit: hanya CreateRegistration dan dua seeder impor, dan MidtransPaymentService tidak termasuk', function () {
    // Menghapus entri boleh; menambah entri baru harus disengaja dengan mengubah tes ini juga, sehingga terlihat di
    // review. PesanProgramController sudah dialihkan ke PembayaranService (tombol status halaman edit) dan tidak boleh
    // kembali menjadi kecualian. Seeder impor hanya boleh punya aturan "massal_dinamis" (isian dari berkas backup).
    expect(array_diff(array_keys(KECUALIAN_SATU_PINTU), [
        'app/Actions/Checkout/CreateRegistration.php',
        'database/seeders/PesanProgramSeeder.php',
        'database/seeders/JsonDataSeeder.php',
    ]))->toBe([]);

    foreach (['database/seeders/PesanProgramSeeder.php', 'database/seeders/JsonDataSeeder.php'] as $seeder) {
        expect(KECUALIAN_SATU_PINTU[$seeder]['aturan'])->toBe(['massal_dinamis']);
    }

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
    // Bentuk yang dulu lolos dari pemindai (bypass): kelas penuh, relasi, alias variabel, SQL mentah, index array, bersyarat
    'new dengan nama kelas lengkap' => ['$b = new \\App\\Models\\PembayaranPesanan;', 'tabel_pembayaran'],
    'new dengan namespace tanpa backslash awal' => ['$b = new App\\Models\\PembayaranPesanan();', 'tabel_pembayaran'],
    'dibuat lewat container' => ['$b = app(\\App\\Models\\PembayaranPesanan::class); $b->forceFill([])->save();', 'tabel_pembayaran'],
    'create lewat relasi' => ["\$pesanan->pembayaran()->create(['nominal' => 1]);", 'tabel_pembayaran'],
    'update lewat relasi dengan scope' => ["\$pesanan->pembayaran()->berlaku()->update(['nominal' => 1]);", 'tabel_pembayaran'],
    'delete lewat relasi' => ['$pesanan->pembayaran()->delete();', 'tabel_pembayaran'],
    'update lewat where statis' => ["PembayaranPesanan::where('id', 1)->update(['nominal' => 1]);", 'tabel_pembayaran'],
    'delete lewat find statis' => ['PembayaranPesanan::find(1)->delete();', 'tabel_pembayaran'],
    'alias dari query lalu update' => ["\$q = PembayaranPesanan::query()->where('id', 1);\n\$q->update(['nominal' => 1]);", 'tabel_pembayaran'],
    'alias dari find lalu save' => ["\$b = PembayaranPesanan::find(1);\n\$b->nominal = 9;\n\$b->save();", 'tabel_pembayaran'],
    'alias dari relasi lalu delete' => ["\$semua = \$pesanan->pembayaran();\n\$semua->delete();", 'tabel_pembayaran'],
    'foreach baris pembayaran lalu update' => ["foreach (PembayaranPesanan::query()->get() as \$b) {\n\$b->update(['nominal' => 1]);\n}", 'tabel_pembayaran'],
    'SQL mentah update' => ["DB::statement('UPDATE pembayaran_pesanan SET nominal = 1');", 'tabel_pembayaran'],
    'SQL mentah delete dengan backtick' => ["DB::statement('DELETE FROM `pembayaran_pesanan` WHERE id = 1');", 'tabel_pembayaran'],
    'SQL mentah insert' => ["DB::insert('insert into pembayaran_pesanan (nominal) values (1)');", 'tabel_pembayaran'],
    'increment lewat DB::table' => ["DB::table('pembayaran_pesanan')->where('id', 1)->increment('nominal', 5);", 'tabel_pembayaran'],
    'index array total_dibayar' => ["\$data['total_dibayar'] = 5;", 'ringkasan'],
    'index array paid_at' => ['$perubahan["paid_at"] = now();', 'ringkasan'],
    'setAttribute total_tagihan' => ["\$p->setAttribute('total_tagihan', 0);", 'ringkasan'],
    'properti bertanda kutip' => ["\$p->{'lunas_at'} = now();", 'ringkasan'],
    'total_dibayar++' => ['$p->total_dibayar++;', 'ringkasan'],
    'total_dibayar *=' => ['$p->total_dibayar *= 2;', 'ringkasan'],
    'incrementEach' => ["\$q->incrementEach(['total_dibayar' => 5]);", 'ringkasan'],
    'SQL mentah ringkasan' => ["DB::statement('UPDATE pesan_programs SET total_dibayar = 0, status = 1');", 'ringkasan'],
    'status lunas bersyarat dalam array' => ["\$p->forceFill(['status' => \$ok ? 'paid_full' : 'process_full']);", 'status_lunas'],
    'status lunas bersyarat assignment' => ["\$p->status = \$ok ? MidtransPaymentService::STATUS_PAID_FULL : 'canceled';", 'status_lunas'],
    'status lunas lewat setAttribute' => ["\$p->setAttribute('status', 'paid_dp');", 'status_lunas'],
    'status lunas lewat index array' => ["\$data['status'] = 'paid_full';", 'status_lunas'],
    'status lunas lewat SQL mentah' => ["DB::statement(\"UPDATE pesan_programs SET status = 'paid_full' WHERE id = 1\");", 'status_lunas'],
    // Bentuk yang lolos dari pemindai pada review berikutnya (S3, S4, T01, T04, T10) dan kerabat dekatnya. Aturan "dinamis"
    // hanya berlaku di berkas yang menyebut PesanProgram/pesan_programs, jadi potongan di bawah memuat konteks itu.
    'S3 status dari input permintaan' => ["\$p = PesanProgram::find(1);\n\$p->forceFill(['status' => request()->input('status')])->save();", 'status_dinamis'],
    'S3 status dari variabel' => ["\$p = PesanProgram::find(1);\n\$p->update(['status' => \$status]);", 'status_dinamis'],
    'S3 status dari properti objek lain' => ["PesanProgram::query()->where('id', 1)->update(['catatan' => 'x', 'status' => \$baris->status]);", 'status_dinamis'],
    'S4 DB::table pesan_programs update dari input' => ["DB::table('pesan_programs')->where('id', 1)->update(request()->all());", 'massal_dinamis'],
    'S4 DB::table pesan_programs insert dari variabel' => ['DB::table("pesan_programs")->insert($baris);', 'massal_dinamis'],
    'T01 properti status bertanda kurung kurawal' => ["\$p = PesanProgram::find(1);\n\$p->{'status'} = 'paid_full';\n\$p->save();", 'status_lunas'],
    'T01 properti status bertanda kurung kurawal, konstanta' => ['$p->{"status"} = MidtransPaymentService::STATUS_PAID_DP;', 'status_lunas'],
    'T04 fill dari seluruh input permintaan' => ["\$p = PesanProgram::find(1);\n\$p->fill(request()->all())->save();", 'massal_dinamis'],
    'T04 forceFill dari Arr::except (bentuk seeder impor)' => ["(new PesanProgram)->forceFill(Arr::except(\$row, ['id']))->save();", 'massal_dinamis'],
    'T04 update lewat query statis dari variabel' => ["PesanProgram::query()->where('id', 1)->update(\$data);", 'massal_dinamis'],
    'T04 forceCreate statis dari variabel' => ['PesanProgram::forceCreate($row);', 'massal_dinamis'],
    'T04 update dari variabel dengan nama bebas pada relasi pesanan' => ['$pembayaran->pesanan->forceFill($x)->save();', 'massal_dinamis'],
    'T10 nama properti dirakit lalu ditulis' => ["\$p = PesanProgram::find(1);\n\$kol = 'total_'.'dibayar';\n\$p->\$kol = 5;\n\$p->save();", 'properti_dinamis'],
    'T10 nama properti dalam kurung kurawal' => ['$p = PesanProgram::find(1); $p->{$kol} = 5;', 'properti_dinamis'],
    'T10 nama properti dirangkai di dalam kurung kurawal' => ["\$p = PesanProgram::find(1); \$p->{'total_'.'dibayar'} = 5;", 'properti_dinamis'],
    'T10 increment pada properti dinamis' => ['$p = PesanProgram::find(1); $p->$kol += 5;', 'properti_dinamis'],
    'setAttribute dengan nama dinamis' => ['$p = PesanProgram::find(1); $p->setAttribute($kol, 5);', 'properti_dinamis'],
    'offsetSet dengan nama dinamis' => ['$p = PesanProgram::find(1); $p->offsetSet($kol, 5);', 'properti_dinamis'],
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
    // Bentuk yang mirip penulisan tetapi hanya membaca atau menulis hal lain (jangan menuduh pemindai yang diperketat)
    'alias pembayaran hanya dibaca' => ["\$q = PembayaranPesanan::query()->berlaku();\n\$total = \$q->sum('nominal');\n\$ada = \$q->exists();"],
    'foreach pembayaran hanya membaca' => ["foreach (\$pesanan->pembayaran as \$b) {\n\$jumlah += \$b->nominal;\n}"],
    'relasi pembayaran dibaca' => ["\$pesanan->pembayaran()->berlaku()->sum('nominal'); \$pesanan->pembayaran()->count();"],
    'konstanta pembayaran di dalam query pesanan' => ["PesanProgram::query()->whereDoesntHave('pembayaran', fn (\$q) => \$q->where('sumber', PembayaranPesanan::SUMBER_MIDTRANS))->update(['catatan' => 'x']);"],
    'factory pembayaran' => ['PembayaranPesanan::factory()->create();'],
    'alias pesanan bukan pembayaran' => ["\$o = PesanProgram::query()->find(1);\n\$o->nama = 'x';\n\$o->save();"],
    'SQL select pembayaran' => ["DB::select('select * from pembayaran_pesanan where id = 1');"],
    'SQL update tabel lain' => ["DB::statement('UPDATE referral_codes SET kuota = 1');"],
    'index array status non-lunas' => ["\$data['status'] = 'canceled';"],
    'index array kolom lain' => ["\$data['nama'] = 'x'; \$x = \$data['total_dibayar'];"],
    'perbandingan properti ringkasan' => ['if ($p->total_dibayar >= $p->total_tagihan && $p->lunas_at !== null) {}'],
    'array status dengan kondisi canceled' => ["\$p->forceFill(['status' => \$batal ? 'canceled' : 'process_full']);"],
    // Berkas yang menyentuh pesanan tetapi hanya menulis kolom lain, status non-lunas, atau hanya membaca
    'pesanan: update kolom lain dengan array literal' => ["PesanProgram::query()->where('id', 1)->update(['catatan' => \$c, 'is_alumni' => true]);"],
    'pesanan: status canceled lewat konstanta' => ["\$p = PesanProgram::find(1);\n\$p->forceFill(['status' => MidtransPaymentService::STATUS_CANCELED])->save();"],
    'pesanan: status bersyarat antara dua literal non-lunas' => ["\$p = PesanProgram::find(1);\n\$p->forceFill(['status' => \$batal ? 'canceled' : 'process_full'])->save();"],
    'pesanan: forceFill literal tanpa kolom milik service' => ["\$p = PesanProgram::find(1);\n\$p->forceFill(['is_alumni' => true, 'alumni_user_id' => \$user->id])->save();"],
    'pesanan: membaca properti dinamis' => ["\$p = PesanProgram::find(1);\n\$kol = 'total_dibayar';\n\$nilai = \$p->\$kol;\n\$sama = \$p->\$kol === 5 || \$p->{\$kol} == 6;\n\$atau = \$p->\$kol ?? 0;"],
    'pesanan: membaca atribut dengan getAttribute dinamis' => ['$p = PesanProgram::find(1); $nilai = $p->getAttribute($kol);'],
    'pesanan: whereIn dan pembayaran() tanpa menulis' => ["PesanProgram::query()->whereIn('id', \$ids)->with('pembayaran')->get();"],
    'pesanan: factory tanpa argumen' => ['PesanProgram::factory()->create(); PembayaranPesanan::factory()->count(2)->create();'],
    'berkas lain: update dari variabel pada model lain' => ['$article->update($validated); $program->fill($request->validated())->save();'],
    'berkas lain: properti dinamis pada objek bukan pesanan' => ['$laporan->$kolom = 1; $laporan->{$k} = 2; $laporan->setAttribute($k, 3);'],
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
    $naik = F::pesanan('DP', ['total_tagihan' => 1500000]);
    PembayaranPesanan::factory()->migrasi()->penuh(1000000)->create(['pesan_program_id' => $naik->id, 'dibayar_at' => '2026-11-05 10:00:00']);
    $palsu = PembayaranPesanan::factory()->perluRekonsiliasi()->pelunasan(500000)->create(['pesan_program_id' => $naik->id, 'dibayar_at' => '2026-11-20 10:00:00']);
    $layanan->hitungUlang($naik);
    $layanan->bukanPelunasan($palsu, 'Harga program naik', $super);                             // pembayaran_bukan_pelunasan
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
