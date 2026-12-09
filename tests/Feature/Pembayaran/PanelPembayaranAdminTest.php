<?php

use App\Models\PembayaranPesanan;
use App\Models\PesanProgram;
use App\Models\User;
use App\Services\Payment\MidtransPaymentService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\PembayaranFixtures as F;

/**
 * Panel "Pembayaran" di halaman detail pesanan dan aksinya lewat HTTP: catat, void, refund, anggap lunas
 * (spesifikasi 5.1 dan 5.2; test 10 dan 11). Penegakan hak akses diuji pada tingkat permintaan, bukan hanya tombol.
 */
beforeEach(function () {
    F::siapkanPeran();
    $this->travelTo(Carbon::parse('2026-12-08 10:00:00', config('app.timezone')));
    Activity::query()->delete();

    $this->superAdmin = F::superAdmin();
    $this->admin = F::admin();

    // Halaman detail menyinkronkan pesanan yang masih menunggu ke Midtrans; di tes tidak ada jaringan.
    $this->partialMock(MidtransPaymentService::class, fn ($mock) => $mock->shouldReceive('fetchStatus')->andReturn(null));
});

/** Pesanan DP: DP Rp500.000 sudah dicatat, sisa Rp1.000.000 dari tagihan Rp1.500.000. */
function panelPesananDp($uji, array $dataDp = []): PesanProgram
{
    $pesanan = F::pesanan('DP');
    F::layanan()->catat($pesanan, F::data($dataDp + ['dibayar_at' => '2026-11-20']), $uji->admin);

    return $pesanan->fresh();
}

/** Pesanan lunas lewat dua pembayaran: DP Rp500.000 lalu pelunasan Rp1.000.000. Mengembalikan [pesanan, dp, pelunasan]. */
function panelPesananLunas($uji): array
{
    $pesanan = F::pesanan('DP');
    $dp = F::layanan()->catat($pesanan, F::data(['dibayar_at' => '2026-11-20']), $uji->admin);
    $pelunasan = F::layanan()->catat($pesanan->fresh(), F::data(['jenis' => 'pelunasan', 'nominal' => 1000000, 'dibayar_at' => '2026-12-01']), $uji->admin);

    return [$pesanan->fresh(), $dp, $pelunasan];
}

function panelAngka(string $html, string $atribut): string
{
    preg_match('/<div[^>]*'.preg_quote($atribut, '/').'[^>]*>\s*([^<]*?)\s*<\/div>/', $html, $m);

    return $m[1] ?? '(tidak ada)';
}

function panelBuka($uji, $user, PesanProgram $pesanan): string
{
    return $uji->actingAs($user)->get(route('admin.pesan-program.show', $pesanan))->assertOk()->getContent();
}

// ---------------------------------------------------------------------------------------------------------------------
// Tampilan panel
// ---------------------------------------------------------------------------------------------------------------------

it('panel menampilkan ringkasan tagihan dan riwayat pembayaran', function () {
    $pesanan = panelPesananDp($this, ['no_kwitansi' => 'KW-001', 'catatan' => 'DP tunai di kantor']);

    $html = panelBuka($this, $this->admin, $pesanan);

    expect(panelAngka($html, 'data-total-tagihan'))->toBe('Rp 1.500.000')
        ->and(panelAngka($html, 'data-total-dibayar'))->toBe('Rp 500.000')
        ->and(panelAngka($html, 'data-sisa-tagihan'))->toBe('Rp 1.000.000')
        ->and($html)->toContain('id="panel-pembayaran"')
        ->and($html)->toContain('data-riwayat-pembayaran')
        ->and($html)->toContain('KW-001')
        ->and($html)->toContain('Catatan: DP tunai di kantor')
        ->and($html)->toContain(e($this->admin->name))
        ->and($html)->not->toContain('data-belum-dimigrasi');
});

it('tanggal, nominal, dan header Dicatat oleh tidak pecah baris, dan tombol Batalkan ada di sel yang tidak melipat', function () {
    // Pada 1366 px "08 Okt / 2026" dan "Rp / 1.500.000" pecah dua baris (terbukti lewat Playwright). Kolom lain yang melipat.
    [$pesanan, $dp] = panelPesananLunas($this);

    $html = panelBuka($this, $this->superAdmin, $pesanan);
    preg_match('/data-pembayaran-id="'.$dp->id.'".*?<\/tr>/s', $html, $baris);
    preg_match_all('/<td class="([^"]*)"/', $baris[0], $sel);

    expect($baris)->not->toBeEmpty()
        ->and($sel[1][0])->toContain('text-nowrap')   // tanggal
        ->and($sel[1][2])->toContain('text-nowrap')   // nominal
        ->and(end($sel[1]))->toContain('text-nowrap') // sel terakhir: tombol Batalkan
        ->and($html)->toContain('<th class="text-nowrap">Dicatat oleh</th>')
        ->and($html)->toContain('<th class="text-end text-nowrap">Nominal</th>')
        // table-sm di tema Mazer justru melebarkan padding sel menjadi 1rem sehingga tabel melebihi kartu pada 1280 px
        ->and($html)->not->toContain('table table-sm align-middle" data-riwayat-pembayaran');
});

it('isian pengguna tanpa spasi (kwitansi, catatan, alasan batal, nama pencatat) boleh dipatahkan di mana saja, supaya tabel tidak melebar dan tombol Batalkan tetap terlihat', function () {
    // Terukur lewat Playwright: catatan 240 karakter tanpa spasi melebarkan tabel menjadi 3364 px pada kartu 868 px
    // sehingga tombol Batalkan terdorong keluar dari bidang gulir pada semua lebar layar.
    $panjang = str_repeat('K', 240);
    $pencatat = User::factory()->create(['name' => str_repeat('N', 80)]);
    $pencatat->assignRole('admin');

    $pesanan = F::pesanan('DP');
    $dp = F::layanan()->catat($pesanan, F::data(['no_kwitansi' => str_repeat('W', 100), 'catatan' => $panjang, 'dibayar_at' => '2026-11-20']), $pencatat);
    $void = F::layanan()->catat($pesanan->fresh(), F::data(['jenis' => 'pelunasan', 'nominal' => 100000, 'dibayar_at' => '2026-12-01']), $pencatat);
    F::layanan()->batalkan($void, str_repeat('B', 240), $this->superAdmin);

    $html = panelBuka($this, $this->superAdmin, $pesanan->fresh());
    preg_match('/<tr data-pembayaran-id="'.$dp->id.'".*?<\/tr>/s', $html, $baris);
    preg_match_all('/<td class="([^"]*)"/', $baris[0] ?? '', $sel);
    preg_match('/<tr><td colspan="9" class="([^"]*)">Catatan:/', $html, $catatan);
    preg_match('/<tr data-void-info="'.$void->id.'">\s*<td colspan="9" class="([^"]*)"/', $html, $infoVoid);

    expect($sel[1][5] ?? '')->toContain('text-break')   // kwitansi
        ->and($sel[1][6] ?? '')->toContain('text-break') // dicatat oleh
        ->and($catatan[1] ?? '')->toContain('text-break')
        ->and($infoVoid[1] ?? '')->toContain('text-break')
        // Kolom yang tidak boleh melipat tetap tidak melipat: tombol Batalkan, tanggal, nominal
        ->and($sel[1][0] ?? '')->toContain('text-nowrap')
        ->and($sel[1][2] ?? '')->toContain('text-nowrap')
        ->and(end($sel[1]))->toContain('text-nowrap');
});

it('sisa tagihan berwarna hijau dan riwayat lengkap saat sudah lunas', function () {
    [$pesanan] = panelPesananLunas($this);

    $html = panelBuka($this, $this->admin, $pesanan);

    expect(panelAngka($html, 'data-sisa-tagihan'))->toBe('Rp 0')
        ->and($html)->toContain('text-success" data-sisa-tagihan')
        ->and(substr_count($html, 'data-pembayaran-id='))->toBe(2)
        // Sudah lunas: tidak ada lagi yang bisa dicatat
        ->and($html)->not->toContain('id="modal-pembayaran-catat"');
});

it('pesanan tanpa pembayaran: riwayat kosong dan tombol Catat Pembayaran tersedia', function () {
    $pesanan = F::pesanan('FULL');

    $html = panelBuka($this, $this->admin, $pesanan);

    expect($html)->toContain('data-riwayat-kosong')
        ->and($html)->toContain('data-bs-target="#modal-pembayaran-catat"')
        ->and(panelAngka($html, 'data-total-dibayar'))->toBe('Rp 0')
        ->and(panelAngka($html, 'data-sisa-tagihan'))->toBe('Rp 1.500.000');
});

it('pembayaran yang dibatalkan tetap tampil dicoret, dengan alasan dan nama pembatalnya, dan tidak dihitung', function () {
    [$pesanan, , $pelunasan] = panelPesananLunas($this);
    F::layanan()->batalkan($pelunasan, 'Salah input nominal', $this->superAdmin);

    $html = panelBuka($this, $this->admin, $pesanan->fresh());

    expect(substr_count($html, 'data-pembayaran-id='))->toBe(2)
        ->and($html)->toContain('data-void="1"')
        ->and($html)->toContain('text-decoration-line-through')
        ->and($html)->toContain('data-void-info="'.$pelunasan->id.'"')
        ->and($html)->toContain('Alasan: Salah input nominal')
        ->and($html)->toContain(e('oleh '.$this->superAdmin->name))
        ->and(panelAngka($html, 'data-total-dibayar'))->toBe('Rp 500.000')
        ->and(panelAngka($html, 'data-sisa-tagihan'))->toBe('Rp 1.000.000');
});

it('refund tampil bertanda minus dan mengurangi total dibayar', function () {
    $pesanan = panelPesananDp($this);
    F::layanan()->catatRefund($pesanan, 200000, 'Peserta mundur', $this->superAdmin);

    $html = panelBuka($this, $this->admin, $pesanan->fresh());

    expect($html)->toContain('- Rp 200.000')
        ->and(panelAngka($html, 'data-total-dibayar'))->toBe('Rp 300.000');
});

it('semua isian pengguna di-escape (kwitansi, catatan, alasan batal, nama pencatat)', function () {
    $jahat = '<script>alert(1)</script>';
    $pencatat = User::factory()->create(['name' => '<img src=x onerror=alert(2)>']);
    $pencatat->assignRole('admin');

    $pesanan = F::pesanan('DP');
    F::layanan()->catat($pesanan, F::data(['no_kwitansi' => $jahat, 'catatan' => $jahat, 'dibayar_at' => '2026-11-20']), $pencatat);
    $void = F::layanan()->catat($pesanan->fresh(), F::data(['jenis' => 'pelunasan', 'nominal' => 100000, 'catatan' => 'ok', 'dibayar_at' => '2026-12-01']), $pencatat);
    F::layanan()->batalkan($void, $jahat, $this->superAdmin);

    $html = panelBuka($this, $this->superAdmin, $pesanan->fresh());

    expect($html)->not->toContain($jahat)
        ->and($html)->not->toContain('<img src=x onerror=alert(2)>')
        ->and($html)->toContain('&lt;script&gt;alert(1)&lt;/script&gt;')
        ->and($html)->toContain('&lt;img src=x onerror=alert(2)&gt;');
});

it('tombol aksi sesuai peran: admin hanya Catat Pembayaran, super-admin semua', function () {
    $pesanan = panelPesananDp($this);

    $admin = panelBuka($this, $this->admin, $pesanan);
    expect($admin)->toContain('data-bs-target="#modal-pembayaran-catat"')
        ->and($admin)->not->toContain('id="modal-pembayaran-batalkan"')
        ->and($admin)->not->toContain('id="modal-pembayaran-refund"')
        ->and($admin)->not->toContain('id="modal-pembayaran-anggap_lunas"')
        ->and($admin)->not->toContain('/batalkan')
        ->and($admin)->toContain('hanya bisa dilakukan super-admin');

    $super = panelBuka($this, $this->superAdmin, $pesanan);
    expect($super)->toContain('data-bs-target="#modal-pembayaran-catat"')
        ->and($super)->toContain('data-bs-target="#modal-pembayaran-batalkan"')
        ->and($super)->toContain('data-bs-target="#modal-pembayaran-refund"')
        ->and($super)->toContain('data-bs-target="#modal-pembayaran-anggap_lunas"')
        ->and($super)->toContain('/pembayaran/'.PembayaranPesanan::query()->value('id').'/batalkan')
        ->and($super)->not->toContain('hanya bisa dilakukan super-admin');
});

it('pesanan canceled: tidak ada tombol catat, tetapi refund tetap bisa bagi super-admin bila ada uang', function () {
    $pesanan = panelPesananDp($this);
    F::layanan()->tandaiBatal($pesanan, $this->admin);

    $super = panelBuka($this, $this->superAdmin, $pesanan->fresh());

    expect($super)->not->toContain('id="modal-pembayaran-catat"')
        ->and($super)->toContain('modal-pembayaran-refund');
});

it('pesanan lama yang belum dimigrasi tampil tanpa error dan memberi tahu admin; tidak ada yang ditulis ke database', function () {
    $lama = F::lama(['status' => 'paid_dp', 'harga' => 500000, 'paid_at' => '2026-10-05 10:00:00']);

    $html = panelBuka($this, $this->admin, $lama);

    expect($html)->toContain('data-belum-dimigrasi')
        ->and($html)->toContain('pembayaran:backfill')
        ->and(panelAngka($html, 'data-total-tagihan'))->toBe('Rp 1.500.000')
        ->and(panelAngka($html, 'data-total-dibayar'))->toBe('Rp 500.000')
        ->and(panelAngka($html, 'data-sisa-tagihan'))->toBe('Rp 1.000.000')
        ->and($html)->toContain('data-riwayat-kosong');

    $segar = $lama->fresh();
    expect($segar->total_tagihan)->toBeNull()
        ->and(PembayaranPesanan::count())->toBe(0);
});

it('pesanan gratis tampil tanpa error dan tanpa tombol pembayaran', function () {
    $gratis = PesanProgram::factory()->gratis()->create(['id_program' => F::program()->id]);

    $html = panelBuka($this, $this->superAdmin, $gratis);

    expect($html)->toContain('Pesanan gratis (Rp 0)')
        ->and($html)->not->toContain('id="modal-pembayaran-catat"')
        ->and($html)->not->toContain('id="modal-pembayaran-refund"');
});

it('jumlah query halaman detail tidak bertambah dengan jumlah pembayaran (tanpa N+1)', function () {
    $hitung = function (PesanProgram $pesanan): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($this->superAdmin)->get(route('admin.pesan-program.show', $pesanan))->assertOk();
        $jumlah = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $jumlah;
    };

    // Relasi pembatal hanya dimuat bila ada baris void, jadi kedua pesanan punya minimal satu baris void agar sebanding.
    $satu = F::pesanan('DP');
    F::layanan()->catat($satu, F::data(['dibayar_at' => '2026-11-20']), $this->admin);
    $voidSatu = F::layanan()->catat($satu->fresh(), F::data(['jenis' => 'pelunasan', 'nominal' => 100000, 'dibayar_at' => '2026-12-01']), $this->admin);
    F::layanan()->batalkan($voidSatu, 'Salah input', $this->superAdmin);

    $banyak = F::pesanan('DP');
    F::layanan()->catat($banyak, F::data(['dibayar_at' => '2026-11-20']), $this->admin);
    foreach (range(1, 5) as $i) {
        $pencatat = F::admin();
        $baris = F::layanan()->catat($banyak->fresh(), F::data(['jenis' => 'pelunasan', 'nominal' => 100000, 'dibayar_at' => '2026-12-0'.$i]), $pencatat);
        if ($i % 2 === 0) {
            F::layanan()->batalkan($baris, 'Salah input', $this->superAdmin);
        }
    }

    $hitung($satu); // pemanasan cache peran/izin
    $q1 = $hitung($satu->fresh());
    $q6 = $hitung($banyak->fresh());

    expect(F::jenis($satu, semua: true))->toHaveCount(2)
        ->and(F::jenis($banyak, semua: true))->toHaveCount(6)
        ->and($q6)->toBe($q1);
});

// ---------------------------------------------------------------------------------------------------------------------
// Catat pembayaran dari panel
// ---------------------------------------------------------------------------------------------------------------------

it('admin mencatat DP dari panel: baris tercatat dengan isian lengkap', function () {
    $pesanan = F::pesanan('FULL');

    $this->actingAs($this->admin)
        ->post(route('admin.pesan-program.pembayaran.store', $pesanan), [
            'jenis' => 'dp', 'nominal' => '500.000', 'dibayar_at' => '2026-12-02', 'metode' => 'edc', 'no_kwitansi' => 'KW-9', 'catatan' => 'Via EDC',
        ])
        ->assertRedirect(route('admin.pesan-program.show', $pesanan))
        ->assertSessionHasNoErrors();

    $baris = PembayaranPesanan::query()->sole();
    expect($baris->jenis)->toBe('dp')
        ->and($baris->nominal)->toBe(500000)
        ->and($baris->metode)->toBe('edc')
        ->and($baris->no_kwitansi)->toBe('KW-9')
        ->and($baris->catatan)->toBe('Via EDC')
        ->and($baris->sumber)->toBe('manual')
        ->and($baris->dicatat_oleh)->toBe($this->admin->id)
        ->and($pesanan->fresh()->status)->toBe('paid_dp');
});

it('pesan sukses pencatatan dari panel tampil di halaman detail', function () {
    $pesanan = F::pesanan('FULL');

    $this->actingAs($this->admin)
        ->post(route('admin.pesan-program.pembayaran.store', $pesanan), ['jenis' => 'dp', 'nominal' => '500000', 'dibayar_at' => '2026-12-02', 'metode' => 'edc'])
        ->assertRedirect(route('admin.pesan-program.show', $pesanan));

    expect(session('success'))->toContain('Pembayaran DP Rp 500.000 berhasil dicatat')
        ->and(session('success'))->toContain('Status pesanan: paid_dp')
        ->and(session('success'))->toContain('Sisa tagihan: Rp 1.000.000');

    $this->actingAs($this->admin)->withSession(['success' => session('success')])
        ->get(route('admin.pesan-program.show', $pesanan))
        ->assertOk()
        ->assertSee('data-sukses-pembayaran', false)
        ->assertSee('Pembayaran DP Rp 500.000 berhasil dicatat');
});

it('klik ganda pada Catat Pembayaran (pelunasan sebagian dikirim dua kali) hanya tercatat sekali, dengan pesan yang jelas', function () {
    $pesanan = panelPesananDp($this);
    $data = ['jenis' => 'pelunasan', 'nominal' => '350000', 'dibayar_at' => '2026-12-05', 'metode' => 'tunai'];
    $kirim = fn () => $this->actingAs($this->admin)->from(route('admin.pesan-program.show', $pesanan))->post(route('admin.pesan-program.pembayaran.store', $pesanan), $data);

    $kirim()->assertSessionHasNoErrors();
    $kedua = $kirim();

    $kedua->assertRedirect(route('admin.pesan-program.show', $pesanan))->assertSessionHasErrors('pembayaran');
    expect(session('errors')->first('pembayaran'))->toContain('baru saja dicatat')
        ->and(PembayaranPesanan::query()->count())->toBe(2)
        ->and($pesanan->fresh()->total_dibayar)->toBe(850000);
});

it('formulir pembayaran memakai pencegah kirim ganda di sisi peramban (tombol dimatikan setelah dikirim)', function () {
    $pesanan = panelPesananDp($this);

    $detail = panelBuka($this, $this->superAdmin, $pesanan);
    $edit = $this->actingAs($this->admin)->get(route('admin.pesan-program.edit', $pesanan))->assertOk()->getContent();

    // Semua formulir yang menulis uang: catat, anggap lunas, refund, void (halaman detail) dan tombol status (halaman edit)
    expect(substr_count($detail, 'data-cegah-ganda'))->toBeGreaterThanOrEqual(4)
        ->and($detail)->toContain('form[data-cegah-ganda]')
        ->and($edit)->toContain('id="form" action="'.route('admin.pesan-program.update', $pesanan->id).'" method="POST" enctype="multipart/form-data" data-cegah-ganda')
        ->and($edit)->toContain('form[data-cegah-ganda]');
});

it('setiap formulir penulis uang di panel membawa data-cegah-ganda (satu per satu, bukan sekadar jumlah kemunculan kata)', function () {
    $pesanan = panelPesananDp($this);

    $detail = panelBuka($this, $this->superAdmin, $pesanan);

    // Jumlah kemunculan teks tidak cukup: skrip pencegahnya juga memuat kata itu, jadi satu formulir yang kehilangan atribut
    // tidak membuat hitungan turun di bawah batas. Setiap tag <form> diperiksa menurut tujuannya.
    $tujuan = [
        'catat' => route('admin.pesan-program.pembayaran.store', $pesanan),
        'anggap lunas' => route('admin.pesan-program.pembayaran.anggap-lunas', $pesanan),
        'refund' => route('admin.pesan-program.pembayaran.refund', $pesanan),
    ];
    foreach ($tujuan as $nama => $url) {
        $this->assertSame(1, preg_match('/<form\b[^>]*action="'.preg_quote($url, '/').'"[^>]*>/s', $detail, $tag), "Formulir {$nama} tidak ditemukan");
        $this->assertStringContainsString('data-cegah-ganda', $tag[0], "Formulir {$nama} tanpa pencegah kirim ganda");
    }

    // Formulir void: action diisi skrip per baris, dikenali dari id-nya
    expect(preg_match('/<form\b[^>]*id="form-batalkan-pembayaran"[^>]*>/s', $detail, $tagVoid))->toBe(1)
        ->and($tagVoid[0])->toContain('data-cegah-ganda');
});

it('super-admin juga boleh mencatat pembayaran dari panel', function () {
    $pesanan = F::pesanan('FULL');

    $this->actingAs($this->superAdmin)
        ->post(route('admin.pesan-program.pembayaran.store', $pesanan), ['jenis' => 'penuh', 'nominal' => '1500000', 'dibayar_at' => '2026-12-02', 'metode' => 'transfer_langsung'])
        ->assertSessionHasNoErrors();

    expect($pesanan->fresh()->status)->toBe('paid_full');
});

it('catat dari panel menolak: jenis tidak valid, jenis refund, melebihi sisa, DP kedua, validasi isian', function () {
    $pesanan = panelPesananDp($this);
    $halaman = route('admin.pesan-program.show', $pesanan);
    $kirim = fn (array $data) => $this->actingAs($this->admin)->post(route('admin.pesan-program.pembayaran.store', $pesanan), $data + ['jenis' => 'pelunasan', 'nominal' => '100000', 'dibayar_at' => '2026-12-02', 'metode' => 'tunai']);

    $kirim(['jenis' => 'refund'])->assertRedirect($halaman)->assertSessionHasErrors('jenis');
    $kirim(['jenis' => 'bebas'])->assertSessionHasErrors('jenis');
    $kirim(['jenis' => ''])->assertSessionHasErrors('jenis');
    $kirim(['nominal' => '1000001'])->assertRedirect($halaman)->assertSessionHasErrors(['nominal' => 'Nominal melebihi sisa tagihan (Rp 1.000.000).']);
    $kirim(['jenis' => 'dp'])->assertRedirect($halaman)->assertSessionHasErrors('jenis');
    $kirim(['jenis' => 'penuh'])->assertSessionHasErrors('jenis');
    $kirim(['nominal' => '0'])->assertSessionHasErrors('nominal');
    $kirim(['dibayar_at' => '2026-12-09'])->assertSessionHasErrors('dibayar_at');
    $kirim(['metode' => ''])->assertSessionHasErrors('metode');

    expect(F::jenis($pesanan, semua: true))->toBe(['dp']);
});

it('catat dari panel pada pesanan canceled dan gratis ditolak', function () {
    $batal = F::pesanan('FULL', ['status' => 'canceled']);
    $gratis = PesanProgram::factory()->gratis()->create(['id_program' => F::program()->id]);
    $data = ['jenis' => 'penuh', 'nominal' => '1500000', 'dibayar_at' => '2026-12-02', 'metode' => 'tunai'];

    $this->actingAs($this->admin)->post(route('admin.pesan-program.pembayaran.store', $batal), $data)->assertSessionHasErrors();
    $this->actingAs($this->admin)->post(route('admin.pesan-program.pembayaran.store', $gratis), $data)->assertSessionHasErrors();

    expect(PembayaranPesanan::count())->toBe(0);
});

it('catat dari panel: tamu diarahkan ke login, alumni dan guest 403, pesanan tidak ada 404', function () {
    $pesanan = F::pesanan('FULL');
    $data = ['jenis' => 'penuh', 'nominal' => '1500000', 'dibayar_at' => '2026-12-02', 'metode' => 'tunai'];
    $alumni = F::superAdmin();
    $alumni->syncRoles(['alumni']);
    $guest = F::superAdmin();
    $guest->syncRoles(['guest']);

    $this->post(route('admin.pesan-program.pembayaran.store', $pesanan), $data)->assertRedirect(route('login'));
    $this->actingAs($alumni)->post(route('admin.pesan-program.pembayaran.store', $pesanan), $data)->assertForbidden();
    $this->actingAs($guest)->post(route('admin.pesan-program.pembayaran.store', $pesanan), $data)->assertForbidden();
    $this->actingAs($this->admin)->post('/admin/pesan-program/999999/pembayaran', $data)->assertNotFound();

    expect(PembayaranPesanan::count())->toBe(0);
});

it('halaman detail: tamu ke login, alumni 403', function () {
    $pesanan = F::pesanan('FULL');
    $alumni = F::superAdmin();
    $alumni->syncRoles(['alumni']);

    $this->get(route('admin.pesan-program.show', $pesanan))->assertRedirect(route('login'));
    $this->actingAs($alumni)->get(route('admin.pesan-program.show', $pesanan))->assertForbidden();
});

// ---------------------------------------------------------------------------------------------------------------------
// Void (spesifikasi test 10)
// ---------------------------------------------------------------------------------------------------------------------

it('super-admin membatalkan pembayaran: baris tetap ada, total dan status turun, log tercatat', function () {
    [$pesanan, , $pelunasan] = panelPesananLunas($this);
    expect($pesanan->status)->toBe('paid_full');

    $this->actingAs($this->superAdmin)
        ->post(route('admin.pesan-program.pembayaran.batalkan', [$pesanan, $pelunasan]), ['alasan' => 'Salah input nominal'])
        ->assertRedirect(route('admin.pesan-program.show', $pesanan))
        ->assertSessionHasNoErrors();

    $segar = $pesanan->fresh();
    $baris = $pelunasan->fresh();
    expect(PembayaranPesanan::count())->toBe(2)
        ->and($baris->dibatalkan_at)->not->toBeNull()
        ->and($baris->dibatalkan_oleh)->toBe($this->superAdmin->id)
        ->and($baris->alasan_batal)->toBe('Salah input nominal')
        ->and($segar->total_dibayar)->toBe(500000)
        ->and($segar->status)->toBe('paid_dp')
        ->and($segar->lunas_at)->toBeNull()
        ->and($segar->sisaTagihan())->toBe(1000000);

    $log = F::log('pembayaran_dibatalkan')->sole();
    expect($log->causer_id)->toBe($this->superAdmin->id)
        ->and($log->properties['alasan'])->toBe('Salah input nominal');

    expect(session('success'))->toContain('dibatalkan')->and(session('success'))->toContain('Status pesanan: paid_dp');
});

it('admin biasa tidak boleh membatalkan pembayaran (403) dan tidak ada yang berubah', function () {
    [$pesanan, , $pelunasan] = panelPesananLunas($this);

    $this->actingAs($this->admin)
        ->post(route('admin.pesan-program.pembayaran.batalkan', [$pesanan, $pelunasan]), ['alasan' => 'Coba-coba'])
        ->assertForbidden();

    expect($pelunasan->fresh()->dibatalkan_at)->toBeNull()
        ->and($pesanan->fresh()->status)->toBe('paid_full')
        ->and(F::log('pembayaran_dibatalkan'))->toHaveCount(0);
});

it('membatalkan pembayaran: tamu ke login, alumni 403', function () {
    [$pesanan, , $pelunasan] = panelPesananLunas($this);
    $alumni = F::superAdmin();
    $alumni->syncRoles(['alumni']);

    $this->post(route('admin.pesan-program.pembayaran.batalkan', [$pesanan, $pelunasan]), ['alasan' => 'x'])->assertRedirect(route('login'));
    $this->actingAs($alumni)->post(route('admin.pesan-program.pembayaran.batalkan', [$pesanan, $pelunasan]), ['alasan' => 'x'])->assertForbidden();

    expect($pelunasan->fresh()->dibatalkan_at)->toBeNull();
});

it('alasan pembatalan wajib dan dibatasi 500 karakter', function () {
    [$pesanan, , $pelunasan] = panelPesananLunas($this);
    $url = route('admin.pesan-program.pembayaran.batalkan', [$pesanan, $pelunasan]);

    $this->actingAs($this->superAdmin)->post($url, [])->assertSessionHasErrors('alasan');
    expect(session('errors')->first('alasan'))->toBe('Alasan wajib diisi.');

    $this->actingAs($this->superAdmin)->post($url, ['alasan' => '   '])->assertSessionHasErrors('alasan');
    $this->actingAs($this->superAdmin)->post($url, ['alasan' => str_repeat('a', 501)])->assertSessionHasErrors('alasan');

    expect($pelunasan->fresh()->dibatalkan_at)->toBeNull();
});

it('IDOR: pembayaran milik pesanan lain tidak bisa dibatalkan lewat URL pesanan ini (404)', function () {
    [$pesananA] = panelPesananLunas($this);
    $pesananB = F::pesanan('FULL');
    $barisB = F::layanan()->catat($pesananB, F::data(['jenis' => 'penuh', 'nominal' => 1500000]), $this->admin);

    $this->actingAs($this->superAdmin)
        ->post(route('admin.pesan-program.pembayaran.batalkan', [$pesananA, $barisB]), ['alasan' => 'Serangan'])
        ->assertNotFound();

    expect($barisB->fresh()->dibatalkan_at)->toBeNull()
        ->and($pesananB->fresh()->status)->toBe('paid_full');
});

it('pembayaran yang sudah dibatalkan tidak bisa dibatalkan lagi (pesan ke halaman detail)', function () {
    [$pesanan, , $pelunasan] = panelPesananLunas($this);
    F::layanan()->batalkan($pelunasan, 'Pertama', $this->superAdmin);

    $this->actingAs($this->superAdmin)
        ->post(route('admin.pesan-program.pembayaran.batalkan', [$pesanan, $pelunasan]), ['alasan' => 'Kedua'])
        ->assertRedirect(route('admin.pesan-program.show', $pesanan))
        ->assertSessionHasErrors(['pembayaran' => 'Pembayaran ini sudah dibatalkan sebelumnya.']);

    expect($pelunasan->fresh()->alasan_batal)->toBe('Pertama');
});

it('pembayaran tidak bisa dihapus lewat HTTP: tidak ada route DELETE yang menyentuh pembayaran', function () {
    [$pesanan, , $pelunasan] = panelPesananLunas($this);

    $rutePembayaran = collect(Route::getRoutes()->getRoutes())->filter(fn ($r) => str_contains($r->uri(), '/pembayaran'));

    expect($rutePembayaran)->not->toBeEmpty()
        ->and($rutePembayaran->filter(fn ($r) => in_array('DELETE', $r->methods(), true)))->toBeEmpty();

    $this->actingAs($this->superAdmin)->delete(route('admin.pesan-program.pembayaran.batalkan', [$pesanan, $pelunasan]))->assertStatus(405);
    expect(PembayaranPesanan::count())->toBe(2);
});

// ---------------------------------------------------------------------------------------------------------------------
// Refund (spesifikasi test 11)
// ---------------------------------------------------------------------------------------------------------------------

it('super-admin mencatat refund: baris refund, total dibayar turun, log, alasan tersimpan sebagai catatan', function () {
    [$pesanan] = panelPesananLunas($this);

    $this->actingAs($this->superAdmin)
        ->post(route('admin.pesan-program.pembayaran.refund', $pesanan), ['nominal' => '300.000', 'alasan' => 'Peserta mengundurkan diri', 'dibayar_at' => '2026-12-07', 'metode' => 'transfer_langsung'])
        ->assertRedirect(route('admin.pesan-program.show', $pesanan))
        ->assertSessionHasNoErrors();

    $refund = PembayaranPesanan::query()->where('jenis', 'refund')->sole();
    expect($refund->nominal)->toBe(300000)
        ->and($refund->catatan)->toBe('Peserta mengundurkan diri')
        ->and($refund->metode)->toBe('transfer_langsung')
        ->and($refund->dibayar_at->format('Y-m-d'))->toBe('2026-12-07')
        ->and($refund->dicatat_oleh)->toBe($this->superAdmin->id)
        ->and($pesanan->fresh()->total_dibayar)->toBe(1200000);

    $log = F::log('pembayaran_refund')->sole();
    expect($log->causer_id)->toBe($this->superAdmin->id);
    expect(session('success'))->toContain('Refund Rp 300.000 berhasil dicatat');
});

it('refund sebagian pada pesanan lunas: pesan sesudahnya menjelaskan sisa yang muncul dan jalan keluarnya (Anggap lunas)', function () {
    [$pesanan] = panelPesananLunas($this);

    $this->actingAs($this->superAdmin)
        ->post(route('admin.pesan-program.pembayaran.refund', $pesanan), ['nominal' => '300000', 'alasan' => 'Potongan harga kesepakatan'])
        ->assertSessionHasNoErrors();

    $segar = $pesanan->fresh();
    expect($segar->status)->toBe('paid_dp')
        ->and($segar->sisaTagihan())->toBe(300000)
        ->and(session('success'))->toContain('tadinya lunas')
        ->and(session('success'))->toContain('Piutang DP')
        ->and(session('success'))->toContain('Anggap lunas');
});

it('refund pada pesanan yang belum lunas tidak diberi catatan sisa; refund penuh memberi tahu pesanan kembali menunggu bayar', function () {
    $dp = panelPesananDp($this);

    $this->actingAs($this->superAdmin)
        ->post(route('admin.pesan-program.pembayaran.refund', $dp), ['nominal' => '100000', 'alasan' => 'Koreksi'])
        ->assertSessionHasNoErrors();
    expect(session('success'))->not->toContain('tadinya lunas')->not->toContain('kembali menunggu pembayaran');

    $this->actingAs($this->superAdmin)
        ->post(route('admin.pesan-program.pembayaran.refund', $dp), ['nominal' => '400000', 'alasan' => 'Peserta mundur', 'dibayar_at' => '2026-12-08'])
        ->assertSessionHasNoErrors();

    expect($dp->fresh()->status)->toBe('process_dp')
        ->and(session('success'))->toContain('kembali menunggu pembayaran')
        ->and(session('success'))->toContain('Canceled');
});

it('modal refund memperingatkan super-admin bila pesanan lunas (refund sebagian menurunkan status dan memunculkan Piutang DP)', function () {
    [$lunas] = panelPesananLunas($this);
    $belumLunas = panelPesananDp($this);

    $htmlLunas = panelBuka($this, $this->superAdmin, $lunas);
    $htmlBelum = panelBuka($this, $this->superAdmin, $belumLunas);

    expect($htmlLunas)->toContain('data-peringatan-refund-lunas')
        ->and($htmlLunas)->toContain('Piutang DP')
        ->and($htmlBelum)->not->toContain('data-peringatan-refund-lunas');
});

it('refund tanpa tanggal dan metode memakai hari ini dan metode kosong', function () {
    $pesanan = panelPesananDp($this);

    $this->actingAs($this->superAdmin)
        ->post(route('admin.pesan-program.pembayaran.refund', $pesanan), ['nominal' => '100000', 'alasan' => 'Koreksi'])
        ->assertSessionHasNoErrors();

    $refund = PembayaranPesanan::query()->where('jenis', 'refund')->sole();
    expect($refund->dibayar_at->format('Y-m-d'))->toBe('2026-12-08')
        ->and($refund->metode)->toBeNull();
});

it('refund melebihi total dibayar ditolak dengan pesan, alasan wajib, nominal harus sah', function () {
    $pesanan = panelPesananDp($this); // dibayar 500.000
    $url = route('admin.pesan-program.pembayaran.refund', $pesanan);

    $this->actingAs($this->superAdmin)->post($url, ['nominal' => '500001', 'alasan' => 'x'])
        ->assertRedirect(route('admin.pesan-program.show', $pesanan))
        ->assertSessionHasErrors('nominal');
    expect(session('errors')->first('nominal'))->toContain('Rp 500.000');

    $this->actingAs($this->superAdmin)->post($url, ['nominal' => '100000'])->assertSessionHasErrors('alasan');
    $this->actingAs($this->superAdmin)->post($url, ['nominal' => '100000', 'alasan' => ''])->assertSessionHasErrors('alasan');
    $this->actingAs($this->superAdmin)->post($url, ['nominal' => '0', 'alasan' => 'x'])->assertSessionHasErrors('nominal');
    $this->actingAs($this->superAdmin)->post($url, ['nominal' => '', 'alasan' => 'x'])->assertSessionHasErrors('nominal');
    $this->actingAs($this->superAdmin)->post($url, ['nominal' => '100000', 'alasan' => 'x', 'dibayar_at' => '2026-12-09'])->assertSessionHasErrors('dibayar_at');

    expect(F::jenis($pesanan, semua: true))->toBe(['dp']);
});

it('refund pada pesanan canceled yang sudah menerima uang diperbolehkan', function () {
    $pesanan = panelPesananDp($this);
    F::layanan()->tandaiBatal($pesanan, $this->admin);

    $this->actingAs($this->superAdmin)
        ->post(route('admin.pesan-program.pembayaran.refund', $pesanan), ['nominal' => '500000', 'alasan' => 'Batal, uang kembali'])
        ->assertSessionHasNoErrors();

    $segar = $pesanan->fresh();
    expect($segar->status)->toBe('canceled')->and($segar->total_dibayar)->toBe(0);
});

it('admin biasa tidak boleh mencatat refund (403); tamu ke login; alumni 403', function () {
    $pesanan = panelPesananDp($this);
    $url = route('admin.pesan-program.pembayaran.refund', $pesanan);
    $alumni = F::superAdmin();
    $alumni->syncRoles(['alumni']);

    $this->actingAs($this->admin)->post($url, ['nominal' => '100000', 'alasan' => 'x'])->assertForbidden();
    $this->actingAs($alumni)->post($url, ['nominal' => '100000', 'alasan' => 'x'])->assertForbidden();
    auth()->logout();
    $this->post($url, ['nominal' => '100000', 'alasan' => 'x'])->assertRedirect(route('login'));

    expect(F::jenis($pesanan, semua: true))->toBe(['dp']);
});

// ---------------------------------------------------------------------------------------------------------------------
// Anggap lunas lewat panel
// ---------------------------------------------------------------------------------------------------------------------

it('super-admin menganggap lunas dari panel: sisa jadi potongan, status paid_full, log tercatat', function () {
    $pesanan = panelPesananDp($this);

    $this->actingAs($this->superAdmin)
        ->post(route('admin.pesan-program.pembayaran.anggap-lunas', $pesanan), ['alasan' => 'Diskon alumni'])
        ->assertRedirect(route('admin.pesan-program.show', $pesanan))
        ->assertSessionHasNoErrors();

    $segar = $pesanan->fresh();
    expect($segar->status)->toBe('paid_full')
        ->and($segar->total_tagihan)->toBe(500000)
        ->and($segar->total_dibayar)->toBe(500000)
        ->and((float) $segar->discount_amount)->toBe(1000000.0);

    $log = F::log('pembayaran_anggap_lunas')->sole();
    expect($log->causer_id)->toBe($this->superAdmin->id)->and($log->properties['alasan'])->toBe('Diskon alumni');
});

it('anggap lunas dari panel: admin 403, alasan wajib, tanpa pembayaran ditolak', function () {
    $pesanan = panelPesananDp($this);
    $url = route('admin.pesan-program.pembayaran.anggap-lunas', $pesanan);

    $this->actingAs($this->admin)->post($url, ['alasan' => 'Coba'])->assertForbidden();
    $this->actingAs($this->superAdmin)->post($url, [])->assertSessionHasErrors('alasan');

    $kosong = F::pesanan('FULL');
    $this->actingAs($this->superAdmin)->post(route('admin.pesan-program.pembayaran.anggap-lunas', $kosong), ['alasan' => 'x'])
        ->assertRedirect(route('admin.pesan-program.show', $kosong))
        ->assertSessionHasErrors('pesanan');

    expect($pesanan->fresh()->status)->toBe('paid_dp')->and($kosong->fresh()->status)->toBe('process_full');
});

// ---------------------------------------------------------------------------------------------------------------------
// Penolakan bisnis harus TERLIHAT admin di halaman detail (kunci error tanpa isian sendiri)
// ---------------------------------------------------------------------------------------------------------------------

it('batalkan pembayaran yang sudah dibatalkan: pesan penolakan tampil di halaman detail setelah redirect', function () {
    [$pesanan, , $pelunasan] = panelPesananLunas($this);
    F::layanan()->batalkan($pelunasan, 'Pertama', $this->superAdmin);

    $this->actingAs($this->superAdmin)
        ->followingRedirects()
        ->post(route('admin.pesan-program.pembayaran.batalkan', [$pesanan, $pelunasan]), ['alasan' => 'Kedua'])
        ->assertOk()
        ->assertSee('Pembayaran ini sudah dibatalkan sebelumnya.', false)
        ->assertSee('data-error-pembayaran="pembayaran"', false);
});

it('anggap lunas dari panel tanpa sisa: pesan penolakan tampil di halaman detail', function () {
    [$pesanan] = panelPesananLunas($this);

    $this->actingAs($this->superAdmin)
        ->followingRedirects()
        ->post(route('admin.pesan-program.pembayaran.anggap-lunas', $pesanan), ['alasan' => 'Tidak ada sisa'])
        ->assertOk()
        ->assertSee('Pesanan ini tidak punya sisa tagihan.', false)
        ->assertSee('data-error-pembayaran="pesanan"', false);
});

it('alasan pembatalan kosong: pesan validasi tampil di halaman detail (modal batalkan tidak bisa dibuka ulang)', function () {
    [$pesanan, , $pelunasan] = panelPesananLunas($this);

    $this->actingAs($this->superAdmin)
        ->followingRedirects()
        ->from(route('admin.pesan-program.show', $pesanan))
        ->post(route('admin.pesan-program.pembayaran.batalkan', [$pesanan, $pelunasan]), ['_form' => 'batalkan', 'alasan' => ''])
        ->assertOk()
        ->assertSee('Alasan wajib diisi.', false)
        ->assertSee('data-error-pembayaran="alasan"', false);
});

// ---------------------------------------------------------------------------------------------------------------------
// Modal yang dibuka ulang tidak boleh menutupi pesan penolakan (kunci tanpa isian sendiri: pembayaran, pesanan, sumber)
// ---------------------------------------------------------------------------------------------------------------------

/** Teks dari elemen yang cocok dengan XPath di dalam html (kosong bila tidak ada). */
function panelTeksXpath(string $html, string $xpath): array
{
    $dom = new DOMDocument;
    libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="utf-8"?>'.$html);
    libxml_clear_errors();

    $hasil = [];
    foreach ((new DOMXPath($dom))->query($xpath) as $node) {
        $hasil[] = trim(preg_replace('/\s+/', ' ', $node->textContent));
    }

    return $hasil;
}

/** Halaman detail seolah baru kembali dari penolakan: error dan isian lama (termasuk _form) ada di sesi. */
function panelDetailSetelahDitolak($uji, $user, PesanProgram $pesanan, string $form, array $error): string
{
    return $uji->actingAs($user)
        ->withSession([
            'errors' => (new Illuminate\Support\ViewErrorBag)->put('default', new Illuminate\Support\MessageBag($error)),
            '_old_input' => ['_form' => $form],
        ])
        ->get(route('admin.pesan-program.show', $pesanan))->assertOk()->getContent();
}

it('kiriman kembar dari modal Catat Pembayaran: pesan penolakan tampil DI DALAM modal yang dibuka ulang, bukan hanya di balik latar gelapnya', function () {
    $pesanan = panelPesananDp($this);
    $data = ['_form' => 'catat', 'jenis' => 'pelunasan', 'nominal' => '350000', 'dibayar_at' => '2026-12-05', 'metode' => 'tunai'];
    $kirim = fn () => $this->actingAs($this->admin)->from(route('admin.pesan-program.show', $pesanan))
        ->followingRedirects()->post(route('admin.pesan-program.pembayaran.store', $pesanan), $data);

    $kirim()->assertOk();
    $html = $kirim()->assertOk()->getContent();

    $dalamModal = panelTeksXpath($html, '//*[@id="modal-pembayaran-catat"]//*[@data-error-pembayaran="pembayaran"]');
    expect($dalamModal)->toHaveCount(1)
        ->and($dalamModal[0])->toContain('baru saja dicatat')
        // Isian yang dikirim ikut kembali supaya admin tahu apa yang ditolak
        ->and($html)->toContain('value="350000"')
        // Tidak diulang di blok halaman (yang tertutup latar gelap dan hanya terlihat sepotong di tepi kanan)
        ->and(panelTeksXpath($html, '//*[@data-error-pembayaran][not(ancestor::*[@id="modal-pembayaran-catat"])]'))->toBe([]);
});

it('penolakan tanpa isian sendiri tampil di dalam modal Anggap lunas dan modal Refund yang dibuka ulang, hanya pada modal pengirimnya', function (string $form, string $kunci) {
    [$pesanan] = [panelPesananDp($this)];

    $html = panelDetailSetelahDitolak($this, $this->superAdmin, $pesanan, $form, [$kunci => ['Penolakan uji untuk '.$kunci.'.']]);

    foreach (['catat', 'anggap_lunas', 'refund'] as $modal) {
        $isi = panelTeksXpath($html, '//*[@id="modal-pembayaran-'.$modal.'"]//*[@data-error-pembayaran="'.$kunci.'"]');
        expect($isi)->toHaveCount($modal === $form ? 1 : 0, "modal {$modal} untuk kiriman {$form}");

        if ($modal === $form) {
            expect($isi[0])->toContain('Penolakan uji untuk '.$kunci.'.');
        }
    }

    // Satu salinan saja: di dalam modal pengirim, bukan lagi di blok halaman
    expect(panelTeksXpath($html, '//*[@data-error-pembayaran="'.$kunci.'"]'))->toHaveCount(1);
})->with([
    'anggap lunas, pesanan' => ['anggap_lunas', 'pesanan'],
    'anggap lunas, pembayaran' => ['anggap_lunas', 'pembayaran'],
    'refund, pesanan' => ['refund', 'pesanan'],
    'refund, sumber' => ['refund', 'sumber'],
    'catat, sumber' => ['catat', 'sumber'],
    'catat, pesanan' => ['catat', 'pesanan'],
]);

it('penolakan tanpa modal yang bisa dibuka ulang (mis. batalkan, atau tanpa _form) tetap tampil di halaman, bukan di modal', function (string $form) {
    [$pesanan] = panelPesananLunas($this);

    $html = panelDetailSetelahDitolak($this, $this->superAdmin, $pesanan, $form, ['pembayaran' => ['Penolakan uji.']]);

    expect(panelTeksXpath($html, '//*[@data-error-pembayaran="pembayaran"][not(ancestor::*[contains(@class, "modal")])]'))->toHaveCount(1)
        ->and(panelTeksXpath($html, '//*[contains(@class, "modal")]//*[@data-error-pembayaran]'))->toBe([]);
})->with(['batalkan', '']);

it('modal pengirim sudah tidak ada di halaman (mis. pesanan sudah lunas): pesan penolakan tetap tampil di blok halaman, bukan hilang', function (string $form) {
    [$pesanan] = panelPesananLunas($this);

    $html = panelDetailSetelahDitolak($this, $this->superAdmin, $pesanan, $form, ['pembayaran' => ['Penolakan uji.']]);

    expect($html)->not->toContain('id="modal-pembayaran-catat"')
        ->and(panelTeksXpath($html, '//*[@data-error-pembayaran="pembayaran"]'))->toHaveCount(1);
})->with(['catat', 'anggap_lunas']);
