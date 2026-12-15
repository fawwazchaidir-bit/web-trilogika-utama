<?php

use App\Actions\Checkout\CodeSelection;
use App\Actions\Checkout\CreateRegistration;
use App\Models\PembayaranPesanan;
use App\Models\PesanProgram;
use App\Models\PromoCode;
use App\Models\ReferralCode;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Tests\Support\ManualFixtures as M;
use Tests\Support\PembayaranFixtures as F;

/**
 * Butir 6 spesifikasi: kode promo/referral pada pendaftar manual memakai pengecekan dan kunci kuota yang SAMA dengan
 * form publik (CreateRegistration::simpanDalamTransaksi): diskon diterapkan, kuota dihitung sekali saat lunas oleh
 * PesanProgramObserver, dan kode yang kuotanya penuh ditolak dengan pesan yang sama.
 */
beforeEach(function () {
    F::siapkanPeran();
    $this->travelTo(Carbon::parse('2026-12-14 10:00:00', config('app.timezone')));
    Cache::flush();

    $this->admin = F::admin();
    $this->program = M::program();
    $this->jadwal = M::jadwal($this->program);
});

function kirimDenganKode($uji, PromoCode|ReferralCode $kode, array $o = [])
{
    $kolom = $kode instanceof PromoCode ? 'promo_code_id' : 'referral_code_id';

    return $uji->actingAs($uji->admin)->post(route('admin.pesan-program.store'), M::data($uji->program, $uji->jadwal, $o + [
        'promo_code' => $kode->code, $kolom => $kode->id,
    ]));
}

it('butir 6: diskon promo diterapkan pada harga, tagihan, dan nominal yang dicatat', function () {
    $promo = M::promo(['value' => 10]);

    kirimDenganKode($this, $promo)->assertSessionHasNoErrors();

    $pesanan = PesanProgram::query()->sole();
    expect((float) $pesanan->harga)->toBe(1350000.0)
        ->and((float) $pesanan->discount_amount)->toBe(150000.0)
        ->and($pesanan->promo_code_id)->toBe($promo->id)
        ->and($pesanan->total_tagihan)->toBe(1350000)
        ->and((float) $pesanan->admin_fee)->toBe(0.0)
        ->and($pesanan->status)->toBe('paid_full')
        ->and(PembayaranPesanan::query()->sole()->nominal)->toBe(1350000);
});

it('butir 6: kuota dihitung sekali saat lunas (code_usage_counted_at), tidak saat pesanan dibuat belum bayar', function () {
    $promo = M::promo(['value' => 10, 'max_usage' => 5]);

    // Belum bayar: kuota hanya "dipesan", belum dihitung
    kirimDenganKode($this, $promo, ['status_bayar' => 'belum', 'metode_bayar_manual' => null, 'tanggal_bayar' => null])->assertSessionHasNoErrors();
    $pesanan = PesanProgram::query()->sole();
    expect($pesanan->code_usage_counted_at)->toBeNull()
        ->and($promo->fresh()->used_count)->toBe(0);

    // Dicatat bayar lewat panel pembayaran (jalur yang sudah ada): lunas, kuota dihitung tepat satu kali
    $this->actingAs($this->admin)->post(route('admin.pesan-program.pembayaran.store', $pesanan), [
        'jenis' => 'penuh', 'nominal' => 1350000, 'dibayar_at' => '2026-12-13', 'metode' => 'transfer_langsung',
    ])->assertSessionHasNoErrors();

    expect($pesanan->fresh()->status)->toBe('paid_full')
        ->and($pesanan->fresh()->code_usage_counted_at)->not->toBeNull()
        ->and($promo->fresh()->used_count)->toBe(1);

    // Sentuhan berikutnya pada pesanan lunas tidak menghitung lagi
    $pesanan->fresh()->forceFill(['nama' => 'Nama Diubah'])->save();
    expect($promo->fresh()->used_count)->toBe(1);
});

it('butir 6: pendaftar manual langsung lunas menghitung kuota tepat sekali', function () {
    $promo = M::promo(['value' => 10, 'max_usage' => 5]);

    kirimDenganKode($this, $promo)->assertSessionHasNoErrors();

    expect(PesanProgram::query()->sole()->code_usage_counted_at)->not->toBeNull()
        ->and($promo->fresh()->used_count)->toBe(1);
});

it('butir 6: kode yang kuotanya penuh ditolak dengan pesan yang sama seperti form publik', function () {
    $promo = M::promo(['value' => 10, 'max_usage' => 1, 'used_count' => 1]);

    kirimDenganKode($this, $promo)
        ->assertSessionHasErrors(['promo_code' => 'Kuota kode ini sedang penuh. Coba lagi nanti atau gunakan kode lain.']);

    expect(PesanProgram::query()->count())->toBe(0);

    // Pesan yang sama persis dengan yang diberikan alur publik untuk kode yang sama
    $publik = fn () => app(CreateRegistration::class)->handle([
        'nama' => 'Peserta Publik', 'email' => 'publik@gmail.com', 'no_hp' => '081234567890', 'tempat_lahir' => 'Bandung',
        'tgl_lahir' => '1995-01-01', 'jenis_kelamin' => 'L', 'profesi' => 'Guru', 'instansi' => 'SMA 1',
        'alamat_ktp' => 'Jl. KTP', 'alamat_domisili' => 'Jl. Domisili', 'pendidikan' => 'S1', 'nama_sekolah' => 'UGM',
        'id_program' => $this->program->id, 'program_schedule_id' => $this->jadwal->id,
        'harga' => 'FULL', 'payment_method' => 'bank_transfer',
    ], new CodeSelection(true, $promo->id, $promo->code));

    try {
        $publik();
        $pesanPublik = null;
    } catch (ValidationException $e) {
        $pesanPublik = $e->errors()['promo_code'][0];
    }

    expect($pesanPublik)->toBe('Kuota kode ini sedang penuh. Coba lagi nanti atau gunakan kode lain.');
});

it('butir 6: pesanan manual belum bayar menahan slot kuota seperti pesanan publik', function () {
    $promo = M::promo(['value' => 10, 'max_usage' => 1]);

    kirimDenganKode($this, $promo, ['status_bayar' => 'belum', 'metode_bayar_manual' => null, 'tanggal_bayar' => null])->assertSessionHasNoErrors();
    kirimDenganKode($this, $promo, ['email' => 'kedua@domain-tidak-ada-xyz.test'])
        ->assertSessionHasErrors(['promo_code' => 'Kuota kode ini sedang penuh. Coba lagi nanti atau gunakan kode lain.']);

    expect(PesanProgram::query()->count())->toBe(1);
});

it('kode promo kedaluwarsa, nonaktif, atau teks tidak cocok ditolak dengan pesan form publik', function (array $atribut, string $teks, string $pesan) {
    $promo = M::promo($atribut);

    $this->actingAs($this->admin)->post(route('admin.pesan-program.store'), M::data($this->program, $this->jadwal, [
        'promo_code' => $teks ?: $promo->code, 'promo_code_id' => $promo->id,
    ]))->assertSessionHasErrors(['promo_code' => $pesan]);

    expect(PesanProgram::query()->count())->toBe(0);
})->with([
    'nonaktif' => [['is_active' => false], '', 'Kode ini sedang tidak aktif.'],
    'kedaluwarsa' => [['expired_at' => '2026-12-01 00:00:00'], '', 'Kode ini sudah kedaluwarsa.'],
    'teks tidak cocok dengan id' => [[], 'KODELAIN', 'Kode promo tidak valid, silakan terapkan ulang.'],
]);

it('promo 100% menghasilkan pesanan gratis: payment_type free, lunas, tanpa baris pembayaran, kuota terhitung', function () {
    $promo = M::promo(['code' => 'GRATIS', 'value' => 100, 'max_usage' => 3]);

    kirimDenganKode($this, $promo)
        ->assertSessionHasNoErrors()
        ->assertSessionHas('success', 'Pendaftar manual berhasil ditambahkan. Status: Lunas Penuh.');

    $pesanan = PesanProgram::query()->sole();
    expect($pesanan->payment_type)->toBe('free')
        ->and($pesanan->midtrans_status)->toBe('free')
        ->and($pesanan->status)->toBe('paid_full')
        ->and((float) $pesanan->harga)->toBe(0.0)
        ->and($pesanan->total_tagihan)->toBe(0)
        ->and($pesanan->paid_at)->not->toBeNull()
        ->and($pesanan->dibuat_oleh)->toBe($this->admin->id)
        ->and($pesanan->isManual())->toBeFalse()
        ->and(PembayaranPesanan::query()->count())->toBe(0)
        ->and($promo->fresh()->used_count)->toBe(1);
});

it('kode promo atau referral untuk pembayaran DP ditolak dengan pesan yang jelas', function () {
    $promo = M::promo();

    kirimDenganKode($this, $promo, ['jenis_bayar' => 'DP'])
        ->assertSessionHasErrors(['promo_code' => 'Kode promo atau referral hanya berlaku untuk pembayaran penuh (FULL).']);

    expect(PesanProgram::query()->count())->toBe(0);
});

it('kode referral mencatat cashback untuk pemilik kode tanpa memotong harga', function () {
    $pemilik = User::factory()->create();
    $referral = ReferralCode::create([
        'code' => 'REFALUMNI', 'name' => 'Referral Alumni', 'type' => 'cashback', 'value' => 10, 'is_percentage' => true,
        'is_active' => true, 'max_usage' => null, 'used_count' => 0, 'created_by' => $pemilik->id, 'user_id' => $pemilik->id,
    ]);

    kirimDenganKode($this, $referral)->assertSessionHasNoErrors();

    $pesanan = PesanProgram::query()->sole();
    expect($pesanan->referral_code_id)->toBe($referral->id)
        ->and((float) $pesanan->harga)->toBe(1500000.0)
        ->and((float) $pesanan->cashback_amount)->toBe(150000.0)
        ->and($pesanan->total_tagihan)->toBe(1500000)
        ->and($referral->fresh()->used_count)->toBe(1);
});
