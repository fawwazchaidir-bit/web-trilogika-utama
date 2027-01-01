<?php

use App\Actions\Checkout\CreateRegistration;
use App\Actions\Checkout\RequestSnapToken;
use App\Console\Commands\AuditPaidOrders;
use App\Models\PembayaranPesanan;
use App\Models\PesanProgram;
use App\Models\Program;
use App\Models\ProgramSchedule;
use App\Models\PromoCode;
use App\Models\ReferralCode;
use App\Services\Payment\MidtransPaymentService;
use Illuminate\Console\OutputStyle;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Midtrans\Config as MidtransConfig;
use Mockery\MockInterface;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Support\PembayaranFixtures as F;

/**
 * Command payments:audit-paid (Tugas 0.4): laporan pesanan "lunas" lama yang tidak terbukti di Midtrans.
 *
 * Midtrans selalu dipalsukan lewat MidtransPaymentService::fetchStatus (pola TandaiBatalMenggantungMidtransTest); tidak ada
 * jaringan nyata dan jeda antarpanggilan dipalsukan lewat Sleep::fake(). Waktu dibekukan di 13 Des 2026 15:30 supaya nama
 * berkas CSV (audit-paid-202612131530.csv) dan rentang tanggal bisa dipastikan.
 */
beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-13 15:30:00', config('app.timezone')));
    Storage::fake('local');
    // 'public' juga dipalsukan: asersi "tidak ditulis ke public" tidak boleh bergantung pada isi storage/app/public mesin dev
    Storage::fake('public');
    Sleep::fake();

    config([
        'midtrans.is_production' => true,
        'midtrans.server_key' => 'Mid-server-UJI',
    ]);

    $this->berkasLog = null;
});

afterEach(function () {
    Carbon::setTestNow();

    if ($this->berkasLog !== null && is_file($this->berkasLog)) {
        @unlink($this->berkasLog);
    }
});

// ---------------------------------------------------------------------------------------------------------------------
// Pembantu (diawali "aud" supaya tidak bertabrakan dengan fungsi bantu berkas tes lain)
// ---------------------------------------------------------------------------------------------------------------------

/** Pesanan LUNAS (paid_full, Rp1.000.000 tanpa biaya admin) dengan order_id = uuid, seperti hasil checkout. */
function audOrder(array $atribut = []): PesanProgram
{
    // fresh(): uuid/order_id dibaca ulang dari database sebagai string (setelah create masih objek Uuid)
    return PesanProgram::factory()->create($atribut + [
        'status' => 'paid_full',
        'harga' => 1000000,
        'admin_fee' => 0,
        'total_tagihan' => 1000000,
        'total_dibayar' => 1000000,
        'paid_at' => now()->subDays(5),
    ])->fresh();
}

/** Lunas lama yang tidak punya order_id sama sekali (ditandai lunas manual). */
function audOrderTanpaOrderId(array $atribut = []): PesanProgram
{
    $order = audOrder($atribut);
    DB::table('pesan_programs')->where('id', $order->id)->update(['order_id' => null]);

    return $order->fresh();
}

/** Respons Midtrans: uang masuk, nominal cocok dengan tagihan default (Rp1.000.000, tanpa biaya admin). */
function audSettlement(array $ubah = []): array
{
    return $ubah + [
        'transaction_status' => 'settlement', 'fraud_status' => 'accept',
        'gross_amount' => '1000000.00', 'payment_type' => 'qris',
        'settlement_time' => '2026-12-05 10:00:00',
    ];
}

/**
 * Palsukan API Midtrans. $peta: order_id => array transaksi | null (404) | Throwable. Order yang tidak ada di peta
 * menghasilkan LogicException (terbaca sebagai GAGAL_CEK, jadi tes yang lupa mendaftarkannya gagal pada kategorinya).
 *
 * @return ArrayObject daftar order_id yang ditanyakan ke Midtrans, berurutan
 */
function audFake(array $peta): ArrayObject
{
    $panggilan = new ArrayObject;

    test()->partialMock(MidtransPaymentService::class, function (MockInterface $mock) use ($peta, $panggilan) {
        $mock->shouldReceive('fetchStatus')->andReturnUsing(function (string $orderId) use ($peta, $panggilan) {
            $panggilan[] = $orderId;

            $jawaban = array_key_exists($orderId, $peta)
                ? $peta[$orderId]
                : new LogicException('Midtrans ditanya soal order tak terduga: '.$orderId);

            if ($jawaban instanceof Throwable) {
                throw $jawaban;
            }

            return $jawaban === null ? null : (object) $jawaban;
        });
    });

    return $panggilan;
}

/** Midtrans TIDAK BOLEH ditanya sama sekali. */
function audLarangMidtrans(): void
{
    test()->partialMock(MidtransPaymentService::class, function (MockInterface $mock) {
        $mock->shouldNotReceive('fetchStatus');
    });
}

/** Baris ringkasan berformat "label" (25 lebar) + jumlah (6 lebar, rata kanan), seperti contoh di dokumen tugas. */
function audKolom(string $label, int $jumlah): string
{
    return str_pad($label, 25).str_pad((string) $jumlah, 6, ' ', STR_PAD_LEFT);
}

/** @return array{0: int, 1: string} exit code dan keluaran layar */
function audJalankan(array $opsi = []): array
{
    // Artisan::call() tidak cocok di tes: RefreshDatabase memasang tiruan OutputStyle di container sehingga keluaran
    // command tidak sampai ke buffer (lihat BackfillPembayaranTest). Command dijalankan langsung dengan OutputStyle sendiri.
    $perintah = app(AuditPaidOrders::class);
    $perintah->setLaravel(app());

    $buffer = new BufferedOutput;
    $kode = $perintah->run(new ArrayInput($opsi), new OutputStyle(new ArrayInput([]), $buffer));

    return [$kode, $buffer->fetch()];
}

/** @return list<string> path berkas laporan di disk local, terurut */
function audBerkas(): array
{
    $berkas = Storage::disk('local')->files('audit');
    sort($berkas);

    return $berkas;
}

/** @return array{header: list<string>, baris: list<array<string, string>>, mentah: string} */
function audBaca(string $path): array
{
    $isi = Storage::disk('local')->get($path);
    $bersih = str_starts_with($isi, "\xEF\xBB\xBF") ? substr($isi, 3) : $isi;

    $handle = fopen('php://temp', 'r+');
    fwrite($handle, $bersih);
    rewind($handle);

    $header = fgetcsv($handle, 0, ';', '"', '');
    $baris = [];
    while (($b = fgetcsv($handle, 0, ';', '"', '')) !== false) {
        if ($b === [null]) {
            continue;
        }
        $baris[] = array_combine($header, $b);
    }
    fclose($handle);

    return ['header' => $header, 'baris' => $baris, 'mentah' => $isi];
}

/** Baris berkas utama (semua kategori kecuali OK). */
function audUtama(): array
{
    $utama = collect(audBerkas())->first(fn ($p) => ! str_ends_with($p, '-ok.csv'));

    return $utama === null ? [] : audBaca($utama)['baris'];
}

/** Baris berkas OK (--sertakan-ok). */
function audOk(): array
{
    $ok = collect(audBerkas())->first(fn ($p) => str_ends_with($p, '-ok.csv'));

    return $ok === null ? [] : audBaca($ok)['baris'];
}

/** Baris CSV pesanan tertentu (dicari di berkas utama lalu berkas OK), atau null. */
function audCari(int $id): ?array
{
    return collect(array_merge(audUtama(), audOk()))->firstWhere('id', (string) $id);
}

/** Seluruh isi semua tabel (kecuali migrations), untuk membandingkan sebelum dan sesudah command. */
function audSnapshot(): array
{
    $hasil = [];

    foreach (Schema::getTableListing() as $tabel) {
        $nama = str_contains($tabel, '.') ? substr($tabel, strrpos($tabel, '.') + 1) : $tabel;

        if ($nama === 'migrations') {
            continue;
        }

        $hasil[$nama] = DB::table($nama)->orderBy(Schema::hasColumn($nama, 'id') ? 'id' : Schema::getColumnListing($nama)[0])
            ->get()->map(fn ($b) => (array) $b)->all();
    }

    return $hasil;
}

/** Program berbayar + jadwal terbuka untuk pendaftaran lewat CreateRegistration. */
function audProgramTerbuka(): array
{
    $program = Program::create([
        'title' => 'Program Audit DP', 'slug' => 'program-audit-dp', 'link' => 'program-audit-dp',
        'harga' => 1500000, 'harga_dp' => 500000, 'content' => 'c', 'image' => 'i.jpg', 'rundown' => 'r.jpg', 'status' => 'active',
    ]);
    $jadwal = ProgramSchedule::create([
        'program_id' => $program->id, 'start_time' => '2027-03-15 08:00:00', 'end_time' => '2027-03-16 16:00:00',
        'quota' => 10, 'status' => 'open',
    ]);

    return [$program, $jadwal];
}

// ---------------------------------------------------------------------------------------------------------------------
// Test 1: setiap kategori dihasilkan dari skenario yang sesuai
// ---------------------------------------------------------------------------------------------------------------------

dataset('audit kategori', [
    'OK: settlement' => ['OK', audSettlement()],
    'OK: capture fraud accept' => ['OK', audSettlement(['transaction_status' => 'capture', 'payment_type' => 'credit_card'])],
    'OK: capture tanpa fraud_status' => ['OK', ['transaction_status' => 'capture', 'gross_amount' => '1000000.00']],
    'NOMINAL_BEDA: gross lebih besar' => ['NOMINAL_BEDA', audSettlement(['gross_amount' => '1500000.00'])],
    'NOMINAL_BEDA: gross lebih kecil' => ['NOMINAL_BEDA', audSettlement(['gross_amount' => '999999'])],
    'BELUM_DIBAYAR: pending' => ['BELUM_DIBAYAR_DI_MIDTRANS', audSettlement(['transaction_status' => 'pending'])],
    'BELUM_DIBAYAR: expire' => ['BELUM_DIBAYAR_DI_MIDTRANS', audSettlement(['transaction_status' => 'expire'])],
    'BELUM_DIBAYAR: cancel' => ['BELUM_DIBAYAR_DI_MIDTRANS', audSettlement(['transaction_status' => 'cancel'])],
    'BELUM_DIBAYAR: deny' => ['BELUM_DIBAYAR_DI_MIDTRANS', audSettlement(['transaction_status' => 'deny'])],
    'BELUM_DIBAYAR: failure' => ['BELUM_DIBAYAR_DI_MIDTRANS', audSettlement(['transaction_status' => 'failure'])],
    'BELUM_DIBAYAR: authorize' => ['BELUM_DIBAYAR_DI_MIDTRANS', audSettlement(['transaction_status' => 'authorize'])],
    'BELUM_DIBAYAR: capture fraud challenge' => ['BELUM_DIBAYAR_DI_MIDTRANS', audSettlement(['transaction_status' => 'capture', 'fraud_status' => 'challenge'])],
    'TIDAK_ADA: 404' => ['TIDAK_ADA_DI_MIDTRANS', null],
    'REFUND: refund' => ['REFUND', audSettlement(['transaction_status' => 'refund'])],
    'REFUND: partial_refund' => ['REFUND', audSettlement(['transaction_status' => 'partial_refund'])],
    'REFUND: chargeback' => ['REFUND', audSettlement(['transaction_status' => 'chargeback'])],
    'REFUND: partial_chargeback' => ['REFUND', audSettlement(['transaction_status' => 'partial_chargeback'])],
    'GAGAL_CEK: exception' => ['GAGAL_CEK', 'exception'],
    'GAGAL_CEK: transaction_status kosong' => ['GAGAL_CEK', ['gross_amount' => '1000000.00']],
    'GAGAL_CEK: transaction_status tak dikenal' => ['GAGAL_CEK', audSettlement(['transaction_status' => 'status-aneh'])],
    'GAGAL_CEK: gross_amount tak terbaca' => ['GAGAL_CEK', ['transaction_status' => 'settlement', 'fraud_status' => 'accept']],
]);

it('menghasilkan kategori yang sesuai dari respons Midtrans', function (string $kategori, mixed $respon) {
    $order = audOrder();
    audFake([$order->order_id => $respon === 'exception' ? new RuntimeException('Koneksi ke Midtrans terputus') : $respon]);

    [$kode] = audJalankan(['--sertakan-ok' => true]);

    $baris = audCari($order->id);

    expect($kode)->toBe(0)
        ->and($baris)->not->toBeNull()
        ->and($baris['kategori'])->toBe($kategori)
        // OK hanya ada di berkas OK; kategori lain hanya di berkas utama
        ->and(collect(audUtama())->pluck('kategori')->contains('OK'))->toBeFalse()
        ->and(count(audOk()))->toBe($kategori === 'OK' ? 1 : 0);
})->with('audit kategori');

it('TANPA_ORDER_ID: order_id kosong, Midtrans tidak ditanya', function () {
    $order = audOrderTanpaOrderId();
    audLarangMidtrans();

    [$kode, $keluaran] = audJalankan();

    expect($kode)->toBe(0)
        ->and(audCari($order->id)['kategori'])->toBe('TANPA_ORDER_ID')
        ->and($keluaran)->toMatch('/^TANPA_ORDER_ID\s+1\s+Rp\s+1\.000\.000$/m');
});

it('mencatat status dan nominal Midtrans pada baris CSV non-OK', function () {
    $order = audOrder();
    audFake([$order->order_id => audSettlement(['gross_amount' => '1500000.00', 'payment_type' => 'bank_transfer', 'settlement_time' => '2026-12-05 10:11:12'])]);

    audJalankan();

    $baris = audCari($order->id);

    expect($baris['kategori'])->toBe('NOMINAL_BEDA')
        ->and($baris['midtrans_status'])->toBe('settlement')
        ->and($baris['midtrans_gross'])->toBe('1500000')
        ->and($baris['midtrans_tipe'])->toBe('bank_transfer')
        ->and($baris['midtrans_waktu'])->toBe('2026-12-05 10:11:12')
        ->and($baris['tagihan'])->toBe('1000000')
        ->and($baris['catatan'])->toContain('1.500.000')->and($baris['catatan'])->toContain('1.000.000')
        ->and($baris['order_id'])->toBe($order->order_id)
        ->and($baris['uuid'])->toBe($order->uuid);
});

it('ringkasan layar: urutan, hitungan, nilai Rp rata, gratis dan manual dilewati, ulangi --mulai-id', function () {
    $ok1 = audOrder(['created_at' => '2026-12-01 09:00:00']);
    $ok2 = audOrder(['created_at' => '2026-12-02 09:00:00']);
    $beda = audOrder(['created_at' => '2026-12-03 09:00:00']);
    $belum = audOrder(['created_at' => '2026-12-04 09:00:00']);
    $tidakAda = audOrder(['created_at' => '2026-12-05 09:00:00']);
    $tanpa = audOrderTanpaOrderId(['created_at' => '2026-12-06 09:00:00']);
    $refund = audOrder(['created_at' => '2026-12-07 09:00:00']);
    $gagal = audOrder(['created_at' => '2026-12-13 09:00:00']);
    audOrder(['payment_type' => 'free', 'harga' => 0, 'total_tagihan' => 0]);
    audOrder(['payment_type' => 'manual']);
    audOrder(['payment_type' => 'manual']);

    audFake([
        $ok1->order_id => audSettlement(),
        $ok2->order_id => audSettlement(),
        $beda->order_id => audSettlement(['gross_amount' => '1500000.00']),
        $belum->order_id => audSettlement(['transaction_status' => 'pending']),
        $tidakAda->order_id => null,
        $refund->order_id => audSettlement(['transaction_status' => 'refund']),
        $gagal->order_id => new RuntimeException('timeout'),
    ]);

    [$kode, $keluaran] = audJalankan();

    expect($kode)->toBe(0)
        ->and($keluaran)->toContain('Lingkungan Midtrans: PRODUKSI')
        ->and($keluaran)->toContain('Dicek: 8 pesanan lunas (dari 2026-12-01 s.d. 2026-12-13)')
        ->and($keluaran)->toContain(audKolom('OK', 2).'   Rp 2.000.000')
        ->and($keluaran)->toContain(audKolom('NOMINAL_BEDA', 1).'   Rp 1.000.000')
        ->and($keluaran)->toContain(audKolom('GAGAL_CEK', 1).'   (ulangi: --mulai-id='.$gagal->id.')')
        ->and($keluaran)->toContain(audKolom('Gratis dilewati', 1))
        ->and($keluaran)->toContain(audKolom('Manual dilewati', 2))
        ->and($keluaran)->toContain('File: storage/')
        ->and($keluaran)->toContain('audit/audit-paid-202612131530.csv')
        ->and($keluaran)->not->toContain('BELUM_DICEK');

    // Baris kategori berurutan sesuai dokumen dan lebarnya sama (rata)
    $baris = collect(explode("\n", $keluaran))->filter(fn ($b) => preg_match('/^(OK|NOMINAL_BEDA|BELUM_DIBAYAR_DI_MIDTRANS|TIDAK_ADA_DI_MIDTRANS|TANPA_ORDER_ID|REFUND)\s/', $b))->values();
    expect($baris->map(fn ($b) => strtok($b, ' '))->all())->toBe(['OK', 'NOMINAL_BEDA', 'BELUM_DIBAYAR_DI_MIDTRANS', 'TIDAK_ADA_DI_MIDTRANS', 'TANPA_ORDER_ID', 'REFUND'])
        ->and($baris->map(fn ($b) => strlen($b))->unique()->count())->toBe(1);
});

// ---------------------------------------------------------------------------------------------------------------------
// Test 2: paid_dp
// ---------------------------------------------------------------------------------------------------------------------

it('paid_dp: gross_amount = nominal DP + biaya admin menjadi OK, gross = harga penuh menjadi NOMINAL_BEDA', function () {
    // harga menyimpan NOMINAL DP (transaksi Midtrans pertama); tagihan = DP + biaya admin = Rp504.440
    $dpSah = audOrder(['status' => 'paid_dp', 'harga' => 500000, 'admin_fee' => 4440, 'total_tagihan' => 1500000, 'total_dibayar' => 500000]);
    $dpPenuh = audOrder(['status' => 'paid_dp', 'harga' => 500000, 'admin_fee' => 4440, 'total_tagihan' => 1500000, 'total_dibayar' => 500000]);
    $dpLegacy = audOrder(['status' => 'dp', 'harga' => 500000, 'admin_fee' => 4440, 'total_tagihan' => null]);

    audFake([
        $dpSah->order_id => audSettlement(['gross_amount' => '504440.00']),
        $dpPenuh->order_id => audSettlement(['gross_amount' => '1504440.00']),
        $dpLegacy->order_id => audSettlement(['gross_amount' => '504440.00']),
    ]);

    audJalankan(['--sertakan-ok' => true]);

    expect(audCari($dpSah->id)['kategori'])->toBe('OK')
        ->and(audCari($dpSah->id)['tagihan'])->toBe('504440')
        ->and(audCari($dpPenuh->id)['kategori'])->toBe('NOMINAL_BEDA')
        ->and(audCari($dpPenuh->id)['catatan'])->toContain('1.504.440')->and(audCari($dpPenuh->id)['catatan'])->toContain('504.440')
        ->and(audCari($dpLegacy->id)['kategori'])->toBe('OK');
});

it('rumus tagihan satu sumber: tagihanMidtrans dipakai command dan sama dengan nominal Snap pesanan DP dari checkout nyata', function () {
    F::siapkanPeran();
    [$program, $jadwal] = audProgramTerbuka();
    $data = [
        'nama' => 'Peserta DP', 'email' => 'dp@example.test', 'no_hp' => '081234567890',
        'tempat_lahir' => 'Bandung', 'tgl_lahir' => '1995-01-01', 'jenis_kelamin' => 'L', 'profesi' => 'Guru', 'instansi' => 'SMA 1',
        'alamat_ktp' => 'Jl. KTP', 'alamat_domisili' => 'Jl. Domisili', 'pendidikan' => 'S1', 'nama_sekolah' => 'UGM',
        'id_program' => $program->id, 'program_schedule_id' => $jadwal->id, 'payment_method' => 'bank_transfer', 'harga' => 'DP',
    ];

    $pendaftaran = app(CreateRegistration::class)->handle($data, null);
    $metode = new ReflectionMethod(RequestSnapToken::class, 'params');
    $params = $metode->invoke(new RequestSnapToken, $pendaftaran, $data);
    $order = $pendaftaran->order->fresh();

    // harga = nominal DP dan tagihan Midtrans = DP + biaya admin = gross_amount yang dikirim ke Snap
    expect((int) $order->harga)->toBe(500000)
        ->and(app(MidtransPaymentService::class)->tagihanMidtrans($order))->toBe((int) round($params['transaction_details']['gross_amount']))
        ->and(app(MidtransPaymentService::class)->tagihanMidtrans($order))->toBe(500000 + 4440);

    // pembulatan: persis rumus pengecekan nominal markPaid
    $pecahan = new PesanProgram(['nama' => 'x']);
    $pecahan->forceFill(['harga' => '1000000.40', 'admin_fee' => '4000.40']);
    expect(app(MidtransPaymentService::class)->tagihanMidtrans($pecahan))->toBe(1004001);
});

it('pesanan DP yang dilunasi sesudah DP Midtrans: harga dan order_id tidak berubah, audit tetap OK dan memberi catatan bagian yang tidak dibuktikan Midtrans', function () {
    $admin = F::admin();
    [$program, $jadwal] = audProgramTerbuka();
    $data = [
        'nama' => 'Peserta Pelunasan', 'email' => 'pelunasan@example.test', 'no_hp' => '081234567891',
        'tempat_lahir' => 'Bandung', 'tgl_lahir' => '1995-01-01', 'jenis_kelamin' => 'L', 'profesi' => 'Guru', 'instansi' => 'SMA 1',
        'alamat_ktp' => 'Jl. KTP', 'alamat_domisili' => 'Jl. Domisili', 'pendidikan' => 'S1', 'nama_sekolah' => 'UGM',
        'id_program' => $program->id, 'program_schedule_id' => $jadwal->id, 'payment_method' => 'bank_transfer', 'harga' => 'DP',
    ];
    $pendaftaran = app(CreateRegistration::class)->handle($data, null);
    $order = $pendaftaran->order->fresh();
    $gross = (string) (500000 + 4440);

    // DP dibayar lewat Midtrans (jalur produksi: apply), lalu admin mencatat pelunasan manual (satu-satunya jalur pelunasan)
    app(MidtransPaymentService::class)->apply($order, (object) [
        'order_id' => $order->order_id, 'transaction_status' => 'settlement', 'fraud_status' => 'accept',
        'gross_amount' => $gross.'.00', 'payment_type' => 'bank_transfer', 'settlement_time' => '2026-12-10 10:00:00',
    ]);
    $setelahDp = $order->fresh();
    expect($setelahDp->status)->toBe('paid_dp');

    F::layanan()->catat($setelahDp, ['jenis' => 'pelunasan', 'nominal' => 1000000, 'metode' => 'tunai', 'dibayar_at' => '2026-12-12 09:00:00', 'no_kwitansi' => 'KW-77', 'catatan' => 'Lunas di kantor'], $admin);
    $dilunasi = $order->fresh();

    expect($dilunasi->status)->toBe('paid_full')
        ->and((string) $dilunasi->harga)->toBe((string) $setelahDp->harga)
        ->and($dilunasi->order_id)->toBe($setelahDp->order_id)
        ->and((int) $dilunasi->total_dibayar)->toBe(1500000);

    audFake([$order->order_id => audSettlement(['gross_amount' => $gross.'.00', 'payment_type' => 'bank_transfer'])]);

    audJalankan(['--sertakan-ok' => true]);

    $baris = audCari($order->id);

    expect($baris['kategori'])->toBe('OK')
        ->and($baris['tagihan'])->toBe($gross)
        ->and($baris['catatan'])->toContain('Total tagihan Rp 1.500.000')
        ->and($baris['catatan'])->toContain('Rp 500.000')
        ->and($baris['ledger_ringkas'])->toContain('midtrans 1x Rp 500.000')
        ->and($baris['ledger_ringkas'])->toContain('manual 1x Rp 1.000.000')
        ->and($baris['ledger_ringkas'])->toContain('kwitansi')->and($baris['ledger_ringkas'])->toContain('catatan')
        ->and($baris['ledger_ringkas'])->toContain('aktif Rp 1.500.000');
});

it('catatan menyebut transaksi Midtrans lain di buku pembayaran yang tidak diaudit', function () {
    $order = audOrder();
    PembayaranPesanan::factory()->midtrans($order->order_id)->create(['pesan_program_id' => $order->id]);
    PembayaranPesanan::factory()->midtrans('trx-kedua-123')->pelunasan(500000)->create(['pesan_program_id' => $order->id]);
    audFake([$order->order_id => audSettlement(['gross_amount' => '1200000.00'])]);

    audJalankan();

    $baris = audCari($order->id);

    expect($baris['kategori'])->toBe('NOMINAL_BEDA')
        ->and($baris['catatan'])->toContain('transaksi Midtrans lain (trx-kedua-123)')
        ->and($baris['ledger_ringkas'])->toContain('midtrans 2x');
});

// ---------------------------------------------------------------------------------------------------------------------
// Test 3: read-only
// ---------------------------------------------------------------------------------------------------------------------

it('read-only: tidak ada tabel yang berubah, tidak ada pernyataan SQL tulis, dan tidak ada event model tersimpan', function () {
    $promo = PromoCode::create(['code' => 'PROMOUJI', 'name' => 'Promo Uji', 'value' => 10, 'is_percentage' => true, 'is_active' => true, 'used_count' => 0]);
    $referral = ReferralCode::create(['code' => 'REFUJI', 'name' => 'Ref Uji', 'type' => 'cashback', 'value' => 50000, 'is_percentage' => false, 'is_active' => true, 'used_count' => 0]);

    $adaPromo = audOrder(['promo_code_id' => $promo->id, 'referral_code_id' => $referral->id, 'cashback_amount' => 50000, 'created_at' => '2026-11-01 08:00:00']);
    $beda = audOrder(['created_at' => '2026-11-02 08:00:00']);
    $tanpa = audOrderTanpaOrderId(['created_at' => '2026-11-03 08:00:00']);
    $hapus = audOrder(['created_at' => '2026-11-04 08:00:00']);
    $hapus->delete();
    $dp = audOrder(['status' => 'paid_dp', 'harga' => 500000, 'admin_fee' => 4440, 'total_dibayar' => 500000, 'total_tagihan' => 1500000]);
    audOrder(['payment_type' => 'free', 'harga' => 0, 'total_tagihan' => 0]);
    audOrder(['payment_type' => 'manual']);
    audOrder(['status' => 'process_full']);

    // buku pembayaran, log aktivitas, dan sertifikat supaya semua jalur info pendukung ikut terbaca
    PembayaranPesanan::factory()->midtrans($beda->order_id)->create(['pesan_program_id' => $beda->id]);
    PembayaranPesanan::factory()->create(['pesan_program_id' => $dp->id, 'catatan' => 'Tunai di kantor']);
    $beda->forceFill(['status' => 'paid_dp'])->save();
    $beda->forceFill(['status' => 'paid_full'])->save();

    $peserta = DB::table('pesertas')->insertGetId(['nama' => 'Peserta Sertifikat', 'email' => strtoupper($beda->email), 'alamat' => 'Jl. A', 'created_at' => now(), 'updated_at' => now()]);
    $skema = DB::table('schemas')->insertGetId(['jenis' => 'x', 'nomor' => '1', 'judul' => 'Skema', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('e_sertifs')->insert(['peserta_id' => $peserta, 'program_id' => $beda->id_program, 'schema_id' => $skema, 'no_sertifikat' => 'NO-1', 'status' => 'published', 'tanggal_terbit' => '2026-12-01', 'uuid' => 'uuid-sertif-1', 'created_at' => now(), 'updated_at' => now()]);

    audFake([
        $adaPromo->order_id => audSettlement(),
        $beda->order_id => audSettlement(['gross_amount' => '1500000.00']),
        $hapus->order_id => null,
        $dp->order_id => audSettlement(['transaction_status' => 'pending']),
    ]);

    $sebelum = audSnapshot();
    expect($sebelum['pesan_programs'])->not->toBeEmpty()
        ->and($sebelum['pembayaran_pesanan'])->not->toBeEmpty()
        ->and($sebelum['activity_log'])->not->toBeEmpty()
        ->and((int) $sebelum['promo_codes'][0]['used_count'])->toBe(1);

    $pernyataan = [];
    DB::listen(function ($q) use (&$pernyataan) {
        $pernyataan[] = $q->sql;
    });
    $eventModel = [];
    Event::listen('eloquent.*', function (string $nama) use (&$eventModel) {
        $eventModel[] = $nama;
    });

    // Tiga ragam jalan: biasa, tanpa Midtrans, dan dengan berkas OK
    [$kode1] = audJalankan();
    [$kode2] = audJalankan(['--tanpa-midtrans' => true]);
    [$kode3] = audJalankan(['--sertakan-ok' => true, '--limit' => 3]);

    $tulis = array_values(array_filter($pernyataan, fn (string $sql) => preg_match('/^\s*(insert|update|delete|replace|alter|drop|create|truncate|lock|begin|commit|savepoint|release|rollback)\b/i', $sql)));
    $tersimpan = array_values(array_filter($eventModel, fn (string $e) => preg_match('/^eloquent\.(saving|saved|creating|created|updating|updated|deleting|deleted|restoring|restored|forceDeleting|forceDeleted)\b/', $e)));

    expect([$kode1, $kode2, $kode3])->toBe([0, 0, 0])
        ->and($pernyataan)->not->toBeEmpty() // command memang membaca
        ->and($tulis)->toBe([])
        ->and($tersimpan)->toBe([])
        ->and(audSnapshot())->toBe($sebelum);
});

// ---------------------------------------------------------------------------------------------------------------------
// Test 4: exception -> GAGAL_CEK
// ---------------------------------------------------------------------------------------------------------------------

it('fetchStatus melempar exception: GAGAL_CEK, command tetap selesai dengan exit code 0, ringkasan menyebut --mulai-id', function () {
    $baik = audOrder();
    $rusak1 = audOrder();
    $rusak2 = audOrder();
    audFake([
        $baik->order_id => audSettlement(),
        $rusak1->order_id => new RuntimeException('cURL error 28: timeout', 28),
        $rusak2->order_id => new Exception('Midtrans Error (401): Unauthorized'),
    ]);

    [$kode, $keluaran] = audJalankan(['--sertakan-ok' => true]);

    $baris = audCari($rusak1->id);

    expect($kode)->toBe(0)
        ->and($keluaran)->toContain(audKolom('GAGAL_CEK', 2).'   (ulangi: --mulai-id='.$rusak1->id.')')
        ->and($keluaran)->toContain('Id GAGAL_CEK: '.$rusak1->id.', '.$rusak2->id)
        ->and($baris['kategori'])->toBe('GAGAL_CEK')
        ->and($baris['catatan'])->toContain('RuntimeException')->and($baris['catatan'])->toContain('kode 28')->and($baris['catatan'])->toContain('timeout')
        ->and(audCari($rusak2->id)['kategori'])->toBe('GAGAL_CEK')
        ->and(audCari($baik->id)['kategori'])->toBe('OK');
});

it('GAGAL_CEK diulang dengan --mulai-id menghasilkan kategori sebenarnya', function () {
    $a = audOrder();
    $b = audOrder();
    audFake([$a->order_id => new RuntimeException('putus'), $b->order_id => audSettlement()]);
    audJalankan();
    expect(audCari($a->id)['kategori'])->toBe('GAGAL_CEK');

    Storage::fake('local');
    audFake([$a->order_id => audSettlement(['transaction_status' => 'expire']), $b->order_id => audSettlement()]);
    [$kode, $keluaran] = audJalankan(['--mulai-id' => $a->id]);

    expect($kode)->toBe(0)
        ->and(audCari($a->id)['kategori'])->toBe('BELUM_DIBAYAR_DI_MIDTRANS')
        ->and($keluaran)->toContain('Dicek: 2 pesanan lunas');
});

// ---------------------------------------------------------------------------------------------------------------------
// Test 5: pesanan gratis dilewati tanpa memanggil fetchStatus (dan manual)
// ---------------------------------------------------------------------------------------------------------------------

it('pesanan gratis dilewati tanpa memanggil fetchStatus dan hanya dihitung di ringkasan', function () {
    audOrder(['payment_type' => 'free', 'harga' => 0, 'admin_fee' => 0, 'total_tagihan' => 0]);
    audOrder(['payment_type' => 'free', 'harga' => 0, 'admin_fee' => 0, 'total_tagihan' => 0]);
    audLarangMidtrans();

    [$kode, $keluaran] = audJalankan();

    expect($kode)->toBe(0)
        ->and($keluaran)->toContain('Dicek: 0 pesanan lunas')
        ->and($keluaran)->toContain(audKolom('Gratis dilewati', 2))
        ->and(audUtama())->toBe([]);
});

it('payment_type free dengan tagihan lebih dari Rp0 TIDAK dilewati (mencurigakan) dan diberi catatan', function () {
    $order = audOrder(['payment_type' => 'free']);
    audFake([$order->order_id => null]);

    [, $keluaran] = audJalankan();

    expect(audCari($order->id)['kategori'])->toBe('TIDAK_ADA_DI_MIDTRANS')
        ->and(audCari($order->id)['catatan'])->toContain('payment_type free tetapi tagihan Rp 1.000.000')
        ->and($keluaran)->toContain(audKolom('Gratis dilewati', 0));
});

it('pesanan manual (payment_type manual) dilewati seperti gratis, tanpa memanggil Midtrans, dan dihitung terpisah', function () {
    audOrder(['payment_type' => 'manual']);
    audOrder(['payment_type' => 'manual', 'order_id' => null]);
    audOrder(['payment_type' => 'free', 'harga' => 0, 'total_tagihan' => 0]);
    audLarangMidtrans();

    [$kode, $keluaran] = audJalankan();

    expect($kode)->toBe(0)
        ->and($keluaran)->toContain('Dicek: 0 pesanan lunas')
        ->and($keluaran)->toContain(audKolom('Manual dilewati', 2))
        ->and($keluaran)->toContain(audKolom('Gratis dilewati', 1))
        ->and(audUtama())->toBe([]);
});

it('pesanan gratis dan manual tidak dihitung ke --limit dan tidak memicu jeda', function () {
    audOrder(['payment_type' => 'free', 'harga' => 0, 'total_tagihan' => 0]);
    audOrder(['payment_type' => 'manual']);
    $a = audOrder();
    $b = audOrder();
    $c = audOrder();
    $panggilan = audFake([$a->order_id => audSettlement(), $b->order_id => audSettlement(), $c->order_id => audSettlement()]);

    [, $keluaran] = audJalankan(['--limit' => 2]);

    expect($keluaran)->toContain('Dicek: 2 pesanan lunas')
        ->and($keluaran)->toContain(audKolom('Gratis dilewati', 1))
        ->and($keluaran)->toContain(audKolom('Manual dilewati', 1))
        ->and($panggilan->getArrayCopy())->toBe([$a->order_id, $b->order_id]);
    Sleep::assertSleptTimes(1); // dua panggilan = satu jeda di antaranya
});

// ---------------------------------------------------------------------------------------------------------------------
// Test 6: soft-deleted
// ---------------------------------------------------------------------------------------------------------------------

it('pesanan soft-deleted ikut dicek dan kolom dihapus terisi', function () {
    $aktif = audOrder();
    $terhapus = audOrder();
    $terhapus->delete();
    audFake([$aktif->order_id => audSettlement(), $terhapus->order_id => null]);

    [, $keluaran] = audJalankan(['--sertakan-ok' => true]);

    expect($keluaran)->toContain('Dicek: 2 pesanan lunas')
        ->and(audCari($terhapus->id)['kategori'])->toBe('TIDAK_ADA_DI_MIDTRANS')
        ->and(audCari($terhapus->id)['dihapus'])->toBe('2026-12-13 15:30:00')
        ->and(audCari($aktif->id)['dihapus'])->toBe('');
});

// ---------------------------------------------------------------------------------------------------------------------
// Test 7: --mulai-id, --dari, --sampai, --limit
// ---------------------------------------------------------------------------------------------------------------------

it('--mulai-id membatasi pesanan yang dicek (inklusif)', function () {
    $o = collect(range(1, 5))->map(fn () => audOrderTanpaOrderId());

    [, $keluaran] = audJalankan(['--mulai-id' => $o[2]->id]);

    expect($keluaran)->toContain('Dicek: 3 pesanan lunas')
        ->and(collect(audUtama())->pluck('id')->map(fn ($i) => (int) $i)->all())->toBe([$o[2]->id, $o[3]->id, $o[4]->id]);
});

it('--dari dan --sampai bersifat inklusif pada tanggal dibuat (sampai = akhir hari)', function () {
    $sebelum = audOrderTanpaOrderId(['created_at' => '2026-11-30 23:59:59']);
    $awal = audOrderTanpaOrderId(['created_at' => '2026-12-01 00:00:00']);
    $tengah = audOrderTanpaOrderId(['created_at' => '2026-12-05 12:00:00']);
    $akhir = audOrderTanpaOrderId(['created_at' => '2026-12-10 23:59:59']);
    $sesudah = audOrderTanpaOrderId(['created_at' => '2026-12-11 00:00:00']);

    [, $keluaran] = audJalankan(['--dari' => '2026-12-01', '--sampai' => '2026-12-10']);

    expect(collect(audUtama())->pluck('id')->map(fn ($i) => (int) $i)->all())->toBe([$awal->id, $tengah->id, $akhir->id])
        ->and($keluaran)->toContain('Dicek: 3 pesanan lunas (dari 2026-12-01 s.d. 2026-12-10)');

    Storage::fake('local');
    audJalankan(['--sampai' => '2026-11-30']);
    expect(collect(audUtama())->pluck('id')->map(fn ($i) => (int) $i)->all())->toBe([$sebelum->id]);

    Storage::fake('local');
    audJalankan(['--dari' => '2026-12-11']);
    expect(collect(audUtama())->pluck('id')->map(fn ($i) => (int) $i)->all())->toBe([$sesudah->id]);
});

it('--limit membatasi jumlah pesanan yang dicek', function () {
    $o = collect(range(1, 5))->map(fn () => audOrderTanpaOrderId());

    [, $keluaran] = audJalankan(['--limit' => 2]);

    expect($keluaran)->toContain('Dicek: 2 pesanan lunas')
        ->and(collect(audUtama())->pluck('id')->map(fn ($i) => (int) $i)->all())->toBe([$o[0]->id, $o[1]->id]);
});

it('kombinasi --mulai-id, --dari, dan --limit', function () {
    $o = collect(range(1, 6))->map(fn ($i) => audOrderTanpaOrderId(['created_at' => '2026-12-0'.$i.' 10:00:00']));

    audJalankan(['--mulai-id' => $o[1]->id, '--dari' => '2026-12-03', '--limit' => 2]);

    expect(collect(audUtama())->pluck('id')->map(fn ($i) => (int) $i)->all())->toBe([$o[2]->id, $o[3]->id]);
});

it('menelusuri lebih dari satu potongan (100 pesanan) tanpa melewatkan atau mengulang pesanan', function () {
    $program = F::program();
    PesanProgram::factory()->count(105)->create([
        'id_program' => $program->id, 'status' => 'paid_full', 'harga' => 1000000, 'admin_fee' => 0, 'total_tagihan' => 1000000,
    ]);
    DB::table('pesan_programs')->update(['order_id' => null]);

    [, $keluaran] = audJalankan();

    $id = collect(audUtama())->pluck('id')->map(fn ($i) => (int) $i);
    expect($keluaran)->toContain('Dicek: 105 pesanan lunas')
        ->and($id->count())->toBe(105)
        ->and($id->unique()->count())->toBe(105)
        ->and($id->all())->toBe($id->sort()->values()->all());

    Storage::fake('local');
    [, $lanjut] = audJalankan(['--mulai-id' => $id[100], '--limit' => 3]);
    expect($lanjut)->toContain('Dicek: 3 pesanan lunas')
        ->and(collect(audUtama())->pluck('id')->map(fn ($i) => (int) $i)->all())->toBe($id->slice(100, 3)->values()->all());
});

it('opsi tidak valid ditolak dengan pesan jelas dan exit code non-nol, tanpa berkas dan tanpa panggilan Midtrans', function (array $opsi, string $pesan) {
    audOrder();
    audLarangMidtrans();

    [$kode, $keluaran] = audJalankan($opsi);

    expect($kode)->not->toBe(0)
        ->and($keluaran)->toContain($pesan)
        ->and(audBerkas())->toBe([]);
})->with([
    'tanggal bukan tanggal' => [['--dari' => 'kemarin'], 'Opsi --dari tidak valid'],
    'tanggal tidak ada di kalender' => [['--sampai' => '2026-02-31'], 'Opsi --sampai tidak valid'],
    'format tanggal salah' => [['--dari' => '03-12-2026'], 'Gunakan format YYYY-MM-DD'],
    'dari setelah sampai' => [['--dari' => '2026-12-10', '--sampai' => '2026-12-01'], 'tidak boleh setelah --sampai'],
    'limit negatif' => [['--limit' => '-1'], 'Opsi --limit tidak valid'],
    'limit nol' => [['--limit' => '0'], 'Opsi --limit tidak valid'],
    'limit bukan angka' => [['--limit' => 'banyak'], 'Opsi --limit tidak valid'],
    'mulai-id negatif' => [['--mulai-id' => '-3'], 'Opsi --mulai-id tidak valid'],
    'jeda negatif' => [['--jeda' => '-250'], 'Opsi --jeda tidak valid'],
    'jeda pecahan' => [['--jeda' => '2.5'], 'Opsi --jeda tidak valid'],
]);

// ---------------------------------------------------------------------------------------------------------------------
// Test 8: --tanpa-midtrans
// ---------------------------------------------------------------------------------------------------------------------

it('--tanpa-midtrans: tidak ada panggilan fetchStatus, ber-order_id menjadi BELUM_DICEK, tanpa order_id tetap TANPA_ORDER_ID', function () {
    $beOrderId = audOrder();
    $tanpa = audOrderTanpaOrderId();
    audOrder(['payment_type' => 'free', 'harga' => 0, 'total_tagihan' => 0]);
    audLarangMidtrans();

    [$kode, $keluaran] = audJalankan(['--tanpa-midtrans' => true]);

    expect($kode)->toBe(0)
        ->and(audCari($beOrderId->id)['kategori'])->toBe('BELUM_DICEK')
        ->and(audCari($beOrderId->id)['midtrans_status'])->toBe('')
        ->and(audCari($tanpa->id)['kategori'])->toBe('TANPA_ORDER_ID')
        ->and($keluaran)->toContain('--tanpa-midtrans')
        ->and($keluaran)->toMatch('/^BELUM_DICEK\s+1\s+Rp\s+1\.000\.000$/m')
        ->and($keluaran)->toMatch('/^TANPA_ORDER_ID\s+1\s+Rp\s+1\.000\.000$/m')
        ->and($keluaran)->not->toContain('PERINGATAN');
    Sleep::assertNeverSlept();
});

it('BELUM_DICEK tidak muncul di ringkasan biasa bila tidak ada, dan lingkungan SANDBOX memberi peringatan tanpa memblokir', function () {
    config(['midtrans.is_production' => false]);
    $order = audOrder();
    audFake([$order->order_id => null]);

    [$kode, $keluaran] = audJalankan();

    expect($kode)->toBe(0)
        ->and($keluaran)->toContain('Lingkungan Midtrans: SANDBOX')
        ->and($keluaran)->toContain('PERINGATAN')->and($keluaran)->toContain('TIDAK_ADA_DI_MIDTRANS')
        ->and($keluaran)->not->toContain('BELUM_DICEK')
        ->and(audCari($order->id)['kategori'])->toBe('TIDAK_ADA_DI_MIDTRANS');
});

it('server key kosong diperingatkan tetapi tidak memblokir', function () {
    config(['midtrans.server_key' => '']);
    $order = audOrder();
    audFake([$order->order_id => new RuntimeException('401')]);

    [$kode, $keluaran] = audJalankan();

    expect($kode)->toBe(0)
        ->and($keluaran)->toContain('MIDTRANS_SERVER_KEY kosong')
        ->and(audCari($order->id)['kategori'])->toBe('GAGAL_CEK');
});

// ---------------------------------------------------------------------------------------------------------------------
// Test 9: berkas CSV
// ---------------------------------------------------------------------------------------------------------------------

it('menulis CSV ke storage/app/audit (disk local): header sesuai, UTF-8 BOM, pemisah titik koma, tanpa baris OK', function () {
    $ok = audOrder();
    $beda = audOrder(['nama' => 'Peserta Beda', 'email' => 'beda@example.test', 'no_hp' => '081200000001']);
    $tanpa = audOrderTanpaOrderId();
    audFake([$ok->order_id => audSettlement(), $beda->order_id => audSettlement(['gross_amount' => '2000000'])]);

    [, $keluaran] = audJalankan();

    $berkas = audBerkas();
    expect($berkas)->toBe(['audit/audit-paid-202612131530.csv']);

    $csv = audBaca($berkas[0]);

    expect($csv['header'])->toBe([
        'id', 'uuid', 'dibuat', 'paid_at', 'dihapus', 'nama', 'email', 'telepon', 'program', 'status', 'harga', 'admin_fee',
        'tagihan', 'order_id', 'kategori', 'midtrans_status', 'midtrans_gross', 'midtrans_tipe', 'midtrans_waktu',
        'ledger_ringkas', 'kode_promo', 'kode_referral', 'cashback_dihitung', 'lms_enrolled', 'sertifikat_terbit', 'catatan',
    ])
        ->and($csv['header'])->toBe(AuditPaidOrders::KOLOM_CSV)
        ->and(str_starts_with($csv['mentah'], "\xEF\xBB\xBF"))->toBeTrue()
        ->and(explode("\n", substr($csv['mentah'], 3))[0])->toStartWith('id;uuid;dibuat;')
        ->and(collect($csv['baris'])->pluck('id')->map(fn ($i) => (int) $i)->all())->toBe([$beda->id, $tanpa->id])
        ->and(collect($csv['baris'])->pluck('kategori')->all())->toBe(['NOMINAL_BEDA', 'TANPA_ORDER_ID'])
        ->and($csv['baris'][0]['nama'])->toBe('Peserta Beda')
        ->and($csv['baris'][0]['email'])->toBe('beda@example.test')
        ->and($csv['baris'][0]['telepon'])->toBe('081200000001')
        ->and($csv['baris'][0]['status'])->toBe('paid_full')
        ->and($csv['baris'][0]['dibuat'])->toBe('2026-12-13 15:30:00')
        ->and($csv['baris'][0]['paid_at'])->toBe('2026-12-08 15:30:00')
        ->and($csv['baris'][0]['harga'])->toBe('1000000')
        ->and($csv['baris'][0]['admin_fee'])->toBe('0')
        ->and($keluaran)->toContain('storage/')->and($keluaran)->toContain('audit/audit-paid-202612131530.csv')
        // berkas privat (disk local), bukan public
        ->and(Storage::disk('public')->exists('audit/audit-paid-202612131530.csv'))->toBeFalse()
        ->and(Storage::disk('local')->exists('audit/audit-paid-202612131530.csv'))->toBeTrue();
});

it('--sertakan-ok menulis baris OK ke berkas terpisah -ok.csv', function () {
    $ok = audOrder();
    $beda = audOrder();
    audFake([$ok->order_id => audSettlement(), $beda->order_id => audSettlement(['gross_amount' => '2000000'])]);

    [, $keluaran] = audJalankan(['--sertakan-ok' => true]);

    expect(audBerkas())->toBe(['audit/audit-paid-202612131530-ok.csv', 'audit/audit-paid-202612131530.csv'])
        ->and(collect(audOk())->pluck('id')->map(fn ($i) => (int) $i)->all())->toBe([$ok->id])
        ->and(collect(audUtama())->pluck('id')->map(fn ($i) => (int) $i)->all())->toBe([$beda->id])
        ->and(audBaca('audit/audit-paid-202612131530-ok.csv')['header'])->toBe(AuditPaidOrders::KOLOM_CSV)
        ->and($keluaran)->toContain('File OK:');
});

it('tanpa --sertakan-ok tidak ada berkas OK', function () {
    $ok = audOrder();
    audFake([$ok->order_id => audSettlement()]);

    audJalankan();

    expect(audBerkas())->toBe(['audit/audit-paid-202612131530.csv'])->and(audUtama())->toBe([]);
});

it('berkas yang sudah ada tidak ditimpa: jalan berulang dalam menit yang sama memberi akhiran detik lalu penghitung', function () {
    $order = audOrderTanpaOrderId();

    audJalankan(['--sertakan-ok' => true]);
    $isiPertama = Storage::disk('local')->get('audit/audit-paid-202612131530.csv');

    audJalankan(['--sertakan-ok' => true]);
    audJalankan(['--sertakan-ok' => true]);

    expect(audBerkas())->toBe([
        'audit/audit-paid-202612131530-ok.csv',
        'audit/audit-paid-202612131530.csv',
        'audit/audit-paid-20261213153000-2-ok.csv',
        'audit/audit-paid-20261213153000-2.csv',
        'audit/audit-paid-20261213153000-ok.csv',
        'audit/audit-paid-20261213153000.csv',
    ])->and(Storage::disk('local')->get('audit/audit-paid-202612131530.csv'))->toBe($isiPertama)
        ->and(audBaca('audit/audit-paid-20261213153000-2.csv')['baris'][0]['id'])->toBe((string) $order->id);
});

it('sel CSV dinetralkan dari injeksi rumus dan karakter kontrol dibuang', function () {
    $program = Program::create(['title' => '@SUM(1+1)', 'harga' => 1000000, 'content' => 'x', 'status' => 'active']);
    $order = audOrderTanpaOrderId([
        'id_program' => $program->id,
        'nama' => '=HYPERLINK("http://jahat.test";"klik")',
        'email' => '+cmd@jahat.test',
        'no_hp' => '+62 812-3456-7890',
    ]);
    $tab = audOrderTanpaOrderId(['nama' => "\t=1+1", 'email' => '-2+3@jahat.test']);
    $baris = audOrderTanpaOrderId(['nama' => "Nama\nBerbaris;Tiga", 'email' => 'normal@example.test']);

    audJalankan();

    $a = audCari($order->id);
    $b = audCari($tab->id);
    $c = audCari($baris->id);

    expect($a['nama'])->toBe("'=HYPERLINK(\"http://jahat.test\";\"klik\")")
        ->and($a['email'])->toBe("'+cmd@jahat.test")
        ->and($a['telepon'])->toBe('+62 812-3456-7890') // nomor telepon wajar tidak diberi apostrof
        ->and($a['program'])->toBe("'@SUM(1+1)")
        ->and($b['nama'])->toBe("'=1+1")
        ->and($b['email'])->toBe("'-2+3@jahat.test")
        ->and($c['nama'])->toBe('Nama Berbaris;Tiga');
});

it('info pendukung: kode promo/referral, cashback, LMS, sertifikat terbit, buku pembayaran, dan log aktivitas masuk ke baris CSV', function () {
    $promo = PromoCode::create(['code' => 'PROMOUJI', 'name' => 'Promo Uji', 'value' => 10, 'is_percentage' => true, 'is_active' => true]);
    $referral = ReferralCode::create(['code' => 'REFUJI', 'name' => 'Ref Uji', 'type' => 'cashback', 'value' => 50000, 'is_percentage' => false, 'is_active' => true]);

    $order = audOrderTanpaOrderId([
        'email' => 'Peserta.Sertifikat@Example.test',
        'promo_code_id' => $promo->id, 'referral_code_id' => $referral->id,
        'cashback_amount' => 50000, 'cashback_transferred' => true, 'cashback_transferred_at' => '2026-12-09 10:00:00',
        'lms_enrolled_at' => '2026-12-02 08:00:00',
    ]);
    $tanpaInfo = audOrderTanpaOrderId();

    PembayaranPesanan::factory()->create(['pesan_program_id' => $order->id, 'no_kwitansi' => 'KW-1', 'catatan' => 'Tunai di kantor']);
    PembayaranPesanan::factory()->migrasi()->dp(300000)->create(['pesan_program_id' => $order->id, 'dibatalkan_at' => now()]);
    $order->forceFill(['status' => 'paid_dp'])->save();
    $order->forceFill(['status' => 'paid_full'])->save();

    $peserta = DB::table('pesertas')->insertGetId(['nama' => 'X', 'email' => 'peserta.sertifikat@example.test', 'alamat' => 'Jl. A', 'created_at' => now(), 'updated_at' => now()]);
    $skema = DB::table('schemas')->insertGetId(['jenis' => 'x', 'nomor' => '1', 'judul' => 'Skema', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('e_sertifs')->insert(['peserta_id' => $peserta, 'program_id' => $order->id_program, 'schema_id' => $skema, 'no_sertifikat' => 'NO-1', 'status' => 'published', 'tanggal_terbit' => '2026-12-01', 'uuid' => 'uuid-sertif-1', 'created_at' => now(), 'updated_at' => now()]);
    // sertifikat draft atau program lain tidak dianggap "terbit untuk program ini"
    DB::table('e_sertifs')->insert(['peserta_id' => $peserta, 'program_id' => $order->id_program, 'schema_id' => $skema, 'no_sertifikat' => 'NO-2', 'status' => 'draft', 'tanggal_terbit' => '2026-12-01', 'uuid' => 'uuid-sertif-2', 'created_at' => now(), 'updated_at' => now()]);

    audJalankan();

    $baris = audCari($order->id);

    expect($baris['kode_promo'])->toStartWith('PROMOUJI (kuota ')
        ->and($baris['kode_referral'])->toStartWith('REFUJI (kuota ')
        ->and($baris['cashback_dihitung'])->toBe('50000 (sudah ditransfer 2026-12-09 10:00:00)')
        ->and($baris['lms_enrolled'])->toBe('2026-12-02 08:00:00')
        ->and($baris['sertifikat_terbit'])->toBe('ya (program ini)')
        ->and($baris['ledger_ringkas'])->toContain('manual 1x Rp 1.000.000 (jenis penuh; metode tunai; kwitansi; catatan)')
        ->and($baris['ledger_ringkas'])->toContain('aktif Rp 1.000.000')
        ->and($baris['ledger_ringkas'])->toContain('void 1x')
        ->and($baris['catatan'])->toContain('Log aktivitas: pembayaran created 2x')
        ->and($baris['catatan'])->toContain('pesanan updated 2x')
        ->and($baris['catatan'])->toContain('status paid_dp -> paid_full oleh sistem');

    $kosong = audCari($tanpaInfo->id);
    expect($kosong['kode_promo'])->toBe('')->and($kosong['kode_referral'])->toBe('')->and($kosong['cashback_dihitung'])->toBe('')
        ->and($kosong['lms_enrolled'])->toBe('')->and($kosong['sertifikat_terbit'])->toBe('tidak')
        ->and($kosong['ledger_ringkas'])->toBe('tidak ada baris pembayaran');
});

// ---------------------------------------------------------------------------------------------------------------------
// Test 10: pending dan canceled tidak ikut
// ---------------------------------------------------------------------------------------------------------------------

it('pesanan pending (process_full/process_dp) dan canceled tidak dicek; status lunas lama (dp, full) ikut', function () {
    $paidFull = audOrderTanpaOrderId();
    $paidDp = audOrderTanpaOrderId(['status' => 'paid_dp']);
    $dpLama = audOrderTanpaOrderId(['status' => 'dp']);
    $fullLama = audOrderTanpaOrderId(['status' => 'full']);
    audOrderTanpaOrderId(['status' => 'process_full']);
    audOrderTanpaOrderId(['status' => 'process_dp']);
    audOrderTanpaOrderId(['status' => 'canceled']);
    audLarangMidtrans();

    [, $keluaran] = audJalankan();

    expect($keluaran)->toContain('Dicek: 4 pesanan lunas')
        ->and(collect(audUtama())->pluck('id')->map(fn ($i) => (int) $i)->all())->toBe([$paidFull->id, $paidDp->id, $dpLama->id, $fullLama->id])
        ->and(collect(audUtama())->pluck('status')->all())->toBe(['paid_full', 'paid_dp', 'dp', 'full']);
});

// ---------------------------------------------------------------------------------------------------------------------
// Tambahan: jeda, keamanan keluaran, jumlah query
// ---------------------------------------------------------------------------------------------------------------------

it('jeda --jeda ms hanya di antara panggilan Midtrans', function () {
    $a = audOrder();
    $b = audOrder();
    $c = audOrder();
    audOrder(['payment_type' => 'free', 'harga' => 0, 'total_tagihan' => 0]);
    audOrderTanpaOrderId();
    audFake([$a->order_id => audSettlement(), $b->order_id => null, $c->order_id => new RuntimeException('putus')]);

    audJalankan();

    // 3 panggilan Midtrans (termasuk yang gagal) = 2 jeda 250 ms; gratis dan tanpa order_id tidak memanggil
    Sleep::assertSleptTimes(2);
    Sleep::assertSlept(fn ($d) => (int) $d->totalMilliseconds === 250, 2);
});

it('jeda mengikuti opsi dan 0 berarti tanpa jeda', function () {
    $a = audOrder();
    $b = audOrder();
    audFake([$a->order_id => audSettlement(), $b->order_id => audSettlement()]);

    audJalankan(['--jeda' => 1500]);
    Sleep::assertSleptTimes(1);
    Sleep::assertSlept(fn ($d) => (int) $d->totalMilliseconds === 1500, 1);

    Sleep::fake();
    audJalankan(['--jeda' => 0]);
    Sleep::assertNeverSlept();
});

it('layar dan laravel.log tidak memuat nama, email, atau telepon', function () {
    $path = tempnam(sys_get_temp_dir(), 'aud-log-');
    $nama = 'aud'.uniqid();
    config(['logging.default' => $nama, 'logging.channels.'.$nama => ['driver' => 'single', 'path' => $path, 'level' => 'debug']]);
    $this->berkasLog = $path;

    $rahasia = ['Budi Santoso Rahasia', 'budi.rahasia@example.test', '081299990000'];
    $a = audOrder(['nama' => $rahasia[0], 'email' => $rahasia[1], 'no_hp' => $rahasia[2]]);
    $b = audOrder(['nama' => $rahasia[0], 'email' => $rahasia[1], 'no_hp' => $rahasia[2]]);
    audOrderTanpaOrderId(['nama' => $rahasia[0], 'email' => $rahasia[1], 'no_hp' => $rahasia[2]]);
    audFake([
        $a->order_id => new RuntimeException('Gagal untuk '.$rahasia[1]), // pesan exception tidak boleh tembus ke layar/log
        $b->order_id => null,
    ]);

    [, $keluaran] = audJalankan();

    $log = (string) file_get_contents($path);

    expect($log)->toContain('payments:audit-paid selesai')
        ->and($log)->toContain('RuntimeException')
        ->and($log)->toContain((string) $a->id);

    foreach ($rahasia as $nilai) {
        expect($keluaran)->not->toContain($nilai)->and($log)->not->toContain($nilai);
    }
});

it('jumlah query tetap terhadap jumlah pesanan dalam satu potongan (tanpa N+1)', function () {
    $promo = PromoCode::create(['code' => 'PROMOUJI', 'name' => 'Promo Uji', 'value' => 10, 'is_percentage' => true, 'is_active' => true]);
    $referral = ReferralCode::create(['code' => 'REFUJI', 'name' => 'Ref Uji', 'type' => 'cashback', 'value' => 50000, 'is_percentage' => false, 'is_active' => true]);
    $peserta = DB::table('pesertas')->insertGetId(['nama' => 'X', 'email' => 'x@example.test', 'alamat' => 'Jl. A', 'created_at' => now(), 'updated_at' => now()]);

    $buat = function (int $jumlah) use ($promo, $referral) {
        $peta = [];
        for ($i = 0; $i < $jumlah; $i++) {
            $order = audOrder(['promo_code_id' => $promo->id, 'referral_code_id' => $referral->id, 'email' => 'x@example.test']);
            PembayaranPesanan::factory()->create(['pesan_program_id' => $order->id]);
            $peta[$order->order_id] = audSettlement(['gross_amount' => '1200000']);
        }

        return $peta;
    };
    $hitung = function (array $peta) {
        audFake($peta);
        DB::flushQueryLog();
        DB::enableQueryLog();
        audJalankan();
        $jumlah = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $jumlah;
    };

    $sedikit = $hitung($buat(2));
    PesanProgram::query()->update(['status' => 'canceled']); // keluarkan pesanan putaran pertama dari penelusuran
    $banyak = $hitung($buat(40));

    expect($sedikit)->toBeGreaterThan(5)
        ->and($banyak)->toBe($sedikit);
});

it('tidak memanggil sync/apply/catat dan hanya fetchStatus pada service Midtrans', function () {
    $order = audOrder();
    $panggilan = [];

    $this->partialMock(MidtransPaymentService::class, function (MockInterface $mock) use (&$panggilan) {
        $mock->shouldReceive('fetchStatus')->andReturnUsing(function ($id) use (&$panggilan) {
            $panggilan[] = $id;

            return (object) audSettlement();
        });
        $mock->shouldNotReceive('sync');
        $mock->shouldNotReceive('apply');
        $mock->shouldNotReceive('countCodeUsage');
    });

    audJalankan();

    expect($panggilan)->toBe([$order->order_id]);
});

// ---------------------------------------------------------------------------------------------------------------------
// Ketahanan terhadap respons Midtrans yang bentuknya tak lazim dan batas tanggal
// ---------------------------------------------------------------------------------------------------------------------

dataset('audit respons bukan teks', [
    'transaction_status array' => [audSettlement(['transaction_status' => ['settlement']]), 'transaction_status', ''],
    'transaction_status objek' => [audSettlement(['transaction_status' => (object) ['a' => 1]]), 'transaction_status', ''],
    'fraud_status array pada settlement' => [audSettlement(['fraud_status' => ['accept']]), 'fraud_status', 'settlement'],
    'fraud_status objek pada capture' => [audSettlement(['transaction_status' => 'capture', 'fraud_status' => (object) ['a' => 1]]), 'fraud_status', 'capture'],
]);

it('respons Midtrans dengan status/fraud_status bukan teks menjadi GAGAL_CEK, command tidak berhenti dan pesanan sesudahnya tetap dicek', function (array $respon, string $kolom, string $statusTerbaca) {
    $sebelum = audOrder();
    $aneh = audOrder();
    $sesudah = audOrder();
    $panggilan = audFake([
        $sebelum->order_id => audSettlement(['gross_amount' => '1500000.00']),
        $aneh->order_id => $respon,
        $sesudah->order_id => audSettlement(['gross_amount' => '1500000.00']),
    ]);

    [$kode, $keluaran] = audJalankan();

    $baris = audCari($aneh->id);

    expect($kode)->toBe(0)
        ->and($baris['kategori'])->toBe('GAGAL_CEK')
        ->and($baris['catatan'])->toContain($kolom)->and($baris['catatan'])->toContain('tidak bisa dinilai')
        ->and($baris['midtrans_status'])->toBe($statusTerbaca)
        ->and($keluaran)->toContain(audKolom('GAGAL_CEK', 1).'   (ulangi: --mulai-id='.$aneh->id.')')
        ->and($keluaran)->toContain(audKolom('NOMINAL_BEDA', 2).'   Rp 2.000.000')
        ->and($panggilan->getArrayCopy())->toBe([$sebelum->order_id, $aneh->order_id, $sesudah->order_id])
        ->and(audCari($sesudah->id)['kategori'])->toBe('NOMINAL_BEDA');
})->with('audit respons bukan teks');

it('payment_type dan settlement_time bukan teks hanya dikosongkan di CSV, kategori tetap dari status dan nominal', function () {
    $a = audOrder();
    $b = audOrder();
    audFake([
        $a->order_id => audSettlement(['gross_amount' => '1500000.00', 'payment_type' => ['qris'], 'settlement_time' => ['2026-12-05']]),
        // settlement_time tak terbaca: dipakai transaction_time yang terbaca
        $b->order_id => audSettlement(['gross_amount' => '1500000.00', 'payment_type' => (object) ['x' => 1], 'settlement_time' => (object) ['y' => 2], 'transaction_time' => '2026-12-04 09:00:00']),
    ]);

    [$kode] = audJalankan();

    expect($kode)->toBe(0)
        ->and(audCari($a->id)['kategori'])->toBe('NOMINAL_BEDA')
        ->and(audCari($a->id)['midtrans_tipe'])->toBe('')
        ->and(audCari($a->id)['midtrans_waktu'])->toBe('')
        ->and(audCari($b->id)['kategori'])->toBe('NOMINAL_BEDA')
        ->and(audCari($b->id)['midtrans_tipe'])->toBe('')
        ->and(audCari($b->id)['midtrans_waktu'])->toBe('2026-12-04 09:00:00');
});

it('--sampai tahun 9999 (idiom tanpa batas atas) tetap menyertakan pesanan, tidak menghasilkan laporan kosong yang menyesatkan', function () {
    $lama = audOrderTanpaOrderId(['created_at' => '2020-01-15 08:00:00']);
    $baru = audOrderTanpaOrderId(['created_at' => '2026-12-13 15:00:00']);

    [$kode, $keluaran] = audJalankan(['--sampai' => '9999-12-31']);

    expect($kode)->toBe(0)
        ->and($keluaran)->toContain('Dicek: 2 pesanan lunas')
        ->and(collect(audUtama())->pluck('id')->map(fn ($i) => (int) $i)->all())->toBe([$lama->id, $baru->id]);
});

it('--sampai: batas hari terakhir pas (23:59:59 ikut, 00:00:00 hari berikutnya tidak)', function () {
    $ikut = audOrderTanpaOrderId(['created_at' => '2026-12-10 23:59:59']);
    audOrderTanpaOrderId(['created_at' => '2026-12-11 00:00:00']);

    audJalankan(['--sampai' => '2026-12-10']);

    expect(collect(audUtama())->pluck('id')->map(fn ($i) => (int) $i)->all())->toBe([$ikut->id]);
});

// ---------------------------------------------------------------------------------------------------------------------
// Batas waktu curl, berhenti dini pada kegagalan beruntun, dan petunjuk lanjut
// ---------------------------------------------------------------------------------------------------------------------

/**
 * Banyak pesanan lunas sekaligus (satu program, tanpa audOrder per baris supaya cepat), urut id.
 *
 * @return Collection<int, PesanProgram>
 */
function audBanyak(int $jumlah, array $atribut = []): Collection
{
    $program = F::program();
    PesanProgram::factory()->count($jumlah)->create($atribut + [
        'id_program' => $program->id, 'status' => 'paid_full', 'harga' => 1000000, 'admin_fee' => 0, 'total_tagihan' => 1000000,
    ]);

    return PesanProgram::query()->orderBy('id')->get();
}

it('memasang batas waktu curl hanya selama run Midtrans lalu mengembalikan konfigurasi SDK', function () {
    $asli = MidtransConfig::$curlOptions;
    MidtransConfig::$curlOptions = [CURLOPT_HTTPHEADER => ['X-Uji: 1'], CURLOPT_SSL_VERIFYPEER => true];
    $awal = MidtransConfig::$curlOptions;
    $terlihat = [];

    try {
        $a = audOrder();
        $b = audOrder();

        $this->partialMock(MidtransPaymentService::class, function (MockInterface $mock) use (&$terlihat, $a) {
            $mock->shouldReceive('fetchStatus')->andReturnUsing(function (string $orderId) use (&$terlihat, $a) {
                $terlihat[] = MidtransConfig::$curlOptions;

                return $orderId === $a->order_id ? (object) audSettlement() : throw new RuntimeException('cURL error 28: timeout', 28);
            });
        });

        [$kode] = audJalankan();

        expect($kode)->toBe(0)->and($terlihat)->toHaveCount(2);

        foreach ($terlihat as $opsi) {
            // SDK Midtrans tanpa timeout bawaan: koneksi macet menahan command tanpa batas
            expect($opsi[CURLOPT_CONNECTTIMEOUT])->toBe(AuditPaidOrders::CONNECT_TIMEOUT_MIDTRANS)
                ->and($opsi[CURLOPT_TIMEOUT])->toBe(AuditPaidOrders::TIMEOUT_MIDTRANS)
                // opsi lain tetap ada, dan kunci CURLOPT_HTTPHEADER wajib ada begitu opsi curl diisi (syarat SDK)
                ->and($opsi[CURLOPT_HTTPHEADER])->toBe(['X-Uji: 1'])
                ->and($opsi[CURLOPT_SSL_VERIFYPEER])->toBeTrue();
        }

        expect(MidtransConfig::$curlOptions)->toBe($awal);
    } finally {
        MidtransConfig::$curlOptions = $asli;
    }
});

it('konfigurasi curl SDK tetap kosong bila tidak ada konfigurasi awal, dan dikembalikan walau run berhenti oleh galat tak terduga', function () {
    $asli = MidtransConfig::$curlOptions;
    MidtransConfig::$curlOptions = [];

    try {
        audOrder();
        $this->partialMock(MidtransPaymentService::class, function (MockInterface $mock) {
            $mock->shouldReceive('tagihanMidtrans')->andThrow(new LogicException('galat tak terduga'));
        });

        expect(fn () => audJalankan())->toThrow(LogicException::class, 'galat tak terduga')
            ->and(MidtransConfig::$curlOptions)->toBe([]);
    } finally {
        MidtransConfig::$curlOptions = $asli;
    }
});

it('--tanpa-midtrans tidak menyentuh konfigurasi curl SDK', function () {
    $asli = MidtransConfig::$curlOptions;
    MidtransConfig::$curlOptions = [CURLOPT_TIMEOUT => 99, CURLOPT_HTTPHEADER => []];

    try {
        audOrder();
        audLarangMidtrans();

        audJalankan(['--tanpa-midtrans' => true]);

        expect(MidtransConfig::$curlOptions)->toBe([CURLOPT_TIMEOUT => 99, CURLOPT_HTTPHEADER => []]);
    } finally {
        MidtransConfig::$curlOptions = $asli;
    }
});

it('berhenti lebih awal bila panggilan Midtrans gagal berturut-turut (kunci salah, jaringan, batas laju): exit non-nol, ringkasan, petunjuk lanjut', function () {
    $batas = AuditPaidOrders::BATAS_GAGAL_BERUNTUN;
    $o = audBanyak($batas + 5);
    $panggilan = audFake($o->mapWithKeys(fn ($p) => [$p->order_id => new RuntimeException('Midtrans Error (401): Unauthorized', 401)])->all());

    [$kode, $keluaran] = audJalankan();

    expect($kode)->toBe(1)
        ->and($panggilan)->toHaveCount($batas)
        ->and($keluaran)->toContain('DIHENTIKAN LEBIH AWAL: '.$batas.' panggilan Midtrans gagal berturut-turut (id '.$o[0]->id.' s.d. '.$o[$batas - 1]->id.')')
        ->and($keluaran)->toContain('lanjutkan dengan --mulai-id='.$o[0]->id)
        ->and($keluaran)->toContain('Dicek: '.$batas.' pesanan lunas')
        ->and($keluaran)->toContain(audKolom('GAGAL_CEK', $batas))
        ->and($keluaran)->toContain('File: ')
        ->and(audUtama())->toHaveCount($batas);
});

it('rangkaian gagal dimulai ulang oleh panggilan yang berhasil (termasuk 404), jadi kegagalan sporadis tidak menghentikan run', function () {
    $batas = AuditPaidOrders::BATAS_GAGAL_BERUNTUN;
    $o = audBanyak(3 * ($batas - 1) + 2);
    $peta = [];

    foreach ($o as $i => $pesanan) {
        $peta[$pesanan->order_id] = match (true) {
            $i === $batas - 1 => null, // 404 sesudah (batas - 1) kegagalan
            $i === 2 * ($batas - 1) + 1 => audSettlement(), // settlement sesudah (batas - 1) kegagalan lagi
            default => new RuntimeException('putus'),
        };
    }
    $panggilan = audFake($peta);

    [$kode, $keluaran] = audJalankan();

    expect($kode)->toBe(0)
        ->and($panggilan)->toHaveCount($o->count())
        ->and($keluaran)->toContain('Dicek: '.$o->count().' pesanan lunas')
        ->and($keluaran)->not->toContain('DIHENTIKAN LEBIH AWAL');
});

it('pesanan yang tidak memanggil Midtrans tidak mereset rangkaian gagal', function () {
    $batas = AuditPaidOrders::BATAS_GAGAL_BERUNTUN;
    $o = audBanyak($batas + 5);
    // pesanan ke-batas (indeks batas - 1) tidak punya order_id: tidak memanggil Midtrans dan tidak memutus rangkaian
    DB::table('pesan_programs')->where('id', $o[$batas - 1]->id)->update(['order_id' => null]);
    $peta = $o->mapWithKeys(fn ($p) => [$p->order_id => new RuntimeException('putus')])->all();
    $panggilan = audFake($peta);

    [$kode, $keluaran] = audJalankan();

    // batas panggilan gagal tercapai pada pesanan indeks batas (satu pesanan tanpa order_id terlewati di tengah)
    expect($kode)->toBe(1)
        ->and($panggilan)->toHaveCount($batas)
        ->and($keluaran)->toContain('DIHENTIKAN LEBIH AWAL')
        ->and($keluaran)->toContain('Dicek: '.($batas + 1).' pesanan lunas');
});

it('berhenti dini juga tercatat di laravel.log tanpa data pribadi', function () {
    $path = tempnam(sys_get_temp_dir(), 'aud-log-');
    $nama = 'aud'.uniqid();
    config(['logging.default' => $nama, 'logging.channels.'.$nama => ['driver' => 'single', 'path' => $path, 'level' => 'debug']]);
    $this->berkasLog = $path;

    $batas = AuditPaidOrders::BATAS_GAGAL_BERUNTUN;
    $o = audBanyak($batas);
    audFake($o->mapWithKeys(fn ($p) => [$p->order_id => new RuntimeException('Midtrans Error (429): Too Many Requests', 429)])->all());

    audJalankan();

    $log = (string) file_get_contents($path);
    expect($log)->toContain('payments:audit-paid selesai')
        ->and($log)->toContain('dihentikan_dini')
        ->and($log)->not->toContain($o[0]->email);
});

it('baris kemajuan memuat id terakhir dan petunjuk --mulai-id bila proses terputus (hanya untuk potongan yang selesai)', function () {
    $o = audBanyak(105);
    DB::table('pesan_programs')->update(['order_id' => null]);

    [, $keluaran] = audJalankan();

    expect($keluaran)->toContain('Bila proses terputus, lanjutkan dengan --mulai-id=')
        ->and($keluaran)->toContain('... 100 pesanan dicek (id terakhir '.$o[99]->id.'; bila terputus lanjutkan dengan --mulai-id='.($o[99]->id + 1).')')
        ->and($keluaran)->toContain('... 105 pesanan dicek (id terakhir '.$o[104]->id.'; bila terputus lanjutkan dengan --mulai-id='.($o[104]->id + 1).')');

    // --limit menghentikan run di tengah potongan: tidak ada baris kemajuan yang menunjuk id di luar yang sudah dicek
    Storage::fake('local');
    [, $terbatas] = audJalankan(['--limit' => 3]);
    expect($terbatas)->toContain('Dicek: 3 pesanan lunas')->and($terbatas)->not->toContain('id terakhir');
});

it('--tanpa-midtrans tidak mencetak baris kemajuan maupun petunjuk lanjut', function () {
    audBanyak(3);
    audLarangMidtrans();

    [, $keluaran] = audJalankan(['--tanpa-midtrans' => true]);

    expect($keluaran)->not->toContain('id terakhir')->and($keluaran)->not->toContain('Bila proses terputus');
});

// ---------------------------------------------------------------------------------------------------------------------
// OK dengan catatan: bukti Midtrans yang hanya sebagian harus terlihat di ringkasan layar (jalan produksi tanpa --sertakan-ok)
// ---------------------------------------------------------------------------------------------------------------------

/** Tiga OK (satu DP yang dilunasi lewat jalur lain, satu dengan transaksi Midtrans lain, satu polos) dan satu NOMINAL_BEDA. */
function audSiapkanOkDenganCatatan(): array
{
    $dpLunas = audOrder(['status' => 'paid_full', 'harga' => 500000, 'admin_fee' => 4440, 'total_tagihan' => 1500000]);
    $trxLain = audOrder();
    PembayaranPesanan::factory()->midtrans($trxLain->order_id)->create(['pesan_program_id' => $trxLain->id]);
    PembayaranPesanan::factory()->midtrans('trx-kedua-123')->pelunasan(500000)->create(['pesan_program_id' => $trxLain->id]);
    $polos = audOrder();
    $beda = audOrder(['status' => 'paid_full', 'harga' => 500000, 'admin_fee' => 4440, 'total_tagihan' => 1500000]);

    audFake([
        $dpLunas->order_id => audSettlement(['gross_amount' => '504440.00']),
        $trxLain->order_id => audSettlement(),
        $polos->order_id => audSettlement(),
        $beda->order_id => audSettlement(['gross_amount' => '1504440.00']),
    ]);

    return [$dpLunas, $trxLain, $polos, $beda];
}

it('ringkasan menyebut OK dengan catatan walau baris OK tidak ditulis ke CSV (jalan default produksi)', function () {
    $path = tempnam(sys_get_temp_dir(), 'aud-log-');
    $nama = 'aud'.uniqid();
    config(['logging.default' => $nama, 'logging.channels.'.$nama => ['driver' => 'single', 'path' => $path, 'level' => 'debug']]);
    $this->berkasLog = $path;
    [$dpLunas, , , $beda] = audSiapkanOkDenganCatatan();

    [$kode, $keluaran] = audJalankan();

    expect($kode)->toBe(0)
        ->and($keluaran)->toContain(audKolom('OK', 3))
        // aturan dokumen tetap: baris OK tidak ada di CSV utama dan tidak ada berkas OK tanpa --sertakan-ok
        ->and(collect(audUtama())->pluck('id')->map(fn ($i) => (int) $i)->all())->toBe([$beda->id])
        ->and(audBerkas())->toHaveCount(1)
        ->and(audCari($dpLunas->id))->toBeNull()
        // tetapi Finance diberi tahu 2 dari 3 OK tidak sepenuhnya dibuktikan Midtrans, dan bagaimana melihat daftarnya
        ->and($keluaran)->toMatch('/^  OK dengan catatan\s+2\s+\(.*DP.*transaksi Midtrans lain.*tidak ditulis.*--sertakan-ok/m')
        ->and((string) file_get_contents($path))->toContain('"ok_dengan_catatan":2');
});

it('dengan --sertakan-ok ringkasan OK dengan catatan menunjuk berkas OK, dan baris OK memuat catatannya', function () {
    [$dpLunas, $trxLain, $polos] = audSiapkanOkDenganCatatan();

    [, $keluaran] = audJalankan(['--sertakan-ok' => true]);

    expect($keluaran)->toMatch('/^  OK dengan catatan\s+2\s+\(.*lihat File OK/m')
        ->and($keluaran)->not->toContain('tidak ditulis')
        ->and(audCari($dpLunas->id)['catatan'])->toContain('Total tagihan Rp 1.500.000')
        ->and(audCari($trxLain->id)['catatan'])->toContain('transaksi Midtrans lain (trx-kedua-123)')
        ->and(audCari($polos->id)['catatan'])->toBe('');
});

it('tanpa catatan tidak ada baris OK dengan catatan, dan NOMINAL_BEDA ber-catatan tidak dihitung sebagai OK', function () {
    $a = audOrder();
    $b = audOrder(['status' => 'paid_full', 'harga' => 500000, 'admin_fee' => 4440, 'total_tagihan' => 1500000]);
    audFake([$a->order_id => audSettlement(), $b->order_id => audSettlement(['gross_amount' => '1504440.00'])]);

    [, $keluaran] = audJalankan();

    expect($keluaran)->toContain(audKolom('OK', 1))->and($keluaran)->toContain(audKolom('NOMINAL_BEDA', 1))
        ->and($keluaran)->not->toContain('OK dengan catatan');
});

// ---------------------------------------------------------------------------------------------------------------------
// Pengunci info pendukung dan pengerasan berkas (cabang yang sebelumnya lolos uji mutasi)
// ---------------------------------------------------------------------------------------------------------------------

/** Sertifikat TERBIT (e_sertifs atau sertifikat_kompetensis) untuk satu peserta, mengembalikan id peserta. */
function audSertifikat(string $tabel, string $emailPeserta, int $idProgram, string $status = 'published'): int
{
    static $urut = 0;
    $urut++;

    $peserta = DB::table('pesertas')->insertGetId(['nama' => 'Peserta Sertifikat', 'email' => $emailPeserta, 'alamat' => 'Jl. A', 'created_at' => now(), 'updated_at' => now()]);
    $skema = DB::table('schemas')->insertGetId(['jenis' => 'x', 'nomor' => (string) $urut, 'judul' => 'Skema '.$urut, 'created_at' => now(), 'updated_at' => now()]);
    DB::table($tabel)->insert([
        'peserta_id' => $peserta, 'program_id' => $idProgram, 'schema_id' => $skema, 'no_sertifikat' => 'NO-'.$tabel.'-'.$urut,
        'status' => $status, 'tanggal_terbit' => '2026-12-01', 'uuid' => 'uuid-'.$tabel.'-'.$urut, 'created_at' => now(), 'updated_at' => now(),
    ]);

    return $peserta;
}

it('sertifikat_terbit membedakan program ini, program lain, sertifikat kompetensi, dan yang masih draft', function () {
    $programLain = Program::create(['title' => 'Program Lain', 'harga' => 1000000, 'content' => 'x', 'status' => 'active']);

    $lain = audOrderTanpaOrderId(['email' => 'sertif.lain@example.test']);
    $kompetensi = audOrderTanpaOrderId(['email' => 'kompetensi@example.test']);
    $draft = audOrderTanpaOrderId(['email' => 'draft@example.test']);
    $tanpa = audOrderTanpaOrderId(['email' => 'belum.ada@example.test']);

    audSertifikat('e_sertifs', 'sertif.lain@example.test', $programLain->id);
    audSertifikat('sertifikat_kompetensis', 'kompetensi@example.test', $kompetensi->id_program);
    audSertifikat('e_sertifs', 'draft@example.test', $draft->id_program, 'draft');

    audJalankan();

    expect(audCari($lain->id)['sertifikat_terbit'])->toBe('ya (program lain)')
        ->and(audCari($kompetensi->id)['sertifikat_terbit'])->toBe('ya (program ini)')
        ->and(audCari($draft->id)['sertifikat_terbit'])->toBe('tidak')
        ->and(audCari($tanpa->id)['sertifikat_terbit'])->toBe('tidak');
});

it('sertifikat dicocokkan lewat email tanpa membedakan huruf besar/kecil dan spasi di tepi (pesertas.email dan pesanan)', function () {
    $order = audOrderTanpaOrderId(['email' => '  Sertif.Besar@Example.Test ']);
    audSertifikat('e_sertifs', '  SERTIF.besar@example.test  ', $order->id_program);

    audJalankan();

    expect(audCari($order->id)['sertifikat_terbit'])->toBe('ya (program ini)');
});

it('ledger_ringkas: refund mengurangi total aktif, baris void tidak dihitung', function () {
    $order = audOrderTanpaOrderId();
    PembayaranPesanan::factory()->penuh(1000000)->create(['pesan_program_id' => $order->id]);
    PembayaranPesanan::factory()->refund(200000)->create(['pesan_program_id' => $order->id, 'catatan' => 'Peserta mundur']);
    PembayaranPesanan::factory()->penuh(999000)->dibatalkan()->create(['pesan_program_id' => $order->id]);

    audJalankan();

    $ledger = audCari($order->id)['ledger_ringkas'];

    expect($ledger)->toContain('manual 2x Rp 800.000')
        ->and($ledger)->toContain('jenis penuh+refund')
        ->and($ledger)->toContain('aktif Rp 800.000')
        ->and($ledger)->toContain('void 1x');
});

it('cashback_dihitung kosong bila tidak ada kode referral atau nilainya nol', function () {
    $referral = ReferralCode::create(['code' => 'REFKOSONG', 'name' => 'Ref Uji', 'type' => 'cashback', 'value' => 50000, 'is_percentage' => false, 'is_active' => true]);

    $tanpaReferral = audOrderTanpaOrderId(['cashback_amount' => 50000]);
    $nol = audOrderTanpaOrderId(['referral_code_id' => $referral->id, 'cashback_amount' => 0]);
    $ada = audOrderTanpaOrderId(['referral_code_id' => $referral->id, 'cashback_amount' => 50000]);
    $belum = audOrderTanpaOrderId(['referral_code_id' => $referral->id, 'cashback_amount' => 25000, 'cashback_transferred' => false]);

    audJalankan();

    expect(audCari($tanpaReferral->id)['cashback_dihitung'])->toBe('')
        ->and(audCari($nol->id)['cashback_dihitung'])->toBe('')
        ->and(audCari($ada->id)['cashback_dihitung'])->toBe('50000 (belum ditransfer)')
        ->and(audCari($belum->id)['cashback_dihitung'])->toBe('25000 (belum ditransfer)');
});

it('catatan "dulunya DP lalu dilunasi" hanya untuk pesanan lunas penuh yang total tagihannya melebihi nominal Midtrans', function () {
    $dp = audOrder(['status' => 'paid_dp', 'harga' => 500000, 'admin_fee' => 4440, 'total_tagihan' => 1500000, 'total_dibayar' => 500000]);
    $dpLama = audOrder(['status' => 'dp', 'harga' => 500000, 'admin_fee' => 4440, 'total_tagihan' => 1500000]);
    $penuhBiasa = audOrder(['status' => 'paid_full', 'harga' => 1000000, 'total_tagihan' => 1000000]);
    $fullLama = audOrder(['status' => 'full', 'harga' => 500000, 'admin_fee' => 4440, 'total_tagihan' => 1500000]);
    $lunasDariDp = audOrder(['status' => 'paid_full', 'harga' => 500000, 'admin_fee' => 4440, 'total_tagihan' => 1500000]);

    // semua NOMINAL_BEDA supaya barisnya ada di CSV utama
    audFake(collect([$dp, $dpLama, $penuhBiasa, $fullLama, $lunasDariDp])->mapWithKeys(fn ($o) => [$o->order_id => audSettlement(['gross_amount' => '1.00'])])->all());

    audJalankan();

    foreach ([$dp, $dpLama, $penuhBiasa] as $tanpaCatatan) {
        expect(audCari($tanpaCatatan->id)['kategori'])->toBe('NOMINAL_BEDA')
            ->and(audCari($tanpaCatatan->id)['catatan'])->not->toContain('dulunya DP')
            ->and(audCari($tanpaCatatan->id)['catatan'])->not->toContain('Total tagihan Rp');
    }

    foreach ([$fullLama, $lunasDariDp] as $denganCatatan) {
        expect(audCari($denganCatatan->id)['catatan'])->toContain('dulunya DP lalu dilunasi lewat jalur lain')
            ->and(audCari($denganCatatan->id)['catatan'])->toContain('Total tagihan Rp 1.500.000');
    }
});

it('kolom uuid dan order_id terpisah di CSV, dan order_id kosong untuk TANPA_ORDER_ID', function () {
    $beda = audOrder();
    DB::table('pesan_programs')->where('id', $beda->id)->update(['order_id' => 'ORD-BEDA-123']);
    $tanpa = audOrderTanpaOrderId();
    audFake(['ORD-BEDA-123' => audSettlement(['gross_amount' => '1.00'])]);

    audJalankan();

    $a = audCari($beda->id);
    $b = audCari($tanpa->id);

    expect($beda->uuid)->not->toBe('ORD-BEDA-123')
        ->and($a['uuid'])->toBe($beda->uuid)
        ->and($a['order_id'])->toBe('ORD-BEDA-123')
        ->and($b['uuid'])->toBe($tanpa->uuid)
        ->and($b['order_id'])->toBe('');
});

it('pesan exception panjang dipotong di catatan CSV (teks mentah SDK bisa memuat badan respons)', function () {
    $order = audOrder();
    audFake([$order->order_id => new RuntimeException(str_repeat('A', 500))]);

    audJalankan();

    $catatan = audCari($order->id)['catatan'];

    expect($catatan)->toContain(str_repeat('A', 200).'...')
        ->and($catatan)->not->toContain(str_repeat('A', 201));
});

it('berkas CSV memuat data pribadi sehingga izinnya hanya pemilik (0600), termasuk berkas OK', function () {
    $order = audOrderTanpaOrderId();

    audJalankan(['--sertakan-ok' => true]);

    foreach (audBerkas() as $berkas) {
        expect(substr(sprintf('%o', fileperms(Storage::disk('local')->path($berkas))), -4))->toBe('0600');
    }

    expect(audBerkas())->toHaveCount(2)->and($order->id)->toBeInt();
})->skip(DIRECTORY_SEPARATOR === '\\', 'Izin berkas POSIX tidak berlaku di Windows.');

it('info sertifikat yang gagal dimuat tidak menghentikan laporan dan emailnya tidak bocor lewat pesan galat SQL', function () {
    $path = tempnam(sys_get_temp_dir(), 'aud-log-');
    $nama = 'aud'.uniqid();
    config(['logging.default' => $nama, 'logging.channels.'.$nama => ['driver' => 'single', 'path' => $path, 'level' => 'debug']]);
    $this->berkasLog = $path;

    $rahasia = 'sertifikat.rahasia@example.test';
    $order = audOrderTanpaOrderId(['email' => $rahasia]);

    // Kueri sertifikat gagal (mis. tabel atau kolom di produksi berbeda). Pesan QueryException memuat SQL dengan nilai
    // binding, yaitu email peserta: tidak boleh sampai ke layar atau laravel.log.
    DB::beforeExecuting(function (string $sql, array $bindings) {
        if (str_contains($sql, 'e_sertifs')) {
            throw new QueryException('testing', $sql, $bindings, new PDOException('SQLSTATE[42S02]: tabel tidak ada', 42));
        }
    });

    [$kode, $keluaran] = audJalankan();

    $log = (string) file_get_contents($path);
    $baris = audCari($order->id);

    expect($kode)->toBe(0)
        ->and($keluaran)->toContain('Info sertifikat tidak bisa dimuat')
        ->and($keluaran)->not->toContain($rahasia)
        ->and($log)->toContain('info sertifikat tidak bisa dimuat')
        ->and($log)->not->toContain($rahasia)
        ->and($baris['kategori'])->toBe('TANPA_ORDER_ID')
        ->and($baris['sertifikat_terbit'])->toBe('tidak bisa diperiksa');
});
