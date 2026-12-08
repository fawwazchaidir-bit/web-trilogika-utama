<?php

use App\Models\PesanProgram;
use App\Models\Program;
use App\Models\ProgramSchedule;
use App\Models\PromoCode;
use App\Models\ReferralCode;
use App\Models\User;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Validator as BaseValidator;
use Midtrans\Config as MidtransConfig;
use Midtrans\MT_Tests;
use Spatie\Permission\Models\Role;

require_once __DIR__.'/../../Support/MT_Tests.php';

/**
 * PR-5, temuan R3, R4, R5:
 *  - R3: kode promo dan kode referral tidak boleh kembar (tanpa membedakan huruf besar/kecil),
 *    termasuk pada generator kode otomatis.
 *  - R4: diskon/cashback persen maksimal 100 dan tidak pernah melebihi harga.
 *  - R5: laporan cashback memakai MidtransPaymentService::PAID_STATUSES (termasuk status lama full/dp).
 */
beforeEach(function () {
    foreach (['super-admin', 'admin', 'alumni', 'guest'] as $nama) {
        Role::findOrCreate($nama);
    }
    $this->admin = User::factory()->create();
    $this->admin->assignRole('super-admin');
});

function pr5Promo(array $atribut = []): PromoCode
{
    return PromoCode::create(array_merge([
        'code' => 'HEMAT10', 'name' => 'Hemat', 'value' => 10, 'is_percentage' => true,
        'is_active' => true, 'used_count' => 0, 'created_by' => User::factory()->create()->id,
    ], $atribut));
}

function pr5Referral(array $atribut = []): ReferralCode
{
    return ReferralCode::create(array_merge([
        'code' => 'REFA', 'type' => 'cashback', 'name' => 'Ref', 'value' => 5, 'is_percentage' => true,
        'is_active' => true, 'used_count' => 0, 'created_by' => User::factory()->create()->id,
    ], $atribut));
}

// ---------------------------------------------------------------------------
// R3: keunikan kode lintas tabel
// ---------------------------------------------------------------------------

test('R3: kode promo baru yang sama dengan kode referral ditolak', function () {
    pr5Referral(['code' => 'ALUMNI1']);

    $this->actingAs($this->admin)->post(route('admin.promo-code.store'), [
        'code' => 'ALUMNI1', 'name' => 'Promo', 'value' => 10000,
    ])->assertSessionHasErrors('code');

    expect(PromoCode::count())->toBe(0);
});

test('R3: perbandingan lintas tabel tidak membedakan huruf besar/kecil', function () {
    pr5Referral(['code' => 'ALUMNI1']);

    $this->actingAs($this->admin)->post(route('admin.promo-code.store'), [
        'code' => 'alumni1', 'name' => 'Promo', 'value' => 10000,
    ])->assertSessionHasErrors('code');

    expect(PromoCode::count())->toBe(0);
});

test('R3: kode promo yang tidak kembar tetap bisa dibuat (disimpan huruf besar)', function () {
    pr5Referral(['code' => 'ALUMNI1']);

    $this->actingAs($this->admin)->post(route('admin.promo-code.store'), [
        'code' => 'promo-baru', 'name' => 'Promo', 'value' => 10000,
    ])->assertSessionHasNoErrors()->assertRedirect(route('admin.promo-code.index'));

    expect(PromoCode::where('code', 'PROMO-BARU')->exists())->toBeTrue();
});

test('R3: mengganti kode promo menjadi kode referral yang ada ditolak', function () {
    pr5Referral(['code' => 'ALUMNI1']);
    $promo = pr5Promo(['code' => 'PROMO1']);

    $this->actingAs($this->admin)->put(route('admin.promo-code.update', $promo), [
        'code' => 'Alumni1', 'name' => 'Promo', 'value' => 10000,
    ])->assertSessionHasErrors('code');

    expect($promo->fresh()->code)->toBe('PROMO1');
});

test('R3: mengganti kode referral menjadi kode promo yang ada ditolak', function () {
    pr5Promo(['code' => 'PROMO1']);
    $referral = pr5Referral(['code' => 'ALUMNI1']);

    $this->actingAs($this->admin)->put(route('admin.referral-code.update', $referral), [
        'code' => 'promo1', 'name' => 'Ref', 'type' => 'cashback', 'value' => 5,
    ])->assertSessionHasErrors('code');

    expect($referral->fresh()->code)->toBe('ALUMNI1');
});

test('R3: mengedit kode yang sudah kembar (data lama) tanpa mengganti kodenya tetap bisa disimpan', function () {
    pr5Promo(['code' => 'SAMA']);
    $referral = pr5Referral(['code' => 'SAMA']);

    $this->actingAs($this->admin)->put(route('admin.referral-code.update', $referral), [
        'code' => 'sama', 'name' => 'Nama Baru', 'type' => 'cashback', 'value' => 7,
    ])->assertSessionHasNoErrors();

    expect($referral->fresh()->name)->toBe('Nama Baru');
});

test('R3: generator kode referral otomatis melewati kode yang sudah dipakai promo', function () {
    pr5Promo(['code' => 'BUDISA', 'is_percentage' => false, 'value' => 1000]);
    pr5Promo(['code' => 'BUDISA1', 'is_percentage' => false, 'value' => 1000]);
    $budi = User::factory()->create(['name' => 'Budi Santoso']);

    $this->actingAs($this->admin)->post(route('admin.referral-code.store'), [
        'selection_type' => 'existing', 'user_id' => $budi->id, 'type' => 'cashback', 'value' => 5,
    ])->assertSessionHasNoErrors();

    $kode = ReferralCode::where('user_id', $budi->id)->value('code');
    expect($kode)->toBe('BUDISA2');
});

test('R3: kode referral hasil generator tidak tertimpa promo saat dicek publik', function () {
    pr5Promo(['code' => 'DEWIAN', 'is_percentage' => false, 'value' => 1000]);
    $dewi = User::factory()->create(['name' => 'Dewi Anggraini']);
    $program = Program::create(['title' => 'Program Uji', 'harga' => 1000000, 'content' => 'x', 'status' => 'active']);

    $this->actingAs($this->admin)->post(route('admin.referral-code.store'), [
        'selection_type' => 'existing', 'user_id' => $dewi->id, 'type' => 'cashback', 'value' => 5,
        'is_percentage' => 'on', 'is_active' => 'on',
    ])->assertSessionHasNoErrors();

    $kode = ReferralCode::where('user_id', $dewi->id)->value('code');
    expect($kode)->toBe('DEWIAN1');

    // Alumni tetap mendapat cashback: kode referral dikenali sebagai referral, bukan promo
    $this->postJson(route('promo-code.validate'), ['code' => $kode, 'price' => 1000000, 'program_id' => $program->id])
        ->assertOk()
        ->assertJsonPath('type', 'referral')
        ->assertJsonPath('cashback_amount', 50000);
});

// ---------------------------------------------------------------------------
// R4: persen maksimal 100 dan diskon tidak melebihi harga
// ---------------------------------------------------------------------------

test('R4: kode promo persen di atas 100 ditolak, 100 dan nominal besar diterima', function () {
    $this->actingAs($this->admin)->post(route('admin.promo-code.store'), [
        'code' => 'PERSEN150', 'name' => 'Promo', 'value' => 150, 'is_percentage' => 'on',
    ])->assertSessionHasErrors('value');
    expect(PromoCode::count())->toBe(0);

    $this->actingAs($this->admin)->post(route('admin.promo-code.store'), [
        'code' => 'PERSEN100', 'name' => 'Promo', 'value' => 100, 'is_percentage' => 'on',
    ])->assertSessionHasNoErrors();

    // Nominal rupiah (checkbox persen tidak dikirim) tidak dibatasi 100
    $this->actingAs($this->admin)->post(route('admin.promo-code.store'), [
        'code' => 'NOMINAL', 'name' => 'Promo', 'value' => 150000,
    ])->assertSessionHasNoErrors();

    expect(PromoCode::pluck('code')->sort()->values()->all())->toBe(['NOMINAL', 'PERSEN100']);
});

test('R4: mengubah kode promo menjadi persen di atas 100 ditolak', function () {
    $promo = pr5Promo(['code' => 'EDIT1', 'is_percentage' => false, 'value' => 150000]);

    $this->actingAs($this->admin)->put(route('admin.promo-code.update', $promo), [
        'code' => 'EDIT1', 'name' => 'Promo', 'value' => 150000, 'is_percentage' => 'on',
    ])->assertSessionHasErrors('value');

    expect((float) $promo->fresh()->value)->toBe(150000.0)
        ->and($promo->fresh()->is_percentage)->toBeFalse();
});

test('R4: kode referral persen di atas 100 ditolak saat dibuat dan saat diubah', function () {
    $budi = User::factory()->create(['name' => 'Budi Santoso']);

    $this->actingAs($this->admin)->post(route('admin.referral-code.store'), [
        'selection_type' => 'existing', 'user_id' => $budi->id, 'type' => 'cashback', 'value' => 150, 'is_percentage' => 'on',
    ])->assertSessionHasErrors('value');
    expect(ReferralCode::count())->toBe(0);

    $referral = pr5Referral(['code' => 'REFEDIT', 'is_percentage' => false, 'value' => 150000]);

    $this->actingAs($this->admin)->put(route('admin.referral-code.update', $referral), [
        'code' => 'REFEDIT', 'name' => 'Ref', 'type' => 'cashback', 'value' => 150, 'is_percentage' => 'on',
    ])->assertSessionHasErrors('value');

    // 100 persen dan nominal besar tetap boleh
    $this->actingAs($this->admin)->put(route('admin.referral-code.update', $referral), [
        'code' => 'REFEDIT', 'name' => 'Ref', 'type' => 'cashback', 'value' => 100, 'is_percentage' => 'on',
    ])->assertSessionHasNoErrors();
    $this->actingAs($this->admin)->put(route('admin.referral-code.update', $referral), [
        'code' => 'REFEDIT', 'name' => 'Ref', 'type' => 'cashback', 'value' => 150000,
    ])->assertSessionHasNoErrors();
});

test('R4: calculateDiscount membatasi persen di atas 100 (data lama) sebesar harga', function () {
    $promo = pr5Promo(['code' => 'LAMA1', 'value' => 150]);
    $referral = pr5Referral(['code' => 'LAMA2', 'value' => 250]);

    expect((float) $promo->calculateDiscount(1000000))->toBe(1000000.0)
        ->and((float) $referral->calculateDiscount(1000000))->toBe(1000000.0)
        // Persen normal dan nominal tidak berubah
        ->and((float) pr5Promo(['code' => 'N1', 'value' => 12.5])->calculateDiscount(999999))->toBe(125000.0)
        ->and((float) pr5Promo(['code' => 'N2', 'value' => 5000000, 'is_percentage' => false])->calculateDiscount(1000000))->toBe(1000000.0);
});

test('R4: validasi publik tidak menampilkan potongan/cashback melebihi harga', function () {
    $program = Program::create(['title' => 'Program Uji', 'harga' => 1000000, 'content' => 'x', 'status' => 'active']);
    pr5Promo(['code' => 'PROMO200', 'value' => 200]);
    pr5Referral(['code' => 'REF200', 'value' => 200]);

    $this->postJson(route('promo-code.validate'), ['code' => 'PROMO200', 'price' => 1000000, 'program_id' => $program->id])
        ->assertOk()->assertJsonPath('discount_amount', 1000000)->assertJsonPath('final_price', 0);

    $this->postJson(route('promo-code.validate'), ['code' => 'REF200', 'price' => 1000000, 'program_id' => $program->id])
        ->assertOk()->assertJsonPath('cashback_amount', 1000000);
});

test('R4: pendaftaran dengan referral persen 200 (data lama) mencatat cashback paling besar sebesar harga', function () {
    config(['tracking.meta_pixel.enabled' => false]);
    config(['midtrans.server_key' => 'SB-Mid-server-TEST']);
    MidtransConfig::$serverKey = 'SB-Mid-server-TEST';
    Validator::resolver(fn ($translator, $data, $rules, $messages, $attributes) => new class($translator, $data, $rules, $messages, $attributes) extends BaseValidator
    {
        public function validateEmail($attribute, $value, $parameters)
        {
            return parent::validateEmail($attribute, $value, ['rfc']);
        }
    });
    MT_Tests::reset();
    MT_Tests::$stubHttp = true;
    MT_Tests::$stubHttpStatus = 201;
    MT_Tests::$stubHttpResponse = json_encode(['token' => 'snap-token-uji', 'redirect_url' => 'https://example.test/pay']);

    $program = Program::create([
        'title' => 'Program Uji', 'slug' => 'program-uji', 'link' => 'program-uji',
        'harga' => 1000000, 'harga_dp' => 300000, 'content' => 'c', 'image' => 'i.jpg', 'rundown' => 'r.jpg', 'status' => 'active',
    ]);
    $schedule = ProgramSchedule::create([
        'program_id' => $program->id, 'start_time' => now()->addDays(10)->format('Y-m-d H:i:s'),
        'end_time' => now()->addDays(11)->format('Y-m-d H:i:s'), 'quota' => 10, 'status' => 'open',
    ]);
    $referral = pr5Referral(['code' => 'REF200', 'value' => 200]);

    $this->postJson(route('pesan.program.store'), [
        'nama' => 'Peserta Uji', 'email' => 'peserta@gmail.com', 'no_hp' => '081234567890',
        'tempat_lahir' => 'Yogyakarta', 'tgl_lahir' => '1995-01-01', 'jenis_kelamin' => 'L',
        'profesi' => 'Guru', 'instansi' => 'SMA 1', 'alamat_ktp' => 'Jl. Uji KTP', 'alamat_domisili' => 'Jl. Uji',
        'pendidikan' => 'S1', 'nama_sekolah' => 'UGM',
        'id_program' => $program->id, 'program_schedule_id' => $schedule->id,
        'harga' => 'FULL', 'payment_method' => 'bank_transfer',
        'promo_code' => 'REF200', 'referral_code_id' => $referral->id,
    ])->assertOk()->assertJson(['success' => true]);

    $order = PesanProgram::firstOrFail();
    expect((float) $order->cashback_amount)->toBe(1000000.0);

    MT_Tests::reset();
});

// ---------------------------------------------------------------------------
// R5: laporan cashback memakai PAID_STATUSES
// ---------------------------------------------------------------------------

function pr5PesananCashback(ReferralCode $kode, string $nama, string $status, int $cashback = 50000, bool $transfer = false): PesanProgram
{
    $program = Program::first() ?? Program::create(['title' => 'Program Uji', 'harga' => 1000000, 'content' => 'x', 'status' => 'active']);
    $order = PesanProgram::create([
        'id_program' => $program->id, 'nama' => $nama, 'email' => strtolower($nama).'@example.com', 'no_hp' => '0812',
        'tempat_lahir' => 'Yogyakarta', 'tgl_lahir' => '1995-01-01', 'jenis_kelamin' => 'L',
        'alamat_ktp' => 'Jl. Uji', 'alamat_domisili' => 'Jl. Uji', 'pendidikan' => 'S1',
    ]);
    $order->forceFill([
        'status' => $status, 'harga' => 1000000, 'cashback_amount' => $cashback,
        'referral_code_id' => $kode->id, 'cashback_transferred' => $transfer,
    ])->save();

    return $order;
}

/** Satu kode referral dengan order lunas (4 bentuk status) dan order yang tidak boleh dihitung. */
function pr5SiapkanLaporan(): ReferralCode
{
    $kode = pr5Referral(['code' => 'CB', 'user_id' => User::factory()->create()->id]);
    pr5PesananCashback($kode, 'Satu', 'paid_full');
    pr5PesananCashback($kode, 'Dua', 'paid_dp');
    pr5PesananCashback($kode, 'Tiga', 'full');
    pr5PesananCashback($kode, 'Empat', 'dp', 50000, true);
    pr5PesananCashback($kode, 'Lima', 'process_full');
    pr5PesananCashback($kode, 'Enam', 'canceled');

    return $kode;
}

test('R5: ringkasan laporan cashback menghitung order berstatus lama full/dp', function () {
    pr5SiapkanLaporan();

    $res = $this->actingAs($this->admin)->get(route('admin.cashback-report.index'))->assertOk();

    expect((float) $res->viewData('totalCashback'))->toBe(200000.0)
        ->and((float) $res->viewData('transferredCashback'))->toBe(50000.0)
        ->and((float) $res->viewData('pendingCashback'))->toBe(150000.0)
        ->and($res->viewData('totalTransactions'))->toBe(4)
        ->and($res->viewData('uniqueOwners'))->toBe(1);
});

test('R5: laporan cashback hanya berisi order lama full/dp bila itu satu-satunya yang lunas', function () {
    $kode = pr5Referral(['code' => 'CBLAMA']);
    pr5PesananCashback($kode, 'Lama', 'full');

    $res = $this->actingAs($this->admin)->get(route('admin.cashback-report.index'))->assertOk();

    expect((float) $res->viewData('totalCashback'))->toBe(50000.0)
        ->and($res->viewData('uniqueOwners'))->toBe(1);
});

test('R5: tabel ringkasan per pemilik dan transaksi detail memuat order status lama', function () {
    $kode = pr5SiapkanLaporan();
    $ajax = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'];

    $ringkasan = $this->actingAs($this->admin)->withHeaders($ajax)
        ->get(route('admin.cashback-report.summary-data').'?draw=1&start=0&length=10')->assertOk()->json('data');
    expect($ringkasan)->toHaveCount(1)
        ->and($ringkasan[0]['total_usage'])->toBe(4)
        ->and($ringkasan[0]['total_cashback_raw'])->toEqual(200000);

    $transaksi = $this->actingAs($this->admin)->withHeaders($ajax)
        ->get(route('admin.cashback-report.transactions-data', $kode).'?draw=1&start=0&length=10')->assertOk()->json('data');
    expect(collect($transaksi)->pluck('nama')->sort()->values()->all())->toBe(['Dua', 'Empat', 'Satu', 'Tiga']);

    $detail = $this->actingAs($this->admin)->get(route('admin.cashback-report.detail', $kode))->assertOk();
    expect((float) $detail->viewData('totalCashback'))->toBe(200000.0)
        ->and((float) $detail->viewData('pendingCashback'))->toBe(150000.0);
});

test('R5: tandai semua sudah transfer ikut menandai order berstatus lama', function () {
    $kode = pr5SiapkanLaporan();

    $this->actingAs($this->admin)->postJson(route('admin.cashback-report.mark-all-transferred', $kode))
        ->assertOk()->assertJsonPath('message', '3 cashback berhasil ditandai sudah ditransfer');

    // Order yang belum lunas tidak tersentuh
    expect(PesanProgram::where('referral_code_id', $kode->id)->where('cashback_transferred', false)->pluck('status')->sort()->values()->all())
        ->toBe(['canceled', 'process_full']);
});

test('R5: laporan cashback lama (satu baris per pesanan) memuat status lama dan lencananya benar', function () {
    pr5SiapkanLaporan();

    $html = $this->actingAs($this->admin)->get(route('admin.referral-code.cashback-report'))->assertOk();
    expect($html->viewData('totalTransactions'))->toBe(4)
        ->and((float) $html->viewData('totalCashback'))->toBe(200000.0);

    $rows = $this->actingAs($this->admin)
        ->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'])
        ->get(route('admin.referral-code.cashback-report').'?draw=1&start=0&length=10')->assertOk()->json('data');

    $lencana = collect($rows)->pluck('status_badge', 'nama');
    expect($lencana)->toHaveCount(4)
        ->and($lencana['Satu'])->toContain('Lunas')
        ->and($lencana['Tiga'])->toContain('Lunas')   // status lama 'full'
        ->and($lencana['Dua'])->toContain('DP')
        ->and($lencana['Empat'])->toContain('DP');    // status lama 'dp'
});

test('R5: dashboard alumni menghitung order berstatus lama full/dp dan lencananya benar', function () {
    $alumni = User::factory()->create();
    $alumni->assignRole('alumni');
    $kode = pr5Referral(['code' => 'ALUMDASH', 'user_id' => $alumni->id]);
    pr5PesananCashback($kode, 'Satu', 'paid_full');
    pr5PesananCashback($kode, 'Dua', 'paid_dp');
    pr5PesananCashback($kode, 'Tiga', 'full');
    pr5PesananCashback($kode, 'Empat', 'dp', 50000, true);
    pr5PesananCashback($kode, 'Lima', 'process_full');
    pr5PesananCashback($kode, 'Enam', 'canceled');

    $res = $this->actingAs($alumni)->get(route('alumni.dashboard'))->assertOk();

    // Angka dashboard alumni sama dengan laporan admin (4 order lunas/DP, termasuk status lama)
    expect((float) $res->viewData('totalCashback'))->toBe(200000.0)
        ->and($res->viewData('totalUsage'))->toBe(4)
        ->and($res->viewData('recentTransactions'))->toHaveCount(4);

    // Status lama 'full' tampil sebagai Lunas, 'dp' tetap DP
    $res->assertSee('Lunas', false);
    $barisLunas = $res->viewData('recentTransactions')
        ->filter(fn ($tx) => in_array($tx->status, ['paid_full', 'full'], true))->count();
    expect($barisLunas)->toBe(2)
        ->and(substr_count($res->getContent(), '<span class="badge bg-success">Lunas</span>'))->toBe(2)
        ->and(substr_count($res->getContent(), '<span class="badge bg-info">DP</span>'))->toBe(2);
});
