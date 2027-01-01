<?php

use App\Helpers\MetaPixelHelper;
use App\Models\PesanProgram;
use App\Services\Payment\MidtransPaymentService;
use App\Support\DashboardMetrics;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Midtrans\Config as MidtransConfig;
use Midtrans\MT_Tests;
use Tests\Support\ManualFixtures as M;
use Tests\Support\PembayaranFixtures as F;

require_once __DIR__.'/../../Support/MT_Tests.php';

/**
 * Butir 4 dan 5 spesifikasi: pesanan manual TIDAK PERNAH menyentuh Midtrans (simpan, detail, edit, sinkron terjadwal,
 * Tandai batal massal, webhook, halaman sukses, Meta Pixel), dan halaman bayar peserta tidak membuat Snap melainkan
 * meminta peserta menghubungi admin.
 *
 * Bukti utamanya di tingkat SDK: HTTP Midtrans di-stub (MT_Tests) dan $lastHttpRequest harus tetap null. Tes kontrol
 * positif membuktikan stub itu memang melihat panggilan untuk pesanan ONLINE, sehingga null bukan karena stub rusak.
 */
const KUNCI_SERVER_UJI = 'SB-Mid-server-TEST';

beforeEach(function () {
    F::siapkanPeran();
    $this->travelTo(Carbon::parse('2026-12-14 10:00:00', config('app.timezone')));
    Cache::flush();

    config(['midtrans.server_key' => KUNCI_SERVER_UJI, 'tracking.meta_pixel.enabled' => false]);
    MidtransConfig::$serverKey = KUNCI_SERVER_UJI;

    // Midtrans menjawab "transaksi tidak ada" untuk panggilan apa pun yang sampai ke sana
    MT_Tests::reset();
    MT_Tests::$stubHttp = true;
    MT_Tests::$stubHttpStatus = 200;
    MT_Tests::$stubHttpResponse = json_encode(['status_code' => '404', 'status_message' => "Transaction doesn't exist."]);

    $this->admin = F::admin();
    $this->superAdmin = F::superAdmin();
    $this->program = M::program();
    $this->jadwal = M::jadwal($this->program);
});

afterEach(function () {
    MT_Tests::reset();
});

/** Pesanan manual yang BELUM bayar, dibuat lewat action. */
function manualBelumBayar($uji, array $o = []): PesanProgram
{
    return M::pesananManual($uji->admin, $o + [
        'status_bayar' => 'belum', 'metode_bayar_manual' => null, 'tanggal_bayar' => null,
        'email' => 'belum.'.uniqid().'@domain-tidak-ada-xyz.test',
    ], $uji->program, $uji->jadwal);
}

/** Pesanan online yang menunggu bayar (kontrol positif: Midtrans memang ditanya). */
function onlineMenunggu(array $atribut = []): PesanProgram
{
    return F::pesanan('FULL', $atribut + ['payment_type' => null, 'midtrans_status' => 'pending']);
}

it('kontrol positif: pesanan online memang ditanyakan ke Midtrans lewat sinkron dan stub mencatatnya', function () {
    $online = onlineMenunggu();

    app(MidtransPaymentService::class)->sync($online);

    expect(MT_Tests::$lastHttpRequest)->not->toBeNull()
        ->and(MT_Tests::$lastHttpRequest['url'])->toContain((string) $online->order_id);
});

it('butir 4: menyimpan pendaftar manual (FULL sudah bayar, DP belum bayar, Rp0) tidak memanggil Midtrans', function () {
    $promo = M::promo(['code' => 'GRATIS100', 'value' => 100]);

    $this->actingAs($this->admin)->post(route('admin.pesan-program.store'), M::data($this->program, $this->jadwal, ['email' => 'a@domain-tidak-ada-xyz.test']))->assertSessionHasNoErrors();
    $this->actingAs($this->admin)->post(route('admin.pesan-program.store'), M::data($this->program, $this->jadwal, [
        'email' => 'b@domain-tidak-ada-xyz.test', 'jenis_bayar' => 'DP', 'status_bayar' => 'belum',
    ]))->assertSessionHasNoErrors();
    $this->actingAs($this->admin)->post(route('admin.pesan-program.store'), M::data($this->program, $this->jadwal, [
        'email' => 'c@domain-tidak-ada-xyz.test', 'promo_code' => $promo->code, 'promo_code_id' => $promo->id,
    ]))->assertSessionHasNoErrors();

    expect(PesanProgram::query()->count())->toBe(3)
        ->and(PesanProgram::query()->whereNotNull('snap_token')->count())->toBe(0)
        ->and(MT_Tests::$lastHttpRequest)->toBeNull();
});

it('butir 4: halaman detail pesanan manual tidak memanggil Midtrans dan menyembunyikan informasinya', function () {
    $manual = manualBelumBayar($this);
    $this->partialMock(MidtransPaymentService::class, fn ($mock) => $mock->shouldNotReceive('sync')->shouldNotReceive('fetchStatus'));

    $html = $this->actingAs($this->admin)->get(route('admin.pesan-program.show', $manual))->assertOk()->getContent();

    expect(MT_Tests::$lastHttpRequest)->toBeNull()
        ->and($html)->toContain('data-sumber-manual')
        ->and($html)->toContain('Diinput oleh')
        ->and($html)->toContain(e($this->admin->name))
        ->and($html)->not->toContain('Midtrans Status');
});

it('kontrol positif: halaman detail pesanan online memanggil sinkron Midtrans', function () {
    $online = onlineMenunggu();
    $this->partialMock(MidtransPaymentService::class, fn ($mock) => $mock->shouldReceive('sync')->once()->andReturn('pending'));

    $this->actingAs($this->admin)->get(route('admin.pesan-program.show', $online))->assertOk()->assertSee('Midtrans Status');
});

it('butir 4: halaman edit pesanan manual tidak memanggil Midtrans dan berlabel "Manual (tanpa Midtrans)"', function () {
    $manual = manualBelumBayar($this);
    $this->partialMock(MidtransPaymentService::class, fn ($mock) => $mock->shouldNotReceive('sync')->shouldNotReceive('fetchStatus'));

    $this->actingAs($this->admin)->get(route('admin.pesan-program.edit', $manual))
        ->assertOk()
        ->assertSee('Manual (tanpa Midtrans)');

    expect(MT_Tests::$lastHttpRequest)->toBeNull();
});

it('kontrol positif: halaman edit pesanan online menanyakan status ke Midtrans', function () {
    $online = onlineMenunggu();
    $this->partialMock(MidtransPaymentService::class, fn ($mock) => $mock->shouldReceive('fetchStatus')->once()->andReturn((object) ['transaction_status' => 'pending']));

    $this->actingAs($this->admin)->get(route('admin.pesan-program.edit', $online))->assertOk()->assertSee('pending');
});

it('butir 4: payments:sync-pending melewati pesanan manual dan tetap menyinkronkan pesanan online', function () {
    $manual = manualBelumBayar($this);
    $online = onlineMenunggu();
    $idOnline = $online->order_id;

    $this->artisan('payments:sync-pending')->expectsOutputToContain('Dicek: 1 pesanan')->assertSuccessful();

    // Hanya pesanan online yang ditanyakan; pesanan manual tidak disentuh sama sekali
    expect(MT_Tests::$lastHttpRequest['url'])->toContain((string) $idOnline)->not->toContain((string) $manual->order_id)
        ->and(PesanProgram::query()->find($manual->id)->payment_synced_at)->toBeNull()
        ->and(PesanProgram::query()->find($manual->id)->status)->toBe('process_full');
});

it('butir 4: payments:sync-pending tanpa pesanan online sama sekali tidak memanggil Midtrans', function () {
    manualBelumBayar($this);
    manualBelumBayar($this, ['jenis_bayar' => 'DP']);

    $this->artisan('payments:sync-pending')->expectsOutputToContain('Dicek: 0 pesanan')->assertSuccessful();

    expect(MT_Tests::$lastHttpRequest)->toBeNull();
});

it('butir 4: Tandai batal massal tidak menyentuh pesanan manual yang sudah berumur lebih dari 72 jam', function () {
    $manual = manualBelumBayar($this);
    $manualDp = manualBelumBayar($this, ['jenis_bayar' => 'DP']);
    $online = onlineMenunggu();
    PesanProgram::query()->update(['created_at' => now()->subDays(10)]);

    expect(DashboardMetrics::menggantung()->pluck('id')->all())->toBe([$online->id]);

    $this->actingAs($this->superAdmin)->post(route('admin.dashboard.tandai-batal-menggantung'))->assertRedirect();

    // Online ditanyakan lalu dibatalkan (Midtrans: transaksi tidak ada); manual tidak ditanyakan dan tidak dibatalkan
    expect(MT_Tests::$lastHttpRequest['url'])->toContain((string) $online->order_id)
        ->and(PesanProgram::query()->find($online->id)->status)->toBe('canceled')
        ->and(PesanProgram::query()->find($manual->id)->status)->toBe('process_full')
        ->and(PesanProgram::query()->find($manualDp->id)->status)->toBe('process_dp');
});

it('butir 4: pengaman Tandai batal melewati pesanan manual yang lolos ke daftar kandidat', function () {
    $manual = manualBelumBayar($this);
    PesanProgram::query()->update(['created_at' => now()->subDays(10)]);

    $periksa = new ReflectionMethod(DashboardMetrics::class, 'periksaKeMidtrans');
    $periksa->setAccessible(true);
    $hasil = $periksa->invoke(null, collect([PesanProgram::query()->find($manual->id)]), 5.0);

    expect($hasil['aman'])->toBe([])
        ->and($hasil['batal_midtrans'])->toBe([])
        ->and($hasil['jadi_lunas'])->toBe([])
        ->and($hasil['perlu_dicek'])->toBe(1)
        ->and(MT_Tests::$lastHttpRequest)->toBeNull();
});

it('butir 4: pengaman Tandai batal melewati pesanan manual SEBELUM sync() dipanggil (lapis pertama, bukan hanya RESULT_MANUAL)', function () {
    // sync() sendiri sudah mengembalikan RESULT_MANUAL, dan hasil itu jatuh ke perlu_dicek yang sama dengan pengaman; tes di
    // atas tidak bisa membedakan keduanya. Di sini sync() tidak boleh disentuh sama sekali untuk pesanan manual.
    $manual = manualBelumBayar($this);
    PesanProgram::query()->update(['created_at' => now()->subDays(10)]);

    $this->mock(MidtransPaymentService::class, fn ($mock) => $mock->shouldNotReceive('sync'));

    $periksa = new ReflectionMethod(DashboardMetrics::class, 'periksaKeMidtrans');
    $periksa->setAccessible(true);
    $hasil = $periksa->invoke(null, collect([PesanProgram::query()->find($manual->id)]), 5.0);

    expect($hasil['perlu_dicek'])->toBe(1)
        ->and($hasil['diperiksa'])->toBe(1)
        ->and($hasil['aman'])->toBe([]);
});

it('butir 4: sync dan apply (webhook) pada pesanan manual mengembalikan RESULT_MANUAL tanpa mengubah baris', function () {
    $manual = manualBelumBayar($this);
    $layanan = app(MidtransPaymentService::class);

    $settlement = (object) [
        'order_id' => $manual->order_id, 'transaction_status' => 'settlement', 'fraud_status' => 'accept',
        'gross_amount' => '1500000.00', 'payment_type' => 'qris', 'settlement_time' => '2026-12-14 09:00:00',
    ];

    expect($layanan->sync($manual))->toBe(MidtransPaymentService::RESULT_MANUAL)
        ->and($layanan->apply($manual, $settlement))->toBe(MidtransPaymentService::RESULT_MANUAL);

    $segar = PesanProgram::query()->find($manual->id);
    expect($segar->status)->toBe('process_full')
        ->and($segar->payment_type)->toBe('manual')
        ->and($segar->midtrans_status)->toBe('manual')
        ->and($segar->payment_synced_at)->toBeNull()
        ->and($segar->total_dibayar)->toBe(0)
        ->and($segar->pembayaran()->count())->toBe(0)
        ->and(MT_Tests::$lastHttpRequest)->toBeNull();
});

it('butir 4: webhook Midtrans bertanda tangan sah untuk order_id pesanan manual diabaikan', function () {
    $manual = manualBelumBayar($this);
    $payload = ['order_id' => $manual->order_id, 'status_code' => '200', 'gross_amount' => '1500000.00', 'transaction_status' => 'settlement'];
    $payload['signature_key'] = hash('sha512', $payload['order_id'].$payload['status_code'].$payload['gross_amount'].KUNCI_SERVER_UJI);

    $this->postJson(route('midtrans.notification'), $payload)
        ->assertOk()
        ->assertJson(['result' => MidtransPaymentService::RESULT_MANUAL]);

    expect(PesanProgram::query()->find($manual->id)->status)->toBe('process_full')
        ->and(MT_Tests::$lastHttpRequest)->toBeNull();
});

it('butir 4: endpoint sukses browser untuk pesanan manual tidak menaikkan status', function () {
    $manual = manualBelumBayar($this);

    $this->postJson(route('pay.success', $manual))->assertOk()->assertJson(['result' => 'manual', 'paid' => false]);

    expect(PesanProgram::query()->find($manual->id)->status)->toBe('process_full')
        ->and(MT_Tests::$lastHttpRequest)->toBeNull();
});

it('Meta Pixel tidak mengirim event apa pun untuk pesanan manual, tetapi tetap untuk pesanan online', function () {
    config(['tracking.meta_pixel.enabled' => true, 'tracking.meta_pixel.allow_non_production' => true, 'tracking.meta_pixel.pixel_id' => '1234567890']);

    $manual = manualBelumBayar($this);
    $manualLunas = M::pesananManual($this->admin, ['email' => 'lunas.pixel@domain-tidak-ada-xyz.test'], $this->program, $this->jadwal);
    $online = onlineMenunggu();

    $program = $this->program;

    foreach ([$manual, $manualLunas] as $pesanan) {
        expect(MetaPixelHelper::lead($pesanan, $program))->toBeNull()
            ->and(MetaPixelHelper::initiateCheckout($pesanan, $program))->toBeNull()
            ->and(MetaPixelHelper::purchase($pesanan, $program))->toBeNull()
            ->and(MetaPixelHelper::completeRegistration($pesanan, $program))->toBeNull();
    }

    // Kontrol positif: konfigurasi pixel di atas memang aktif untuk pesanan online
    expect(MetaPixelHelper::lead($online, $program))->not->toBeNull()
        ->and(MetaPixelHelper::initiateCheckout($online, $program))->not->toBeNull();
});

it('Meta Pixel juga tidak mengirim event untuk pesanan manual Rp0 (bertipe free, tetapi diinput admin)', function () {
    config(['tracking.meta_pixel.enabled' => true, 'tracking.meta_pixel.allow_non_production' => true, 'tracking.meta_pixel.pixel_id' => '1234567890']);

    $gratis = M::pesananManual($this->superAdmin, ['harga_khusus' => 0, 'alasan_harga_khusus' => 'Beasiswa', 'email' => 'gratis.pixel@domain-tidak-ada-xyz.test'], $this->program, $this->jadwal);
    $program = $this->program;

    // Pesanan Rp0 tetap bertipe free (aturan gratis yang ada), jadi penandanya adalah penginput (dibuat_oleh)
    expect($gratis->payment_type)->toBe('free')
        ->and($gratis->dibuat_oleh)->toBe($this->superAdmin->id);

    expect(MetaPixelHelper::lead($gratis, $program))->toBeNull()
        ->and(MetaPixelHelper::initiateCheckout($gratis, $program))->toBeNull()
        ->and(MetaPixelHelper::purchase($gratis, $program))->toBeNull()
        ->and(MetaPixelHelper::completeRegistration($gratis, $program))->toBeNull();

    // Kontrol positif: pesanan gratis PUBLIK (tanpa penginput) tetap mengirim CompleteRegistration
    $publikGratis = F::pesanan('FULL', ['payment_type' => 'free', 'status' => 'paid_full', 'harga' => 0, 'id_program' => $program->id]);
    expect(MetaPixelHelper::completeRegistration($publikGratis, $program))->not->toBeNull();
});

it('butir 5: halaman bayar pesanan manual belum bayar tidak membuat Snap dan meminta peserta menghubungi admin', function () {
    $manual = manualBelumBayar($this);

    $html = $this->get(route('pay.program', $manual->uuid))->assertOk()->getContent();

    expect($html)->toContain('Pembayaran untuk pendaftaran ini dilakukan langsung ke admin Trilogika. Hubungi admin.')
        ->and($html)->toContain('data-pembayaran-manual')
        ->and($html)->toContain('wa.me')
        // Tidak ada jalan masuk ke Snap: tombol bayar, modal S&K, skrip Snap, dan hitung mundur
        ->and($html)->not->toContain('termsModal')
        ->and($html)->not->toContain('Bayar sekarang')
        ->and($html)->not->toContain('snap.js')
        ->and($html)->not->toContain('id="countdown"')
        ->and($html)->not->toContain('Batas waktu pembayaran berakhir');

    expect(PesanProgram::query()->find($manual->id)->snap_token)->toBeNull()
        ->and(MT_Tests::$lastHttpRequest)->toBeNull();
});

it('butir 5: pesanan manual belum bayar yang berumur berhari-hari tetap menampilkan pesan hubungi admin, bukan "kedaluwarsa"', function () {
    $manual = manualBelumBayar($this);
    PesanProgram::query()->update(['created_at' => now()->subDays(30)]);

    $this->get(route('pay.program', $manual->uuid))->assertOk()
        ->assertSee('Pembayaran untuk pendaftaran ini dilakukan langsung ke admin Trilogika. Hubungi admin.')
        ->assertDontSee('Batas waktu pembayaran berakhir')
        ->assertDontSee('Daftar Ulang');
});

it('butir 5: halaman bayar pesanan manual yang sudah lunas dan yang baru DP tidak membuka Snap', function () {
    $lunas = M::pesananManual($this->admin, ['email' => 'lunas@domain-tidak-ada-xyz.test'], $this->program, $this->jadwal);
    $dp = M::pesananManual($this->admin, ['email' => 'dp@domain-tidak-ada-xyz.test', 'jenis_bayar' => 'DP'], $this->program, $this->jadwal);

    $this->get(route('pay.program', $lunas->uuid))->assertOk()
        ->assertSee('Pembayaran lunas')
        ->assertDontSee('termsModal')
        ->assertDontSee('data-pembayaran-manual', false);

    $this->get(route('pay.program', $dp->uuid))->assertOk()
        ->assertSee('Sisa pelunasan')
        ->assertDontSee('termsModal');

    expect(MT_Tests::$lastHttpRequest)->toBeNull();
});

it('kontrol positif: halaman bayar pesanan online yang menunggu memang memuat tombol bayar, modal S&K, dan Snap', function () {
    $online = onlineMenunggu();

    $html = $this->get(route('pay.program', $online->uuid))->assertOk()->getContent();

    expect($html)->toContain('termsModal')
        ->and($html)->toContain('Bayar')
        ->and($html)->toContain('snap')
        ->and($html)->not->toContain('data-pembayaran-manual');
});
