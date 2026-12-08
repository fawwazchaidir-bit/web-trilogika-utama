<?php

use App\Models\PesanProgram;
use App\Models\Program;
use App\Models\ProgramSchedule;
use App\Models\PromoCode;
use App\Models\User;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Validator as BaseValidator;
use Midtrans\Config as MidtransConfig;
use Midtrans\MT_Tests;

require_once __DIR__.'/../../Support/MT_Tests.php';

/**
 * Spesifikasi test 1: pesanan baru dari checkout menyimpan total_tagihan sekali saat dibuat.
 *  - FULL  : harga setelah promo;
 *  - DP    : harga program penuh (promo tidak berlaku untuk DP);
 *  - gratis: 0.
 * `harga` tetap nominal transaksi Midtrans pertama (tidak berubah arti), dan total_dibayar mulai dari 0.
 */
beforeEach(function () {
    config(['tracking.meta_pixel.enabled' => false]);
    config(['midtrans.server_key' => 'SB-Mid-server-TEST']);
    MidtransConfig::$serverKey = 'SB-Mid-server-TEST';

    // Aturan email:rfc,dns butuh jaringan; di tes cukup format RFC.
    Validator::resolver(fn ($translator, $data, $rules, $messages, $attributes) => new class($translator, $data, $rules, $messages, $attributes) extends BaseValidator
    {
        public function validateEmail($attribute, $value, $parameters)
        {
            return parent::validateEmail($attribute, $value, ['rfc']);
        }
    });

    MT_Tests::$stubHttp = true;
    MT_Tests::$stubHttpStatus = 201;
    MT_Tests::$stubHttpResponse = json_encode(['token' => 'snap-token-uji', 'redirect_url' => 'https://example.test/pay']);
});

afterEach(function () {
    MT_Tests::reset();
});

function programCheckout(array $atribut = []): array
{
    $program = Program::create(array_merge([
        'title' => 'Program Tagihan', 'slug' => 'program-tagihan', 'link' => 'program-tagihan',
        'harga' => 1500000, 'harga_dp' => 500000, 'content' => 'c',
        'image' => 'i.jpg', 'rundown' => 'r.jpg', 'status' => 'active',
    ], $atribut));
    $jadwal = ProgramSchedule::create([
        'program_id' => $program->id,
        'start_time' => '2027-03-15 08:00:00',
        'end_time' => '2027-03-16 16:00:00',
        'quota' => 10, 'status' => 'open',
    ]);

    return [$program, $jadwal];
}

function daftarCheckout(Program $program, ProgramSchedule $jadwal, array $tambahan = []): PesanProgram
{
    test()->postJson(route('pesan.program.store'), array_merge([
        'nama' => 'Peserta Uji', 'email' => 'peserta@gmail.com', 'no_hp' => '081234567890',
        'tempat_lahir' => 'Yogyakarta', 'tgl_lahir' => '1995-01-01', 'jenis_kelamin' => 'L',
        'profesi' => 'Guru', 'instansi' => 'SMA 1', 'alamat_ktp' => 'Jl. Uji KTP', 'alamat_domisili' => 'Jl. Uji',
        'pendidikan' => 'S1', 'nama_sekolah' => 'UGM',
        'id_program' => $program->id, 'program_schedule_id' => $jadwal->id,
        'harga' => 'FULL', 'payment_method' => 'bank_transfer',
    ], $tambahan))->assertOk()->assertJson(['success' => true]);

    return PesanProgram::query()->latest('id')->firstOrFail();
}

it('mengisi total_tagihan pesanan FULL dengan harga program', function () {
    [$program, $jadwal] = programCheckout();

    $pesanan = daftarCheckout($program, $jadwal);

    expect($pesanan->status)->toBe('process_full')
        ->and((int) $pesanan->harga)->toBe(1500000)
        ->and($pesanan->total_tagihan)->toBe(1500000)
        ->and($pesanan->total_dibayar)->toBe(0)
        ->and($pesanan->lunas_at)->toBeNull();
});

it('mengisi total_tagihan pesanan FULL dengan harga SETELAH promo', function () {
    [$program, $jadwal] = programCheckout();
    $promo = PromoCode::create([
        'code' => 'HEMAT10', 'name' => 'Hemat', 'value' => 10, 'is_percentage' => true,
        'is_active' => true, 'max_usage' => null, 'used_count' => 0,
        'created_by' => User::factory()->create()->id,
    ]);

    $pesanan = daftarCheckout($program, $jadwal, ['promo_code' => 'HEMAT10', 'promo_code_id' => $promo->id]);

    // 10% dari 1.500.000 = 150.000; tagihan penuh = 1.350.000 (biaya admin bukan bagian dari tagihan)
    expect((int) $pesanan->harga)->toBe(1350000)
        ->and($pesanan->total_tagihan)->toBe(1350000)
        ->and((int) $pesanan->discount_amount)->toBe(150000);
});

it('mengisi total_tagihan pesanan DP dengan harga program penuh, bukan nominal DP', function () {
    [$program, $jadwal] = programCheckout();

    $pesanan = daftarCheckout($program, $jadwal, ['harga' => 'DP']);

    // harga = nominal DP yang dibayar lewat Midtrans; tagihan = seluruh biaya program
    expect($pesanan->status)->toBe('process_dp')
        ->and((int) $pesanan->harga)->toBe(500000)
        ->and($pesanan->total_tagihan)->toBe(1500000);
});

it('mengabaikan promo pada DP sehingga total_tagihan tetap harga program penuh', function () {
    [$program, $jadwal] = programCheckout();
    $promo = PromoCode::create([
        'code' => 'HEMAT10', 'name' => 'Hemat', 'value' => 10, 'is_percentage' => true,
        'is_active' => true, 'max_usage' => null, 'used_count' => 0,
        'created_by' => User::factory()->create()->id,
    ]);

    $pesanan = daftarCheckout($program, $jadwal, ['harga' => 'DP', 'promo_code' => 'HEMAT10', 'promo_code_id' => $promo->id]);

    expect($pesanan->promo_code_id)->toBeNull()
        ->and($pesanan->total_tagihan)->toBe(1500000);
});

it('memakai harga penuh bila harga DP program terlalu kecil sehingga DP jatuh ke FULL', function () {
    [$program, $jadwal] = programCheckout(['harga_dp' => 50]);

    $pesanan = daftarCheckout($program, $jadwal, ['harga' => 'DP']);

    expect($pesanan->status)->toBe('process_full')
        ->and($pesanan->total_tagihan)->toBe(1500000);
});

it('mengisi total_tagihan 0 untuk pesanan gratis dan tidak membuat baris pembayaran', function () {
    [$program, $jadwal] = programCheckout(['harga' => 0, 'harga_dp' => 0]);

    $pesanan = daftarCheckout($program, $jadwal);

    expect($pesanan->status)->toBe('paid_full')
        ->and($pesanan->payment_type)->toBe('free')
        ->and($pesanan->total_tagihan)->toBe(0)
        ->and($pesanan->pembayaran()->count())->toBe(0);
});

it('mengisi total_tagihan 0 untuk pesanan yang menjadi gratis karena promo 100 persen', function () {
    [$program, $jadwal] = programCheckout();
    $promo = PromoCode::create([
        'code' => 'GRATIS', 'name' => 'Gratis', 'value' => 100, 'is_percentage' => true,
        'is_active' => true, 'max_usage' => null, 'used_count' => 0,
        'created_by' => User::factory()->create()->id,
    ]);

    $pesanan = daftarCheckout($program, $jadwal, ['promo_code' => 'GRATIS', 'promo_code_id' => $promo->id]);

    expect($pesanan->payment_type)->toBe('free')
        ->and($pesanan->total_tagihan)->toBe(0)
        ->and((int) $pesanan->discount_amount)->toBe(1500000);
});

it('tidak ikut berubah bila harga program diedit sesudah pesanan dibuat', function () {
    [$program, $jadwal] = programCheckout();
    $pesanan = daftarCheckout($program, $jadwal, ['harga' => 'DP']);

    $program->forceFill(['harga' => 2500000])->save();

    expect($pesanan->fresh()->total_tagihan)->toBe(1500000);
});
