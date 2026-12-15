<?php

use App\Models\PesanProgram;
use App\Support\DashboardMetrics;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Tests\Support\ManualFixtures as M;
use Tests\Support\PembayaranFixtures as F;

/**
 * Butir 12 spesifikasi: pesanan manual yang lunas masuk lunas() dan omzet (menurut tanggal bayar), tidak masuk gratis().
 * Ditambah (keputusan K6): manual belum bayar tidak menunggu/menggantung, kartu "Belum bayar (manual)" dengan tautan ke
 * daftar terfilter, dan filter daftar pendaftar ?sumber=manual&belum_bayar=1.
 */
beforeEach(function () {
    F::siapkanPeran();
    $this->travelTo(Carbon::parse('2026-12-14 10:00:00', config('app.timezone')));
    Cache::flush();

    $this->admin = F::admin();
    $this->superAdmin = F::superAdmin();
    $this->program = M::program();
    $this->jadwal = M::jadwal($this->program);
});

function manualDt(array $tambahan = []): array
{
    $kolom = ['DT_RowIndex', 'nama', 'created_at', 'program.title', 'status', 'pembayaran', 'action'];

    return array_merge([
        'draw' => 1, 'start' => 0, 'length' => 100,
        'search' => ['value' => '', 'regex' => 'false'],
        'columns' => array_map(fn ($k) => [
            'data' => $k, 'name' => '',
            'searchable' => in_array($k, ['DT_RowIndex', 'pembayaran', 'action'], true) ? 'false' : 'true',
            'orderable' => in_array($k, ['DT_RowIndex', 'pembayaran', 'action'], true) ? 'false' : 'true',
            'search' => ['value' => '', 'regex' => 'false'],
        ], $kolom),
        'order' => [['column' => 2, 'dir' => 'desc']],
    ], $tambahan);
}

function manualDaftarNama($uji, array $filter): array
{
    app()->forgetInstance('datatables.request');
    app()->forgetInstance('datatables');

    $respons = $uji->actingAs($uji->admin)
        ->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'])
        ->get(route('admin.pesan-program.index').'?'.http_build_query(manualDt($filter)))
        ->assertOk();

    return collect($respons->json('data'))->pluck('nama')->sort()->values()->all();
}

function manualBuat($uji, string $nama, array $o = []): PesanProgram
{
    return M::pesananManual($uji->admin, $o + ['nama' => $nama, 'email' => str($nama)->slug().'@domain-tidak-ada-xyz.test'], $uji->program, $uji->jadwal);
}

it('butir 12: manual lunas masuk lunas() dan omzet menurut tanggal bayar, dan tidak masuk gratis()', function () {
    manualBuat($this, 'Manual Full Desember', ['tanggal_bayar' => '2026-12-10']);
    manualBuat($this, 'Manual DP Desember', ['jenis_bayar' => 'DP', 'tanggal_bayar' => '2026-12-11']);
    manualBuat($this, 'Manual Full November', ['tanggal_bayar' => '2026-11-05']);

    expect(DashboardMetrics::lunas()->count())->toBe(3)
        ->and(DashboardMetrics::dpLunas()->count())->toBe(1)
        ->and(DashboardMetrics::gratis()->count())->toBe(0);

    $super = DashboardMetrics::ringkasan('bulan-ini', true);
    $admin = DashboardMetrics::ringkasan('bulan-ini', false);

    // Bulan ini (Desember): Full Rp1.500.000 + DP Rp500.000. November dihitung di bulan lalu, bukan bulan ini.
    expect($super['lunas']['jumlah'])->toBe(2)
        ->and($super['lunas']['dp'])->toBe(1)
        ->and($super['gratis'])->toBe(0)
        ->and($super['omzet']['total'])->toBe(2000000.0)
        ->and($admin['lunas']['jumlah'])->toBe(2)
        ->and($admin)->not->toHaveKey('omzet');

    $lalu = DashboardMetrics::ringkasan('bulan-lalu', true);
    expect($lalu['lunas']['jumlah'])->toBe(1)->and($lalu['omzet']['total'])->toBe(1500000.0);
});

it('manual gratis (Rp0) dihitung sebagai gratis, bukan lunas maupun omzet', function () {
    $promo = M::promo(['code' => 'GRATIS', 'value' => 100]);

    $this->actingAs($this->admin)->post(route('admin.pesan-program.store'), M::data($this->program, $this->jadwal, [
        'promo_code' => $promo->code, 'promo_code_id' => $promo->id,
    ]))->assertSessionHasNoErrors();

    $super = DashboardMetrics::ringkasan('bulan-ini', true);

    expect(DashboardMetrics::gratis()->count())->toBe(1)
        ->and(DashboardMetrics::lunas()->count())->toBe(0)
        ->and($super['gratis'])->toBe(1)
        ->and($super['lunas']['jumlah'])->toBe(0)
        ->and($super['omzet']['total'])->toBe(0.0);
});

it('manual belum bayar tidak menunggu aktif, tidak menggantung, dan tidak masuk follow-up; manual DP lunas tetap follow-up', function () {
    $belum = manualBuat($this, 'Belum Bayar Manual', ['status_bayar' => 'belum', 'metode_bayar_manual' => null, 'tanggal_bayar' => null]);
    $dpLunas = manualBuat($this, 'DP Lunas Manual', ['jenis_bayar' => 'DP']);
    $online = F::pesanan('FULL', ['payment_type' => null, 'nama' => 'Online Menunggu']);

    expect(DashboardMetrics::menungguAktif()->pluck('id')->all())->toBe([$online->id]);
    expect(DashboardMetrics::perluFollowUp()->pluck('id')->sort()->values()->all())->toBe(collect([$dpLunas->id, $online->id])->sort()->values()->all());

    PesanProgram::query()->update(['created_at' => now()->subDays(20)]);

    expect(DashboardMetrics::menggantung()->pluck('id')->all())->toBe([$online->id])
        ->and(DashboardMetrics::perluDicek()->count())->toBe(0)
        ->and(DashboardMetrics::menungguAktif()->count())->toBe(0)
        ->and(DashboardMetrics::belumBayarManual()->pluck('id')->all())->toBe([$belum->id]);
});

it('kartu Belum bayar (manual): jumlah dan tagihan tanpa batas umur, tanpa pesanan lunas dan online', function () {
    manualBuat($this, 'Belum Full', ['status_bayar' => 'belum', 'metode_bayar_manual' => null, 'tanggal_bayar' => null]);
    manualBuat($this, 'Belum DP', ['jenis_bayar' => 'DP', 'status_bayar' => 'belum', 'metode_bayar_manual' => null, 'tanggal_bayar' => null]);
    manualBuat($this, 'Sudah Lunas');
    F::pesanan('FULL', ['payment_type' => null]);
    PesanProgram::query()->update(['created_at' => now()->subDays(40)]);
    Cache::flush();

    foreach ([true, false] as $superAdmin) {
        $kartu = DashboardMetrics::ringkasan('bulan-ini', $superAdmin)['belum_bayar_manual'];

        // Dua pesanan belum bayar; tagihan penuh masing-masing Rp1.500.000 (DP: tagihan = harga program)
        expect($kartu)->toBe(['jumlah' => 2, 'nominal' => 3000000.0]);
    }
});

it('dashboard menampilkan baris Belum bayar (manual) di widget Pendaftaran Langsung dengan tautan terfilter untuk admin dan super-admin', function () {
    manualBuat($this, 'Belum Bayar Tampil', ['status_bayar' => 'belum', 'metode_bayar_manual' => null, 'tanggal_bayar' => null]);

    foreach ([$this->admin, $this->superAdmin] as $pengguna) {
        $this->actingAs($pengguna)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Belum bayar (manual)')
            ->assertSee('data-belum-bayar-manual', false)
            // Baris ada di dalam widget Pendaftaran Langsung (sesudah Menggantung, sebelum widget Program Minggu Ini), bukan
            // kartu sendiri di baris KPI: kartu ke-5 menggeser pasangan widget di bawahnya dan meninggalkan kolom kosong.
            ->assertSeeInOrder(['Menggantung (&gt;', 'data-belum-bayar-manual-baris', 'Program Minggu Ini'], false)
            ->assertSee(e(route('admin.pesan-program.index', ['sumber' => 'manual', 'belum_bayar' => 1])), false)
            ->assertSee(e(route('admin.pesan-webinar.index', ['sumber' => 'manual', 'belum_bayar' => 1])), false);
    }
});

it('daftar pendaftar menyaring ?sumber=manual dan ?belum_bayar=1 (sasaran tautan kartu)', function () {
    manualBuat($this, 'Manual Belum Bayar', ['status_bayar' => 'belum', 'metode_bayar_manual' => null, 'tanggal_bayar' => null]);
    manualBuat($this, 'Manual Sudah Lunas');
    F::pesanan('FULL', ['payment_type' => null, 'nama' => 'Online Menunggu', 'id_program' => $this->program->id]);
    F::pesanan('FULL', ['payment_type' => 'qris', 'status' => 'paid_full', 'nama' => 'Online Lunas', 'id_program' => $this->program->id]);

    expect(manualDaftarNama($this, []))->toBe(['Manual Belum Bayar', 'Manual Sudah Lunas', 'Online Lunas', 'Online Menunggu'])
        ->and(manualDaftarNama($this, ['sumber' => 'manual', 'belum_bayar' => 1]))->toBe(['Manual Belum Bayar'])
        ->and(manualDaftarNama($this, ['sumber' => 'manual']))->toBe(['Manual Belum Bayar', 'Manual Sudah Lunas'])
        ->and(manualDaftarNama($this, ['sumber' => 'online']))->toBe(['Online Lunas', 'Online Menunggu'])
        ->and(manualDaftarNama($this, ['belum_bayar' => 1]))->toBe(['Manual Belum Bayar', 'Online Menunggu'])
        ->and(manualDaftarNama($this, ['sumber' => 'sembarang']))->toHaveCount(4);
});

it('kunci cache dashboard tidak memakai bentuk lama tanpa belum_bayar_manual', function () {
    // Hasil lama di cache (v3) tidak boleh dipakai: tampilan membaca belum_bayar_manual
    Cache::put('dashboard:v3:bulan-ini:admin', ['lunas' => []], 300);

    expect(DashboardMetrics::ringkasan('bulan-ini', false))->toHaveKey('belum_bayar_manual');
});

it('kartu dasbor langsung berubah (tanpa menunggu TTL cache) sesudah pesanan manual belum bayar dibuat', function () {
    // Cache terisi dulu: admin membuka dasbor sebelum menginput
    expect(DashboardMetrics::ringkasan('bulan-ini', false)['belum_bayar_manual'])->toBe(['jumlah' => 0, 'nominal' => 0.0]);

    manualBuat($this, 'Belum Bayar Baru', ['status_bayar' => 'belum', 'metode_bayar_manual' => null, 'tanggal_bayar' => null]);

    // Tanpa Cache::flush(): cache lama harus sudah dilupakan oleh pembuatan pesanan
    foreach ([true, false] as $superAdmin) {
        expect(DashboardMetrics::ringkasan('bulan-ini', $superAdmin)['belum_bayar_manual'])->toBe(['jumlah' => 1, 'nominal' => 1500000.0]);
    }
});

it('kartu Gratis langsung berubah sesudah pesanan manual Rp0 dibuat', function () {
    expect(DashboardMetrics::ringkasan('bulan-ini', true)['gratis'])->toBe(0);

    $gratis = M::program(['harga' => 0, 'harga_dp' => 0]);
    $this->actingAs($this->admin)->post(route('admin.pesan-program.store'), M::data($gratis, M::jadwal($gratis)))->assertSessionHasNoErrors();

    expect(DashboardMetrics::ringkasan('bulan-ini', true)['gratis'])->toBe(1);
});
