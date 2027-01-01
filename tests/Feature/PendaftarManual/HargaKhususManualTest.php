<?php

use App\Models\PembayaranPesanan;
use App\Models\PesanProgram;
use App\Models\ReferralCode;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\ManualFixtures as M;
use Tests\Support\PembayaranFixtures as F;

/**
 * Butir 7 spesifikasi: harga khusus (nego) hanya untuk super-admin, alasan wajib, dan dicatat di log aktivitas sebagai
 * harga sistem vs harga yang dipakai. Admin biasa yang mengirim harga_khusus mendapat 403 (bukan diabaikan).
 */
beforeEach(function () {
    F::siapkanPeran();
    $this->travelTo(Carbon::parse('2026-12-14 10:00:00', config('app.timezone')));
    Cache::flush();
    Activity::query()->delete();

    $this->admin = F::admin();
    $this->superAdmin = F::superAdmin();
    $this->program = M::program();
    $this->jadwal = M::jadwal($this->program);
});

function kirimKhusus($uji, $pengguna, array $o = [])
{
    return $uji->actingAs($pengguna)->post(route('admin.pesan-program.store'), M::data($uji->program, $uji->jadwal, $o));
}

it('butir 7: admin biasa yang mengirim harga_khusus mendapat 403 dan tidak ada pesanan dibuat', function () {
    kirimKhusus($this, $this->admin, ['harga_khusus' => 1000000, 'alasan_harga_khusus' => 'Nego'])->assertForbidden();

    expect(PesanProgram::query()->count())->toBe(0)
        ->and(Activity::query()->where('event', 'pendaftar_manual_dibuat')->count())->toBe(0);
});

it('butir 7: admin biasa yang mengirim harga_khusus 0 pun tetap 403', function () {
    kirimKhusus($this, $this->admin, ['harga_khusus' => '0', 'alasan_harga_khusus' => 'Nego'])->assertForbidden();

    expect(PesanProgram::query()->count())->toBe(0);
});

it('butir 7: super-admin berhasil memakai harga khusus dan harganya menggantikan harga program', function () {
    kirimKhusus($this, $this->superAdmin, ['harga_khusus' => 1000000, 'alasan_harga_khusus' => 'Nego dengan HRD instansi'])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('success', 'Pendaftar manual berhasil ditambahkan. Status: Lunas Penuh.');

    $pesanan = PesanProgram::query()->sole();
    expect((float) $pesanan->harga)->toBe(1000000.0)
        ->and($pesanan->total_tagihan)->toBe(1000000)
        ->and($pesanan->total_dibayar)->toBe(1000000)
        ->and($pesanan->status)->toBe('paid_full')
        ->and($pesanan->alasan_harga_khusus)->toBe('Nego dengan HRD instansi')
        ->and($pesanan->dibuat_oleh)->toBe($this->superAdmin->id)
        ->and(PembayaranPesanan::query()->sole()->nominal)->toBe(1000000);
});

it('butir 7: harga khusus tanpa alasan ditolak 422 dan tidak ada pesanan dibuat', function () {
    kirimKhusus($this, $this->superAdmin, ['harga_khusus' => 1000000])
        ->assertSessionHasErrors(['alasan_harga_khusus' => 'Alasan harga khusus wajib diisi.']);

    kirimKhusus($this, $this->superAdmin, ['harga_khusus' => 1000000, 'alasan_harga_khusus' => '   '])
        ->assertSessionHasErrors('alasan_harga_khusus');

    expect(PesanProgram::query()->count())->toBe(0);
});

it('butir 7: harga khusus tanpa alasan lewat JSON mengembalikan status 422', function () {
    $this->actingAs($this->superAdmin)
        ->postJson(route('admin.pesan-program.store'), M::data($this->program, $this->jadwal, ['harga_khusus' => 1000000]))
        ->assertStatus(422)
        ->assertJsonValidationErrors('alasan_harga_khusus');
});

it('butir 7: log memuat harga sistem vs harga dipakai beserta alasannya', function () {
    kirimKhusus($this, $this->superAdmin, ['harga_khusus' => 1000000, 'alasan_harga_khusus' => 'Nego dengan HRD instansi'])->assertSessionHasNoErrors();

    $log = Activity::query()->where('event', 'pendaftar_manual_dibuat')->sole();

    expect($log->properties['harga_khusus'])->toBeTrue()
        ->and($log->properties['harga_sistem'])->toBe(1500000)
        ->and($log->properties['harga_dipakai'])->toBe(1000000)
        ->and($log->properties['alasan_harga_khusus'])->toBe('Nego dengan HRD instansi')
        ->and($log->causer_id)->toBe($this->superAdmin->id);
});

it('harga sistem di log adalah harga SETELAH promo, lalu harga khusus menggantikannya', function () {
    $promo = M::promo(['value' => 10]);

    kirimKhusus($this, $this->superAdmin, [
        'promo_code' => $promo->code, 'promo_code_id' => $promo->id,
        'harga_khusus' => 1000000, 'alasan_harga_khusus' => 'Nego setelah promo',
    ])->assertSessionHasNoErrors();

    $pesanan = PesanProgram::query()->sole();
    $log = Activity::query()->where('event', 'pendaftar_manual_dibuat')->sole();

    expect((float) $pesanan->harga)->toBe(1000000.0)
        ->and((float) $pesanan->discount_amount)->toBe(150000.0)
        ->and($pesanan->promo_code_id)->toBe($promo->id)
        ->and($log->properties['harga_sistem'])->toBe(1350000)
        ->and($log->properties['harga_dipakai'])->toBe(1000000);
});

it('harga khusus boleh ditulis dengan titik ribuan dan "Rp"', function () {
    kirimKhusus($this, $this->superAdmin, ['harga_khusus' => 'Rp 1.250.000', 'alasan_harga_khusus' => 'Nego'])->assertSessionHasNoErrors();

    expect((float) PesanProgram::query()->sole()->harga)->toBe(1250000.0);
});

it('harga khusus pada DP menggantikan nominal DP dengan batas harga program', function () {
    kirimKhusus($this, $this->superAdmin, ['jenis_bayar' => 'DP', 'harga_khusus' => 750000, 'alasan_harga_khusus' => 'DP lebih besar'])->assertSessionHasNoErrors();

    $pesanan = PesanProgram::query()->sole();
    expect((float) $pesanan->harga)->toBe(750000.0)
        ->and($pesanan->total_tagihan)->toBe(1500000)
        ->and($pesanan->status)->toBe('paid_dp')
        ->and($pesanan->total_dibayar)->toBe(750000);

    // DP lebih besar dari harga program atau Rp0 ditolak (DP tidak boleh melampaui tagihan penuh)
    foreach ([1600000, 0] as $nilai) {
        kirimKhusus($this, $this->superAdmin, ['jenis_bayar' => 'DP', 'email' => 'x'.$nilai.'@domain-tidak-ada-xyz.test', 'harga_khusus' => $nilai, 'alasan_harga_khusus' => 'x'])
            ->assertSessionHasErrors('harga_khusus');
    }

    expect(PesanProgram::query()->count())->toBe(1);
});

it('harga khusus Rp0 pada FULL menjadi pesanan gratis tanpa baris pembayaran', function () {
    kirimKhusus($this, $this->superAdmin, ['harga_khusus' => 0, 'alasan_harga_khusus' => 'Beasiswa penuh'])->assertSessionHasNoErrors();

    $pesanan = PesanProgram::query()->sole();
    expect($pesanan->payment_type)->toBe('free')
        ->and($pesanan->total_tagihan)->toBe(0)
        ->and($pesanan->alasan_harga_khusus)->toBe('Beasiswa penuh')
        ->and(PembayaranPesanan::query()->count())->toBe(0);
});

it('harga khusus yang tidak dipakai tidak menyimpan alasan', function () {
    kirimKhusus($this, $this->superAdmin, ['alasan_harga_khusus' => 'Alasan tanpa harga'])->assertSessionHasNoErrors();

    expect(PesanProgram::query()->sole()->alasan_harga_khusus)->toBeNull();
});

/**
 * Cashback referral mengikuti HARGA AKHIR (sesudah harga khusus), dengan aturan yang sama dengan alur publik:
 * ReferralCode::calculateDiscount (persen dari harga, tidak pernah melebihi harga). Harga akhir 0 berarti cashback 0.
 */
function referralUji(array $o = []): ReferralCode
{
    $pemilik = User::factory()->create();

    return ReferralCode::create($o + [
        'code' => 'REFALUMNI', 'name' => 'Referral Alumni', 'type' => 'cashback', 'value' => 10, 'is_percentage' => true,
        'is_active' => true, 'max_usage' => null, 'used_count' => 0, 'created_by' => $pemilik->id, 'user_id' => $pemilik->id,
    ]);
}

it('cashback referral dihitung ulang dari harga khusus, dan log memuat cashback lama vs baru', function () {
    $referral = referralUji();

    kirimKhusus($this, $this->superAdmin, [
        'promo_code' => $referral->code, 'referral_code_id' => $referral->id,
        'harga_khusus' => 700000, 'alasan_harga_khusus' => 'Nego dengan HRD instansi',
    ])->assertSessionHasNoErrors();

    $pesanan = PesanProgram::query()->sole();
    $log = Activity::query()->where('event', 'pendaftar_manual_dibuat')->sole();

    // 10% dari Rp700.000 (harga yang benar-benar dibayar), bukan 10% dari harga program Rp1.500.000 (Rp150.000)
    expect((float) $pesanan->harga)->toBe(700000.0)
        ->and((float) $pesanan->cashback_amount)->toBe(70000.0)
        ->and($pesanan->referral_code_id)->toBe($referral->id)
        ->and($log->properties['cashback_sistem'])->toBe(150000)
        ->and($log->properties['cashback_dipakai'])->toBe(70000);
});

it('cashback referral menjadi 0 bila harga khusus Rp0 (pesanan gratis tidak membawa cashback)', function () {
    $referral = referralUji();

    kirimKhusus($this, $this->superAdmin, [
        'promo_code' => $referral->code, 'referral_code_id' => $referral->id,
        'harga_khusus' => 0, 'alasan_harga_khusus' => 'Beasiswa penuh',
    ])->assertSessionHasNoErrors();

    $pesanan = PesanProgram::query()->sole();
    $log = Activity::query()->where('event', 'pendaftar_manual_dibuat')->sole();

    expect($pesanan->payment_type)->toBe('free')
        ->and((float) $pesanan->harga)->toBe(0.0)
        ->and((float) $pesanan->cashback_amount)->toBe(0.0)
        ->and($log->properties['cashback_sistem'])->toBe(150000)
        ->and($log->properties['cashback_dipakai'])->toBe(0);
});

it('cashback referral nominal tetap tidak pernah melebihi harga khusus (aturan yang sama dengan alur publik)', function () {
    $referral = referralUji(['value' => 200000, 'is_percentage' => false]);

    kirimKhusus($this, $this->superAdmin, [
        'promo_code' => $referral->code, 'referral_code_id' => $referral->id,
        'harga_khusus' => 150000, 'alasan_harga_khusus' => 'Nego',
    ])->assertSessionHasNoErrors();

    expect((float) PesanProgram::query()->sole()->cashback_amount)->toBe(150000.0);
});

it('cashback referral tidak berubah (dan log tidak memuatnya) bila harga khusus tidak dipakai', function () {
    $referral = referralUji();

    kirimKhusus($this, $this->superAdmin, ['promo_code' => $referral->code, 'referral_code_id' => $referral->id])->assertSessionHasNoErrors();

    $log = Activity::query()->where('event', 'pendaftar_manual_dibuat')->sole();

    expect((float) PesanProgram::query()->sole()->cashback_amount)->toBe(150000.0)
        ->and($log->properties->has('cashback_sistem'))->toBeFalse();
});

it('cashback referral yang tidak berubah oleh harga khusus tidak dicatat sebagai perubahan di log', function () {
    $referral = referralUji(['value' => 100, 'is_percentage' => true]);

    // 100% dari harga program Rp1.500.000 = Rp1.500.000; harga khusus Rp1.500.000 (sama) tidak mengubah cashback
    kirimKhusus($this, $this->superAdmin, [
        'promo_code' => $referral->code, 'referral_code_id' => $referral->id,
        'harga_khusus' => 1500000, 'alasan_harga_khusus' => 'Sama dengan harga sistem',
    ])->assertSessionHasNoErrors();

    $log = Activity::query()->where('event', 'pendaftar_manual_dibuat')->sole();

    expect((float) PesanProgram::query()->sole()->cashback_amount)->toBe(1500000.0)
        ->and($log->properties->has('cashback_sistem'))->toBeFalse();
});
