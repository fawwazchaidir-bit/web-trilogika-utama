<?php

use App\Console\Commands\BackfillPembayaran;
use App\Models\PembayaranPesanan;
use App\Models\PesanProgram;
use App\Models\Program;
use Illuminate\Console\OutputStyle;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Support\PembayaranFixtures as F;

/**
 * Command pembayaran:backfill (spesifikasi bagian 3 dan test 14). Aturan per kategori ada di TagihanResolver; tes ini
 * mengunci hasilnya pada data lama yang realistis, termasuk bahwa status dan paid_at tidak pernah diubah.
 */
beforeEach(function () {
    F::siapkanPeran();
    $this->travelTo(Carbon::parse('2026-12-08 10:00:00', config('app.timezone')));
    $this->program = F::program(1500000, 500000);
});

/**
 * Jalankan command dengan keluaran SUNGGUHAN. Artisan::call() tidak cocok di tes: RefreshDatabase memasang tiruan
 * OutputStyle di container (lewat $this->artisan('migrate')), sehingga keluaran command Laravel tidak pernah sampai ke
 * buffer. Command dijalankan langsung dengan OutputStyle sendiri supaya isi laporannya bisa diperiksa.
 */
function jalankanBackfill(bool $dryRun = false): string
{
    $perintah = app(BackfillPembayaran::class);
    $perintah->setLaravel(app());

    $buffer = new BufferedOutput;
    test()->kodeKeluar = $perintah->run(
        new ArrayInput($dryRun ? ['--dry-run' => true] : []),
        new OutputStyle(new ArrayInput([]), $buffer),
    );

    return $buffer->fetch();
}

/** @return array<int, array<string, mixed>> baris pembayaran satu pesanan, urut waktu bayar */
function barisPembayaran(PesanProgram $pesanan): array
{
    return PembayaranPesanan::query()
        ->where('pesan_program_id', $pesanan->id)
        ->orderBy('dibayar_at')->orderBy('id')
        ->get()
        ->map(fn (PembayaranPesanan $b) => [
            'jenis' => $b->jenis,
            'nominal' => $b->nominal,
            'dibayar_at' => $b->dibayar_at->format('Y-m-d H:i:s'),
            'sumber' => $b->sumber,
            'perlu_rekonsiliasi' => $b->perlu_rekonsiliasi,
        ])->all();
}

// ---------------------------------------------------------------------------------------------------------------------
// Satu test per kategori di tabel bagian 3
// ---------------------------------------------------------------------------------------------------------------------

it('gratis: total_tagihan 0, tanpa baris, status dan paid_at tidak disentuh', function () {
    $gratis = F::lama(['payment_type' => 'free', 'status' => 'paid_full', 'harga' => 0, 'paid_at' => '2026-10-05 10:00:00']);

    jalankanBackfill();

    $segar = $gratis->fresh();
    expect($segar->total_tagihan)->toBe(0)
        ->and($segar->total_dibayar)->toBe(0)
        ->and($segar->lunas_at)->toBeNull()
        ->and($segar->status)->toBe('paid_full')
        ->and($segar->paid_at)->toBe('2026-10-05 10:00:00')
        ->and(barisPembayaran($gratis))->toBe([]);
});

it('belum lunas atau batal: tagihan penuh tanpa baris (FULL = harga, DP = harga program)', function () {
    $full = F::lama(['status' => 'process_full', 'harga' => 1500000, 'paid_at' => null]);
    $dp = F::lama(['status' => 'process_dp', 'harga' => 500000, 'paid_at' => null]);
    $batalFull = F::lama(['status' => 'canceled', 'harga' => 1500000, 'paid_at' => null]);
    $batalDp = F::lama(['status' => 'canceled', 'harga' => 500000, 'paid_at' => null]);

    jalankanBackfill();

    foreach ([[$full, 1500000], [$dp, 1500000], [$batalFull, 1500000], [$batalDp, 1500000]] as [$pesanan, $tagihan]) {
        $segar = $pesanan->fresh();
        expect($segar->total_tagihan)->toBe($tagihan)
            ->and($segar->total_dibayar)->toBe(0)
            ->and($segar->lunas_at)->toBeNull()
            ->and(barisPembayaran($pesanan))->toBe([]);
    }

    expect($full->fresh()->status)->toBe('process_full')
        ->and($dp->fresh()->status)->toBe('process_dp')
        ->and($batalDp->fresh()->status)->toBe('canceled');
});

it('lunas penuh: satu baris penuh pada tanggal paid_at, lunas_at sama, status tetap', function () {
    $pesanan = F::lama(['status' => 'paid_full', 'harga' => 1500000, 'paid_at' => '2026-10-05 10:00:00']);

    jalankanBackfill();

    $segar = $pesanan->fresh();
    expect($segar->total_tagihan)->toBe(1500000)
        ->and($segar->total_dibayar)->toBe(1500000)
        ->and($segar->lunas_at->format('Y-m-d H:i:s'))->toBe('2026-10-05 10:00:00')
        ->and($segar->status)->toBe('paid_full')
        ->and($segar->paid_at)->toBe('2026-10-05 10:00:00')
        ->and(barisPembayaran($pesanan))->toBe([
            ['jenis' => 'penuh', 'nominal' => 1500000, 'dibayar_at' => '2026-10-05 10:00:00', 'sumber' => 'migrasi', 'perlu_rekonsiliasi' => false],
        ]);
});

it('lunas penuh dengan promo: pembanding adalah harga program dikurangi diskon, jadi bukan DP-lalu-Full', function () {
    $pesanan = F::lama(['status' => 'paid_full', 'harga' => 1350000, 'discount_amount' => 150000]);

    jalankanBackfill();

    expect($pesanan->fresh()->total_tagihan)->toBe(1350000)
        ->and(barisPembayaran($pesanan))->toHaveCount(1)
        ->and(barisPembayaran($pesanan)[0]['jenis'])->toBe('penuh');
});

it('DP: satu baris dp, tagihan = harga program, lunas_at kosong, status paid_dp tetap', function () {
    $pesanan = F::lama(['status' => 'paid_dp', 'harga' => 500000, 'paid_at' => '2026-10-05 10:00:00']);

    jalankanBackfill();

    $segar = $pesanan->fresh();
    expect($segar->total_tagihan)->toBe(1500000)
        ->and($segar->total_dibayar)->toBe(500000)
        ->and($segar->lunas_at)->toBeNull()
        ->and($segar->status)->toBe('paid_dp')
        ->and($segar->sisaTagihan())->toBe(1000000)
        ->and(barisPembayaran($pesanan))->toBe([
            ['jenis' => 'dp', 'nominal' => 500000, 'dibayar_at' => '2026-10-05 10:00:00', 'sumber' => 'migrasi', 'perlu_rekonsiliasi' => false],
        ]);
});

it('DP lalu diubah Full: dua baris, pelunasan bertanda perlu_rekonsiliasi dan bertanggal updated_at', function () {
    $pesanan = F::lama([
        'status' => 'paid_full', 'harga' => 500000,
        'paid_at' => '2026-10-05 10:00:00', 'updated_at' => '2026-11-20 12:00:00',
    ]);

    $keluaran = jalankanBackfill();

    $segar = $pesanan->fresh();
    expect(barisPembayaran($pesanan))->toBe([
        ['jenis' => 'dp', 'nominal' => 500000, 'dibayar_at' => '2026-10-05 10:00:00', 'sumber' => 'migrasi', 'perlu_rekonsiliasi' => false],
        ['jenis' => 'pelunasan', 'nominal' => 1000000, 'dibayar_at' => '2026-11-20 12:00:00', 'sumber' => 'migrasi', 'perlu_rekonsiliasi' => true],
    ])
        ->and($segar->total_tagihan)->toBe(1500000)
        ->and($segar->total_dibayar)->toBe(1500000)
        ->and($segar->status)->toBe('paid_full')
        ->and($segar->paid_at)->toBe('2026-10-05 10:00:00')
        ->and($segar->lunas_at->format('Y-m-d H:i:s'))->toBe('2026-11-20 12:00:00');

    // masuk daftar rekonsiliasi di laporan command: id, order_id, nama
    expect($keluaran)->toContain('Perlu rekonsiliasi (1 pesanan)')
        ->and($keluaran)->toContain((string) $pesanan->order_id)
        ->and($keluaran)->toContain($pesanan->nama);
});

it('program hilang: tagihan = nominal tercatat, baris penuh bertanda perlu_rekonsiliasi', function () {
    $pesanan = F::lama(['id_program' => 987654, 'status' => 'paid_full', 'harga' => 1200000]);

    jalankanBackfill();

    expect($pesanan->fresh()->total_tagihan)->toBe(1200000)
        ->and(barisPembayaran($pesanan))->toBe([
            ['jenis' => 'penuh', 'nominal' => 1200000, 'dibayar_at' => '2026-10-05 10:00:00', 'sumber' => 'migrasi', 'perlu_rekonsiliasi' => true],
        ]);
});

it('program yang di-soft-delete tetap dipakai sebagai pembanding harga', function () {
    $program = Program::create(['title' => 'Program Terhapus', 'harga' => 1500000, 'harga_dp' => 500000, 'content' => 'x', 'status' => 'active']);
    $pesanan = F::lama(['id_program' => $program->id, 'status' => 'paid_dp', 'harga' => 500000]);
    $program->delete();

    jalankanBackfill();

    expect($pesanan->fresh()->total_tagihan)->toBe(1500000)
        ->and(barisPembayaran($pesanan)[0]['perlu_rekonsiliasi'])->toBeFalse();
});

it('lunas tanpa nominal (harga 0 tetapi bukan free): tagihan 0 tanpa baris', function () {
    $pesanan = F::lama(['status' => 'paid_full', 'harga' => 0, 'admin_fee' => 4440]);

    $keluaran = jalankanBackfill();

    $segar = $pesanan->fresh();
    expect($segar->total_tagihan)->toBe(0)
        ->and($segar->status)->toBe('paid_full')
        ->and(barisPembayaran($pesanan))->toBe([])
        ->and($keluaran)->toContain('Lunas tanpa nominal');
});

it('status lama "dp" dan "full" dibaca sebagai paid_dp dan paid_full', function () {
    $dp = F::lama(['status' => 'dp', 'harga' => 500000]);
    $full = F::lama(['status' => 'full', 'harga' => 1500000]);

    jalankanBackfill();

    expect(barisPembayaran($dp)[0]['jenis'])->toBe('dp')
        ->and($dp->fresh()->total_tagihan)->toBe(1500000)
        ->and(barisPembayaran($full)[0]['jenis'])->toBe('penuh')
        ->and($dp->fresh()->status)->toBe('dp')
        ->and($full->fresh()->status)->toBe('full');
});

it('memproses pesanan yang sudah di-soft-delete', function () {
    $pesanan = F::lama(['status' => 'paid_full', 'harga' => 1500000]);
    $pesanan->delete();

    jalankanBackfill();

    $segar = PesanProgram::withTrashed()->findOrFail($pesanan->id);
    expect($segar->total_tagihan)->toBe(1500000)
        ->and($segar->trashed())->toBeTrue()
        ->and(barisPembayaran($pesanan))->toHaveCount(1);
});

// ---------------------------------------------------------------------------------------------------------------------
// Idempoten, dry-run, laporan
// ---------------------------------------------------------------------------------------------------------------------

it('dijalankan dua kali tidak menggandakan baris maupun mengubah hasil', function () {
    F::lama(['status' => 'paid_full', 'harga' => 1500000]);
    F::lama(['status' => 'paid_dp', 'harga' => 500000]);
    F::lama(['status' => 'paid_full', 'harga' => 500000, 'updated_at' => '2026-11-20 12:00:00']);
    F::lama(['status' => 'process_full', 'harga' => 1500000, 'paid_at' => null]);

    jalankanBackfill();
    $pertama = [
        PembayaranPesanan::query()->count(),
        DB::table('pesan_programs')->orderBy('id')->get(['id', 'total_tagihan', 'total_dibayar', 'lunas_at', 'status', 'paid_at', 'updated_at'])->toJson(),
    ];

    jalankanBackfill();
    $kedua = [
        PembayaranPesanan::query()->count(),
        DB::table('pesan_programs')->orderBy('id')->get(['id', 'total_tagihan', 'total_dibayar', 'lunas_at', 'status', 'paid_at', 'updated_at'])->toJson(),
    ];

    expect($pertama[0])->toBe(4)
        ->and($kedua)->toBe($pertama);
});

it('tidak membuat baris kedua untuk pesanan yang sudah punya baris tetapi total_tagihan masih kosong (proses terputus)', function () {
    $pesanan = F::lama(['status' => 'paid_full', 'harga' => 1500000]);
    PembayaranPesanan::factory()->migrasi()->create(['pesan_program_id' => $pesanan->id, 'nominal' => 1500000, 'dibayar_at' => '2026-10-05 10:00:00']);

    jalankanBackfill();

    $segar = $pesanan->fresh();
    expect(barisPembayaran($pesanan))->toHaveCount(1)
        ->and($segar->total_tagihan)->toBe(1500000)
        ->and($segar->total_dibayar)->toBe(1500000);
});

it('--dry-run tidak menulis apa pun: tabel pesanan, tabel pembayaran, dan log aktivitas identik', function () {
    F::lama(['status' => 'paid_full', 'harga' => 1500000]);
    F::lama(['status' => 'paid_dp', 'harga' => 500000]);
    F::lama(['status' => 'paid_full', 'harga' => 500000, 'updated_at' => '2026-11-20 12:00:00']);
    F::lama(['status' => 'process_dp', 'harga' => 500000, 'paid_at' => null]);
    F::lama(['payment_type' => 'free', 'status' => 'paid_full', 'harga' => 0]);
    F::lama(['id_program' => 987654, 'status' => 'paid_full', 'harga' => 1200000]);

    $foto = fn () => [
        DB::table('pesan_programs')->orderBy('id')->get()->toJson(),
        DB::table('pembayaran_pesanan')->count(),
        DB::table('activity_log')->count(),
    ];
    $sebelum = $foto();

    $keluaran = jalankanBackfill(dryRun: true);

    expect($foto())->toBe($sebelum)
        ->and($this->kodeKeluar)->toBe(0)
        ->and($keluaran)->toContain('DRY-RUN');
});

it('--dry-run SESUDAH backfill sungguhan tetap tidak menulis apa pun, termasuk untuk pesanan lama yang baru muncul', function () {
    F::lama(['status' => 'paid_full', 'harga' => 1500000]);
    F::lama(['status' => 'paid_dp', 'harga' => 500000]);
    jalankanBackfill();
    expect(PesanProgram::query()->whereNull('total_tagihan')->count())->toBe(0);

    // Pesanan lama yang belum dimigrasi muncul lagi (mis. data lama diimpor sesudah backfill pertama)
    $susulan = F::lama(['status' => 'paid_full', 'harga' => 1500000]);
    F::lama(['id_program' => 987654, 'status' => 'paid_dp', 'harga' => 500000]);

    $foto = fn () => [
        'pesanan' => DB::table('pesan_programs')->orderBy('id')->get()->toJson(),
        'pembayaran' => DB::table('pembayaran_pesanan')->orderBy('id')->get()->toJson(),
        'log' => DB::table('activity_log')->orderBy('id')->get()->toJson(),
    ];
    $sebelum = $foto();

    $keluaran = jalankanBackfill(dryRun: true);

    expect($foto())->toBe($sebelum)
        ->and($this->kodeKeluar)->toBe(0)
        ->and($keluaran)->toContain('DRY-RUN')
        ->and($keluaran)->not->toContain('termasuk yang baru diproses')
        ->and($susulan->fresh()->total_tagihan)->toBeNull()
        ->and(barisPembayaran($susulan))->toBe([])
        ->and(F::log('pembayaran_backfill'))->toHaveCount(1); // hanya ringkasan run sungguhan yang pertama
});

it('--dry-run ketika tidak ada pesanan lama yang tersisa tidak menulis apa pun dan tidak mencatat event', function () {
    F::lama(['status' => 'paid_full', 'harga' => 1500000]);
    jalankanBackfill();

    $baris = PembayaranPesanan::query()->count();
    $total = DB::table('pesan_programs')->orderBy('id')->get(['id', 'total_tagihan', 'total_dibayar', 'lunas_at', 'status', 'paid_at', 'updated_at'])->toJson();
    $log = DB::table('activity_log')->count();

    jalankanBackfill(dryRun: true);

    expect(PembayaranPesanan::query()->count())->toBe($baris)
        ->and(DB::table('pesan_programs')->orderBy('id')->get(['id', 'total_tagihan', 'total_dibayar', 'lunas_at', 'status', 'paid_at', 'updated_at'])->toJson())->toBe($total)
        ->and(DB::table('activity_log')->count())->toBe($log);
});

it('dry-run dan run sungguhan melaporkan ringkasan kategori yang sama', function () {
    F::lama(['status' => 'paid_full', 'harga' => 1500000]);
    F::lama(['status' => 'paid_dp', 'harga' => 500000]);
    F::lama(['status' => 'paid_full', 'harga' => 500000, 'updated_at' => '2026-11-20 12:00:00']);

    $ambilTabel = fn (string $k) => collect(explode("\n", $k))->filter(fn ($l) => str_starts_with($l, '|') && ! str_contains($l, 'Kategori'))->values()->all();

    $dry = $ambilTabel(jalankanBackfill(dryRun: true));
    $nyata = $ambilTabel(jalankanBackfill());

    expect($dry)->not->toBe([])
        ->and($nyata)->toBe($dry);
});

it('mencetak setiap kategori walau jumlahnya 0', function () {
    F::lama(['status' => 'paid_full', 'harga' => 1500000]);

    $keluaran = jalankanBackfill(dryRun: true);

    foreach (['Gratis', 'Belum lunas / batal', 'Lunas penuh', 'DP (paid_dp)', 'dulunya DP', 'program hilang', 'Lunas tanpa nominal', 'TOTAL'] as $label) {
        expect($keluaran)->toContain($label);
    }
    expect($keluaran)->toContain('Perlu rekonsiliasi (0 pesanan)');
});

it('hanya melaporkan pesanan yang statusnya tidak cocok dengan hasil hitung pembayaran, tanpa mengubah statusnya', function () {
    // paid_dp padahal DP sudah sama dengan harga program: menurut pembayaran seharusnya paid_full
    $program = F::program(500000, 500000, 'Program DP Sama');
    $janggal = F::lama(['id_program' => $program->id, 'status' => 'paid_dp', 'harga' => 500000]);
    $normal = F::lama(['status' => 'paid_dp', 'harga' => 500000]);

    $keluaran = jalankanBackfill();

    expect($keluaran)->toContain('Status tidak cocok dengan hasil hitung pembayaran (1 pesanan')
        ->and($keluaran)->toContain((string) $janggal->order_id)
        ->and($keluaran)->not->toContain((string) $normal->order_id)
        ->and($janggal->fresh()->status)->toBe('paid_dp');
});

it('run nyata tanpa pesanan yang diproses (mis. run kedua) tidak menulis ringkasan kosong ke log aktivitas', function () {
    F::lama(['status' => 'paid_full', 'harga' => 1500000]);

    jalankanBackfill();
    expect(Activity::query()->where('event', 'pembayaran_backfill')->count())->toBe(1);

    // Run kedua tidak punya apa-apa untuk dikerjakan: data dan log tetap sama persis, hanya keluaran yang menjelaskan
    $logSebelum = Activity::query()->count();
    $keluaran = jalankanBackfill();

    expect(Activity::query()->count())->toBe($logSebelum)
        ->and($keluaran)->toContain('Pesanan yang sudah punya total_tagihan');
});

it('tidak mengubah updated_at maupun memicu log perubahan per pesanan, dan mencatat satu ringkasan', function () {
    $pesanan = F::lama(['status' => 'paid_full', 'harga' => 1500000, 'updated_at' => '2026-10-06 08:00:00']);
    Activity::query()->delete();

    jalankanBackfill();

    expect($pesanan->fresh()->updated_at->format('Y-m-d H:i:s'))->toBe('2026-10-06 08:00:00');

    $log = Activity::query()->get();
    expect($log)->toHaveCount(1)
        ->and($log->first()->event)->toBe('pembayaran_backfill')
        ->and($log->first()->properties['jumlah_pesanan'])->toBe(1);
});

it('tidak menyentuh pesanan baru yang sudah punya total_tagihan', function () {
    $baru = F::pesanan('DP');
    $foto = DB::table('pesan_programs')->where('id', $baru->id)->first();

    jalankanBackfill();

    expect(DB::table('pesan_programs')->where('id', $baru->id)->first())->toEqual($foto)
        ->and(barisPembayaran($baru))->toBe([]);
});

it('memproses pesanan lebih banyak dari satu potongan', function () {
    foreach (range(1, 5) as $i) {
        F::lama(['status' => 'paid_full', 'harga' => 1500000]);
    }

    jalankanBackfill();

    expect(PesanProgram::query()->whereNull('total_tagihan')->count())->toBe(0)
        ->and(PembayaranPesanan::query()->count())->toBe(5);
});

// ---------------------------------------------------------------------------------------------------------------------
// Resolver bersama: hasil sentuhan pertama oleh service identik dengan backfill
// ---------------------------------------------------------------------------------------------------------------------

it('menghasilkan data identik antara backfill dan sentuhan pertama oleh PembayaranService', function (array $atribut) {
    $lewatBackfill = F::lama($atribut);
    $lewatService = F::lama($atribut);

    F::layanan()->hitungUlang($lewatService);   // sentuhan pertama: service memigrasikan sendiri
    jalankanBackfill();                         // lalu backfill: pesanan A diproses, B sudah terisi (dilewati)

    $ringkas = fn (PesanProgram $p) => [
        'total_tagihan' => $p->fresh()->total_tagihan,
        'total_dibayar' => $p->fresh()->total_dibayar,
        'lunas_at' => $p->fresh()->lunas_at?->format('Y-m-d H:i:s'),
        'status' => $p->fresh()->status,
        'paid_at' => $p->fresh()->paid_at,
        'baris' => barisPembayaran($p),
    ];

    expect($ringkas($lewatService))->toBe($ringkas($lewatBackfill));
})->with([
    'gratis' => [['payment_type' => 'free', 'status' => 'paid_full', 'harga' => 0]],
    'belum lunas' => [['status' => 'process_full', 'harga' => 1500000, 'paid_at' => null]],
    'dp belum lunas' => [['status' => 'process_dp', 'harga' => 500000, 'paid_at' => null]],
    'batal' => [['status' => 'canceled', 'harga' => 500000, 'paid_at' => null]],
    'lunas penuh' => [['status' => 'paid_full', 'harga' => 1500000]],
    'dp' => [['status' => 'paid_dp', 'harga' => 500000]],
    'dp lalu full' => [['status' => 'paid_full', 'harga' => 500000, 'updated_at' => '2026-11-20 12:00:00']],
    'program hilang' => [['id_program' => 987654, 'status' => 'paid_full', 'harga' => 1200000]],
    'tanpa nominal' => [['status' => 'paid_full', 'harga' => 0]],
    // Kategori "Status tidak cocok": backfill membiarkan status dan paid_at, jadi sentuhan pertama service juga harus
    // membiarkannya (bukan menaikkan paid_dp ke paid_full atau mengisi paid_at yang kosong).
    'dp sama dengan harga program' => [['status' => 'paid_dp', 'harga' => 1500000]],
    'dp, program hilang' => [['id_program' => 987654, 'status' => 'paid_dp', 'harga' => 500000]],
    'lunas, paid_at kosong' => [['status' => 'paid_full', 'harga' => 1500000, 'paid_at' => null]],
    'status lama full' => [['status' => 'full', 'harga' => 1500000]],
    'status lama dp' => [['status' => 'dp', 'harga' => 500000]],
]);

// Paritas saja tidak cukup: resolver dipakai KEDUA jalur, jadi salah yang sama di resolver lolos dari perbandingan. Dua kasus
// berikut mengunci nilai mutlaknya (spesifikasi bagian 3): dibayar_at = paid_at ?? updated_at, dan program yang di-soft-delete
// tetap menjadi sumber harga.
it('pesanan lunas tanpa paid_at: tanggal bayar diambil dari updated_at (bukan sekarang) pada backfill maupun sentuhan pertama', function () {
    $atribut = ['status' => 'paid_full', 'harga' => 1500000, 'paid_at' => null, 'updated_at' => '2026-09-20 11:30:00'];
    $lewatBackfill = F::lama($atribut);
    $lewatService = F::lama($atribut);

    F::layanan()->hitungUlang($lewatService);
    jalankanBackfill();

    foreach ([$lewatBackfill, $lewatService] as $p) {
        expect(barisPembayaran($p))->toEqual([
            ['jenis' => 'penuh', 'nominal' => 1500000, 'dibayar_at' => '2026-09-20 11:30:00', 'sumber' => 'migrasi', 'perlu_rekonsiliasi' => false],
        ])
            // paid_at yang kosong dibiarkan kosong: backfill tidak mengarang arti baru untuk kolom lama
            ->and($p->fresh()->paid_at)->toBeNull()
            ->and($p->fresh()->lunas_at->format('Y-m-d H:i:s'))->toBe('2026-09-20 11:30:00');
    }
});

it('DP pada program yang sudah di-soft-delete: tagihan tetap memakai harga program itu pada backfill maupun sentuhan pertama', function () {
    $terhapus = F::program(2000000, 500000, 'Program Dihapus Lunak');
    $terhapus->delete();
    $atribut = ['id_program' => $terhapus->id, 'status' => 'paid_dp', 'harga' => 500000];
    $lewatBackfill = F::lama($atribut);
    $lewatService = F::lama($atribut);

    F::layanan()->hitungUlang($lewatService);
    jalankanBackfill();

    foreach ([$lewatBackfill, $lewatService] as $p) {
        expect($p->fresh()->total_tagihan)->toBe(2000000)
            ->and($p->fresh()->total_dibayar)->toBe(500000)
            ->and($p->fresh()->status)->toBe('paid_dp')
            ->and(F::jenis($p))->toBe(['dp']);
    }
});

it('sentuhan pertama pada pesanan lama dengan harga program 0 tidak menaikkan paid_dp menjadi paid_full', function () {
    $program = Program::create(['title' => 'Program Harga Nol', 'harga' => 0, 'harga_dp' => 0, 'content' => 'x', 'status' => 'active']);
    $lewatBackfill = F::lama(['id_program' => $program->id, 'status' => 'paid_dp', 'harga' => 500000]);
    $lewatService = F::lama(['id_program' => $program->id, 'status' => 'paid_dp', 'harga' => 500000]);

    F::layanan()->hitungUlang($lewatService);
    jalankanBackfill();

    foreach ([$lewatBackfill, $lewatService] as $p) {
        expect($p->fresh()->status)->toBe('paid_dp')
            ->and($p->fresh()->paid_at)->toBe('2026-10-05 10:00:00')
            ->and($p->fresh()->total_dibayar)->toBe(500000);
    }
});

it('hitung ulang tidak mengubah status pesanan lama yang hanya punya baris migrasi, juga setelah backfill', function () {
    $lama = F::lama(['id_program' => 987654, 'status' => 'paid_dp', 'harga' => 500000]);
    jalankanBackfill();

    F::layanan()->hitungUlang($lama->fresh());
    F::layanan()->hitungUlang($lama->fresh());

    expect($lama->fresh()->status)->toBe('paid_dp')
        ->and($lama->fresh()->total_dibayar)->toBe(500000)
        ->and(F::log('pembayaran_status_diturunkan'))->toHaveCount(0);
});

it('status "tidak cocok" baru mengikuti uang lewat tindakan eksplisit: koreksi super-admin pada baris migrasi menaikkan paid_dp ke paid_full', function () {
    $lama = F::lama(['id_program' => 987654, 'status' => 'paid_dp', 'harga' => 500000]);
    jalankanBackfill();
    F::layanan()->hitungUlang($lama->fresh());
    expect($lama->fresh()->status)->toBe('paid_dp');

    $baris = PembayaranPesanan::query()->where('pesan_program_id', $lama->id)->firstOrFail();
    F::layanan()->koreksi($baris, 500000, '2026-10-05 10:00:00', 'Dikonfirmasi lunas oleh keuangan', F::superAdmin());

    expect($lama->fresh()->status)->toBe('paid_full')
        ->and($lama->fresh()->paid_at)->not->toBeNull();
});

// ---------------------------------------------------------------------------------------------------------------------
// Peringatan kategori "Lunas penuh, dulunya DP": bisa palsu bila harga program naik
// ---------------------------------------------------------------------------------------------------------------------

it('kategori "Lunas penuh, dulunya DP" dicetak dengan peringatan jelas, harga pesanan vs harga program sekarang, dan arahan aksi (dry-run dan nyata)', function (bool $dryRun) {
    $mahal = F::program(2500000, 800000, 'Program Naik Harga');
    $naik = F::lama([
        'id_program' => $mahal->id, 'status' => 'paid_full', 'harga' => 2000000, 'discount_amount' => 100000,
        'nama' => 'Nina Naikharga', 'paid_at' => '2026-02-10 09:00:00', 'updated_at' => '2026-09-20 11:30:00',
    ]);
    // Pesanan lunas biasa dan DP biasa tidak masuk daftar peringatan
    $biasa = F::lama(['status' => 'paid_full', 'harga' => 1500000, 'nama' => 'Bima Biasa']);

    $keluaran = jalankanBackfill($dryRun);

    expect($keluaran)->toContain('PERINGATAN')
        ->and($keluaran)->toContain('Lunas penuh, dulunya DP (1 pesanan)')
        // Penjelasan mengapa bisa palsu dan apa yang harus dinilai
        ->and($keluaran)->toContain('harga program NAIK')
        ->and($keluaran)->toContain('omzet historis')
        // Arahan ke aksi rekonsiliasi
        ->and($keluaran)->toContain('Bukan pelunasan (harga program naik)')
        ->and($keluaran)->toContain('Pembayaran > Perlu Rekonsiliasi')
        // Bahan menilai: harga pesanan, diskon, harga program sekarang, selisih = pelunasan fiktif, tanggal
        ->and($keluaran)->toContain((string) $naik->order_id)
        ->and($keluaran)->toContain('Nina Naikharga')
        ->and($keluaran)->toContain('Program Naik Harga')
        ->and($keluaran)->toContain('Rp 2.000.000')
        ->and($keluaran)->toContain('Rp 100.000')
        ->and($keluaran)->toContain('Rp 2.500.000')
        ->and($keluaran)->toContain('Rp 400.000')
        ->and($keluaran)->toContain('2026-02-10')
        ->and($keluaran)->toContain('2026-09-20')
        ->and($keluaran)->not->toContain('Bima Biasa');
})->with([
    'dry-run' => [true],
    'nyata' => [false],
]);

it('tanpa pesanan di kategori itu, peringatan tidak dicetak', function () {
    F::lama(['status' => 'paid_full', 'harga' => 1500000]);
    F::lama(['status' => 'paid_dp', 'harga' => 500000, 'email' => 'dp@example.test']);

    $keluaran = jalankanBackfill(dryRun: true);

    expect($keluaran)->not->toContain('PERINGATAN')
        ->and($keluaran)->not->toContain('Bukan pelunasan (harga program naik)');
});

it('peringatan memuat setiap pesanan kategori itu dengan harga programnya sendiri (termasuk program yang di-soft-delete)', function () {
    $a = F::lama(['status' => 'paid_full', 'harga' => 500000, 'nama' => 'Ani Satu']);
    $hilang = F::program(3000000, 1000000, 'Program Terhapus');
    $b = F::lama(['id_program' => $hilang->id, 'status' => 'paid_full', 'harga' => 2000000, 'nama' => 'Budi Dua', 'email' => 'budi@example.test']);
    $hilang->delete();

    $keluaran = jalankanBackfill(dryRun: true);

    expect($keluaran)->toContain('Lunas penuh, dulunya DP (2 pesanan)')
        ->and($keluaran)->toContain('Ani Satu')->and($keluaran)->toContain('Rp 1.500.000')
        ->and($keluaran)->toContain('Budi Dua')->and($keluaran)->toContain('Rp 3.000.000')
        ->and($keluaran)->toContain('Program Terhapus')
        ->and($keluaran)->toContain((string) $a->order_id)->and($keluaran)->toContain((string) $b->order_id);
});
