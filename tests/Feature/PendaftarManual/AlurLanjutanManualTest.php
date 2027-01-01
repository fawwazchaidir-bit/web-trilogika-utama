<?php

use App\Exports\Sheets\PendaftarSheet;
use App\Models\PembayaranPesanan;
use App\Models\PesanProgram;
use App\Models\Peserta;
use App\Models\Program;
use App\Services\Payment\PanelPembayaran;
use App\Support\DashboardMetrics;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\ManualFixtures as M;
use Tests\Support\PembayaranFixtures as F;

/**
 * Keputusan K3 dan bagian 6 spesifikasi: setelah dibuat, pesanan manual harus tetap bisa melewati alur lanjutan yang sudah
 * ada: dicatat bayar lewat panel Riwayat Pembayaran dan tombol pensil (Paid DP / Paid Full / Canceled), Enrollment LMS,
 * Export ke Peserta, Promote ke Alumni, omzet menurut tanggal bayar, ekspor Excel, serta pembayaran:backfill dan halaman
 * rekonsiliasi yang tidak boleh salah memperlakukan pesanan manual.
 */
beforeEach(function () {
    F::siapkanPeran();
    $this->travelTo(Carbon::parse('2026-12-14 10:00:00', config('app.timezone')));
    Cache::flush();
    Activity::query()->delete();
    Storage::fake('local');

    $this->admin = F::admin();
    $this->superAdmin = F::superAdmin();
    $this->program = M::program();
    $this->jadwal = M::jadwal($this->program);
});

function manualPesanan($uji, array $o = [], ?Program $program = null): PesanProgram
{
    $program ??= $uji->program;

    return M::pesananManual($uji->admin, $o + ['email' => 'p'.uniqid().'@domain-tidak-ada-xyz.test'], $program, $program->is($uji->program) ? $uji->jadwal : M::jadwal($program));
}

function manualBelum(array $o = []): array
{
    return ['status_bayar' => 'belum', 'metode_bayar_manual' => null, 'tanggal_bayar' => null] + $o;
}

it('K3: pesanan manual belum bayar dilunasi lewat tombol pensil (Paid Full) dengan jalur Riwayat Pembayaran yang sudah ada', function () {
    $pesanan = manualPesanan($this, manualBelum());

    // Halaman edit menawarkan Paid DP, Paid Full, dan Canceled untuk pesanan manual
    $html = $this->actingAs($this->admin)->get(route('admin.pesan-program.edit', $pesanan))->assertOk()->getContent();
    expect($html)->toContain('value="paid_full"')->and($html)->toContain('value="paid_dp"')->and($html)->toContain('value="canceled"');

    $this->actingAs($this->admin)->patch(route('admin.pesan-program.update', $pesanan), [
        'status' => 'paid_full', 'nominal' => '1500000', 'dibayar_at' => '2026-12-13', 'metode' => 'transfer_langsung', 'no_kwitansi' => 'KW-88',
    ])->assertSessionHasNoErrors()->assertRedirect(route('admin.pesan-program.index'));

    $segar = $pesanan->fresh();
    $baris = PembayaranPesanan::query()->where('pesan_program_id', $pesanan->id)->sole();

    expect($segar->status)->toBe('paid_full')
        ->and($segar->payment_type)->toBe('manual')
        ->and($segar->total_dibayar)->toBe(1500000)
        ->and($segar->lunas_at?->format('Y-m-d H:i:s'))->toBe('2026-12-13 12:00:00')
        ->and($baris->jenis)->toBe('penuh')
        ->and($baris->sumber)->toBe('manual')
        ->and($baris->metode)->toBe('transfer_langsung')
        ->and($baris->no_kwitansi)->toBe('KW-88');
});

it('K3: pesanan manual belum bayar dicatat DP lalu pelunasan lewat panel Catat Pembayaran di halaman detail', function () {
    $pesanan = manualPesanan($this, manualBelum(['jenis_bayar' => 'DP']));

    $this->actingAs($this->admin)->post(route('admin.pesan-program.pembayaran.store', $pesanan), [
        'jenis' => 'dp', 'nominal' => '500000', 'dibayar_at' => '2026-12-10', 'metode' => 'tunai',
    ])->assertSessionHasNoErrors();

    expect($pesanan->fresh()->status)->toBe('paid_dp')->and($pesanan->fresh()->sisaTagihan())->toBe(1000000);

    $this->actingAs($this->admin)->post(route('admin.pesan-program.pembayaran.store', $pesanan), [
        'jenis' => 'pelunasan', 'nominal' => '1000000', 'dibayar_at' => '2026-12-13', 'metode' => 'edc',
    ])->assertSessionHasNoErrors();

    $segar = $pesanan->fresh();
    expect($segar->status)->toBe('paid_full')
        ->and($segar->total_dibayar)->toBe(1500000)
        ->and($segar->paid_at)->toBe('2026-12-10 12:00:00')
        ->and($segar->lunas_at?->format('Y-m-d H:i:s'))->toBe('2026-12-13 12:00:00')
        ->and(F::jenis($segar))->toBe(['dp', 'pelunasan']);
});

it('K3: pesanan manual DP lunas dilunasi lewat tombol pensil dan omzet mengikuti tanggal bayar tiap pembayaran', function () {
    $pesanan = manualPesanan($this, ['jenis_bayar' => 'DP', 'tanggal_bayar' => '2026-11-20']);

    $this->actingAs($this->admin)->patch(route('admin.pesan-program.update', $pesanan), [
        'status' => 'paid_full', 'nominal' => '1000000', 'dibayar_at' => '2026-12-12', 'metode' => 'tunai',
    ])->assertSessionHasNoErrors();

    expect($pesanan->fresh()->status)->toBe('paid_full');

    // DP bulan lalu (Rp500.000), pelunasan bulan ini (Rp1.000.000)
    expect(DashboardMetrics::ringkasan('bulan-ini', true)['omzet']['total'])->toBe(1000000.0)
        ->and(DashboardMetrics::ringkasan('bulan-lalu', true)['omzet']['total'])->toBe(500000.0);
});

it('K3: tombol Canceled pada pesanan manual membatalkan pesanan, mempertahankan pembayaran, dan tercatat di log', function () {
    $pesanan = manualPesanan($this);

    $this->actingAs($this->admin)->patch(route('admin.pesan-program.update', $pesanan), ['status' => 'canceled'])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('peringatan');

    $segar = $pesanan->fresh();
    expect($segar->status)->toBe('canceled')
        ->and($segar->total_dibayar)->toBe(1500000)
        ->and($segar->payment_type)->toBe('manual')
        ->and(PembayaranPesanan::query()->where('pesan_program_id', $pesanan->id)->berlaku()->count())->toBe(1)
        ->and(Activity::query()->where('event', 'pesanan_dibatalkan')->where('subject_id', $pesanan->id)->count())->toBe(1);
});

it('K3: perubahan pembayaran pada pesanan manual tercatat di Log Aktivitas', function () {
    $pesanan = manualPesanan($this, manualBelum());
    Activity::query()->delete();

    $this->actingAs($this->admin)->patch(route('admin.pesan-program.update', $pesanan), [
        'status' => 'paid_full', 'nominal' => '1500000', 'dibayar_at' => '2026-12-13', 'metode' => 'tunai',
    ])->assertSessionHasNoErrors();

    expect(Activity::query()->where('event', 'pembayaran_dicatat')->count())->toBe(1)
        ->and(Activity::query()->where('event', 'updated')->where('subject_type', PesanProgram::class)->where('subject_id', $pesanan->id)->count())->toBeGreaterThanOrEqual(1);
});

it('bagian 6: pesanan manual lunas muncul di Enrollment LMS dan bisa di-enroll; yang belum bayar tidak', function () {
    $lms = Program::create(['title' => 'Program Manual LMS', 'harga' => 1500000, 'harga_dp' => 500000, 'content' => 'x', 'status' => 'active', 'lms_course_id' => '77']);
    $lunas = manualPesanan($this, ['nama' => 'Manual Lunas Lms'], $lms);
    $dp = manualPesanan($this, ['nama' => 'Manual Dp Lms', 'jenis_bayar' => 'DP'], $lms);
    $belum = manualPesanan($this, manualBelum(['nama' => 'Manual Belum Lms']), $lms);

    $html = $this->actingAs($this->admin)->get(route('admin.enrollment.index'))->assertOk()->getContent();

    expect($html)->toContain('Manual Lunas Lms')
        ->and($html)->toContain('Manual Dp Lms')
        ->and($html)->toContain('name="payment_id" value="'.$lunas->id.'"')
        ->and($html)->not->toContain('Manual Belum Lms');

    config(['services.lms.url' => 'https://lms.example.test/api/v1', 'services.lms.api_key' => 'kunci-uji']);
    Http::swap(new HttpFactory);
    Http::fake(['lms.example.test/*' => Http::response(['success' => true, 'data' => ['is_new_user' => true]], 200)]);

    $this->actingAs($this->admin)->post(route('admin.enrollment.store'), ['payment_id' => $lunas->id])->assertRedirect();

    expect($lunas->fresh()->lms_enrolled_at)->not->toBeNull()
        ->and($belum->fresh()->lms_enrolled_at)->toBeNull();
});

it('bagian 6: pesanan manual lunas bisa di-Export ke Peserta', function () {
    $pesanan = manualPesanan($this, ['nama' => 'Manual Jadi Peserta', 'email' => 'jadipeserta@domain-tidak-ada-xyz.test']);

    $this->actingAs($this->admin)->postJson(route('admin.pesan-program.export-to-peserta', $pesanan))
        ->assertOk()
        ->assertJson(['success' => true]);

    $peserta = Peserta::query()->where('email', 'jadipeserta@domain-tidak-ada-xyz.test')->sole();
    expect($peserta->nama)->toBe('Manual Jadi Peserta')->and($peserta->jenis_kelamin)->toBe('L')->and($peserta->program_id)->toBe($this->program->id);
});

it('bagian 6: pesanan manual lunas bisa dipromosikan menjadi Alumni', function () {
    Mail::fake();
    Notification::fake();
    $pesanan = manualPesanan($this, ['email' => 'jadialumni@domain-tidak-ada-xyz.test']);

    $this->actingAs($this->admin)->postJson(route('admin.pesan-program.promote-to-alumni', $pesanan))
        ->assertOk()
        ->assertJson(['success' => true, 'akun_baru' => true]);

    expect((bool) $pesanan->fresh()->is_alumni)->toBeTrue()->and($pesanan->fresh()->alumni_user_id)->not->toBeNull();
});

it('K3: pembayaran:backfill tidak memperlakukan pesanan manual sebagai kandidat, dan rekonsiliasi tidak memuatnya', function () {
    $lunas = manualPesanan($this);
    $dp = manualPesanan($this, ['jenis_bayar' => 'DP']);
    $belum = manualPesanan($this, manualBelum());
    $gratis = M::pesananManual($this->superAdmin, ['harga_khusus' => 0, 'alasan_harga_khusus' => 'Beasiswa penuh', 'email' => 'gratis@domain-tidak-ada-xyz.test'], $this->program, $this->jadwal);
    expect($gratis->payment_type)->toBe('free');
    $sebelum = [
        PesanProgram::query()->orderBy('id')->get(['id', 'status', 'total_tagihan', 'total_dibayar', 'paid_at', 'lunas_at'])->toArray(),
        PembayaranPesanan::query()->orderBy('id')->get()->toArray(),
    ];

    // Kontrol positif: satu pesanan lama (online, belum di-backfill) memang diproses command
    F::lama();

    // Dry-run tidak menulis apa pun dan melaporkan keempat pesanan manual sebagai sudah punya tagihan (dilewati)
    $this->artisan('pembayaran:backfill', ['--dry-run' => true])->expectsOutputToContain('(dilewati): 4')->assertSuccessful();
    $this->artisan('pembayaran:backfill')->expectsOutputToContain('(dilewati): 5')->assertSuccessful();

    $sesudah = [
        PesanProgram::query()->whereIn('id', [$lunas->id, $dp->id, $belum->id, $gratis->id])->orderBy('id')->get(['id', 'status', 'total_tagihan', 'total_dibayar', 'paid_at', 'lunas_at'])->toArray(),
        PembayaranPesanan::query()->whereIn('pesan_program_id', [$lunas->id, $dp->id, $belum->id, $gratis->id])->orderBy('id')->get()->toArray(),
    ];

    expect($sesudah[0])->toBe(array_values(array_filter($sebelum[0], fn ($b) => in_array($b['id'], [$lunas->id, $dp->id, $belum->id, $gratis->id], true))))
        ->and($sesudah[1])->toBe($sebelum[1])
        // Satu-satunya yang diproses adalah pesanan lama; tidak ada baris yang perlu rekonsiliasi untuk pesanan manual
        ->and(PembayaranPesanan::query()->where('perlu_rekonsiliasi', true)->whereIn('pesan_program_id', [$lunas->id, $dp->id, $belum->id, $gratis->id])->count())->toBe(0);

    $this->actingAs($this->superAdmin)->get(route('admin.pembayaran.rekonsiliasi.index'))->assertOk();
});

it('K3: pesanan manual tidak dianggap belum dimigrasi dan tagihannya tidak dihitung ulang oleh resolver', function () {
    $belum = manualPesanan($this, manualBelum(['jenis_bayar' => 'DP']));
    $dp = manualPesanan($this, ['jenis_bayar' => 'DP']);

    foreach ([$belum, $dp] as $pesanan) {
        $panel = PanelPembayaran::untuk($pesanan->fresh());
        expect($panel->belumDimigrasi)->toBeFalse()
            ->and($panel->totalTagihan)->toBe(1500000)
            ->and($pesanan->fresh()->totalTagihanEfektif())->toBe(1500000);
    }

    expect(PanelPembayaran::untuk($belum->fresh())->totalDibayar)->toBe(0)
        ->and(PanelPembayaran::untuk($dp->fresh())->totalDibayar)->toBe(500000)
        ->and($dp->fresh()->sisaTagihan())->toBe(1000000);
});

it('ekspor: sheet Pendaftar memuat sumber, metode bayar manual, no. kwitansi, dan diinput oleh', function () {
    $manual = manualPesanan($this, ['nama' => 'Manual Ekspor', 'jenis_bayar' => 'DP', 'no_kwitansi' => 'KW-DP-1', 'metode_bayar_manual' => 'tunai']);
    $this->actingAs($this->admin)->post(route('admin.pesan-program.pembayaran.store', $manual), [
        'jenis' => 'pelunasan', 'nominal' => '1000000', 'dibayar_at' => '2026-12-13', 'metode' => 'transfer_langsung', 'no_kwitansi' => 'KW-LUNAS-2',
    ])->assertSessionHasNoErrors();
    $belum = manualPesanan($this, manualBelum(['nama' => 'Manual Belum Ekspor']));
    $online = F::pesanan('FULL', ['nama' => 'Online Ekspor', 'payment_type' => 'qris', 'id_program' => $this->program->id]);

    $sheet = new PendaftarSheet('2026-12-01', '2026-12-31');
    $baris = $sheet->collection()->keyBy('nama');

    expect(PendaftarSheet::HEADINGS)->toContain('Sumber', 'Metode Bayar Manual', 'No Kwitansi', 'Diinput Oleh')
        ->and(array_slice(PendaftarSheet::HEADINGS, -4))->toBe(['Sumber', 'Metode Bayar Manual', 'No Kwitansi', 'Diinput Oleh'])
        ->and($baris['Manual Ekspor']['sumber'])->toBe('manual')
        ->and($baris['Manual Ekspor']['metode_bayar_manual'])->toBe('Tunai, Transfer langsung')
        ->and($baris['Manual Ekspor']['no_kwitansi'])->toBe('KW-DP-1, KW-LUNAS-2')
        ->and($baris['Manual Ekspor']['diinput_oleh'])->toBe($this->admin->name)
        ->and($baris['Manual Ekspor']['jenis_pembayaran'])->toBe('manual')
        ->and($baris['Manual Belum Ekspor']['sumber'])->toBe('manual')
        ->and($baris['Manual Belum Ekspor']['metode_bayar_manual'])->toBeNull()
        ->and($baris['Online Ekspor']['sumber'])->toBe('online')
        ->and($baris['Online Ekspor']['diinput_oleh'])->toBeNull()
        // Baris peta ke kolom dalam urutan yang sama dengan judul
        ->and(count($sheet->map($manual->fresh()->load(['program', 'pembuat', 'pembayaran']))))->toBe(count(PendaftarSheet::HEADINGS));
});

it('ekspor: pembayaran manual muncul di sheet Pembayaran dengan sumber manual dan pencatatnya', function () {
    $manual = manualPesanan($this, ['no_kwitansi' => 'KW-9']);

    $sheet = new App\Exports\Sheets\PembayaranSheet('2026-12-01', '2026-12-31');
    $baris = $sheet->query()->get()->map(fn ($b) => $sheet->baris($b))->sole();

    expect($baris['order_id'])->toBe((string) $manual->order_id)
        ->and($baris['sumber'])->toBe('manual')
        ->and($baris['jenis'])->toBe('penuh')
        ->and($baris['nominal'])->toBe(1500000)
        ->and($baris['metode'])->toBe('tunai')
        ->and($baris['no_kwitansi'])->toBe('KW-9')
        ->and($baris['dicatat_oleh'])->toBe($this->admin->name);
});

it('detail pesanan manual memuat pembuat, catatan admin, dan alasan harga khusus, tanpa baris Midtrans Status', function () {
    $pesanan = M::pesananManual($this->superAdmin, ['catatan_admin' => "Bayar di lokasi\nBandung", 'harga_khusus' => 1000000, 'alasan_harga_khusus' => 'Nego instansi'], $this->program, $this->jadwal);

    $this->actingAs($this->admin)->get(route('admin.pesan-program.show', $pesanan))
        ->assertOk()
        ->assertSee('Diinput oleh')
        ->assertSee(e($this->superAdmin->name), false)
        ->assertSee('Bayar di lokasi')
        ->assertSee('Nego instansi')
        ->assertDontSee('Midtrans Status');
});
