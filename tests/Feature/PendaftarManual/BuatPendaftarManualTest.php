<?php

use App\Models\PembayaranPesanan;
use App\Models\PesanProgram;
use App\Services\Payment\MidtransPaymentService;
use App\Support\DashboardMetrics;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\ManualFixtures as M;
use Tests\Support\PembayaranFixtures as F;

/**
 * Butir 1-3 spesifikasi (bagian 7): admin membuat pendaftar manual lunas FULL, lunas DP, dan belum bayar. Pembayaran yang
 * sudah diterima dicatat sebagai baris pembayaran_pesanan (sumber manual), bukan kolom di pesan_programs.
 */
beforeEach(function () {
    F::siapkanPeran();
    $this->travelTo(Carbon::parse('2026-12-14 10:00:00', config('app.timezone')));
    Cache::flush();
    Activity::query()->delete();

    $this->admin = F::admin();
    $this->program = M::program();
    $this->jadwal = M::jadwal($this->program);
});

function kirimManual($uji, array $data, $pengguna = null)
{
    return $uji->actingAs($pengguna ?? $uji->admin)->post(route('admin.pesan-program.store'), $data);
}

it('butir 1: admin membuat pendaftar manual sudah bayar FULL', function () {
    $respons = kirimManual($this, M::data($this->program, $this->jadwal, [
        'no_kwitansi' => 'KW-001', 'catatan_admin' => 'Bayar di lokasi Bandung, diterima Sdr. X', 'tanggal_bayar' => '2026-12-12',
    ]));

    $pesanan = PesanProgram::query()->sole();

    $respons->assertRedirect(route('admin.pesan-program.show', $pesanan))
        ->assertSessionHas('success', 'Pendaftar manual berhasil ditambahkan. Status: Lunas Penuh.');

    expect($pesanan->status)->toBe('paid_full')
        ->and($pesanan->payment_type)->toBe(MidtransPaymentService::PAYMENT_TYPE_MANUAL)
        ->and($pesanan->midtrans_status)->toBe('manual')
        ->and($pesanan->payment_method)->toBeNull()
        ->and((float) $pesanan->admin_fee)->toBe(0.0)
        ->and((float) $pesanan->harga)->toBe(1500000.0)
        ->and($pesanan->total_tagihan)->toBe(1500000)
        ->and($pesanan->total_dibayar)->toBe(1500000)
        ->and($pesanan->dibuat_oleh)->toBe($this->admin->id)
        ->and($pesanan->catatan_admin)->toBe('Bayar di lokasi Bandung, diterima Sdr. X')
        ->and($pesanan->alasan_harga_khusus)->toBeNull()
        ->and($pesanan->order_id)->toBe($pesanan->uuid)
        ->and($pesanan->snap_token)->toBeNull()
        // paid_at = tanggal bayar, jam 12:00 WIB (tidak bergeser hari di laporan)
        ->and(substr((string) $pesanan->paid_at, 0, 19))->toBe('2026-12-12 12:00:00');

    // Pembayaran dicatat sebagai baris riwayat (sumber manual), bukan kolom pesanan
    $baris = PembayaranPesanan::query()->where('pesan_program_id', $pesanan->id)->sole();
    expect($baris->jenis)->toBe('penuh')
        ->and($baris->sumber)->toBe('manual')
        ->and($baris->nominal)->toBe(1500000)
        ->and($baris->admin_fee)->toBe(0)
        ->and($baris->metode)->toBe('tunai')
        ->and($baris->no_kwitansi)->toBe('KW-001')
        ->and($baris->catatan)->toBe('Bayar di lokasi Bandung, diterima Sdr. X')
        ->and($baris->dicatat_oleh)->toBe($this->admin->id)
        ->and($baris->dibayar_at->format('Y-m-d H:i:s'))->toBe('2026-12-12 12:00:00')
        ->and($pesanan->lunas_at?->format('Y-m-d H:i:s'))->toBe('2026-12-12 12:00:00');

    // Tepat satu baris log pendaftar_manual_dibuat, tanpa data pribadi peserta
    $log = Activity::query()->where('event', 'pendaftar_manual_dibuat')->sole();
    expect($log->subject_id)->toBe($pesanan->id)
        ->and($log->causer_id)->toBe($this->admin->id)
        ->and($log->properties['status_bayar'])->toBe('sudah')
        ->and($log->properties['jenis_bayar'])->toBe('FULL')
        ->and($log->properties['nominal'])->toBe(1500000)
        ->and($log->properties['metode'])->toBe('tunai')
        ->and($log->properties['no_kwitansi'])->toBe('KW-001')
        ->and($log->properties['program_id'])->toBe($this->program->id)
        ->and($log->properties['program_schedule_id'])->toBe($this->jadwal->id)
        ->and($log->properties)->not->toHaveKeys(['harga_sistem', 'harga_dipakai'])
        ->and(json_encode($log->properties))->not->toContain('peserta.manual@')->not->toContain('081234567890');
});

it('butir 2: pendaftar manual DP sudah bayar memakai harga_dp dan berstatus paid_dp', function () {
    kirimManual($this, M::data($this->program, $this->jadwal, ['jenis_bayar' => 'DP', 'metode_bayar_manual' => 'edc']))
        ->assertSessionHas('success', 'Pendaftar manual berhasil ditambahkan. Status: Lunas DP.');

    $pesanan = PesanProgram::query()->sole();

    expect($pesanan->status)->toBe('paid_dp')
        ->and((float) $pesanan->harga)->toBe(500000.0)
        ->and($pesanan->total_tagihan)->toBe(1500000)
        ->and($pesanan->total_dibayar)->toBe(500000)
        ->and($pesanan->sisaTagihan())->toBe(1000000)
        ->and($pesanan->lunas_at)->toBeNull();

    $baris = PembayaranPesanan::query()->where('pesan_program_id', $pesanan->id)->sole();
    expect($baris->jenis)->toBe('dp')->and($baris->nominal)->toBe(500000)->and($baris->metode)->toBe('edc')->and($baris->sumber)->toBe('manual');
});

it('butir 3: belum bayar berstatus process_* tanpa paid_at dan tanpa baris pembayaran, dan tidak pernah menggantung', function () {
    foreach (['FULL' => 'process_full', 'DP' => 'process_dp'] as $jenis => $status) {
        kirimManual($this, M::data($this->program, $this->jadwal, [
            'jenis_bayar' => $jenis, 'status_bayar' => 'belum', 'email' => strtolower($jenis).'@domain-tidak-ada-xyz.test',
            // Isian bayar diabaikan karena belum ada pembayaran yang dicatat
            'metode_bayar_manual' => null, 'tanggal_bayar' => null,
        ]))->assertSessionHas('success', 'Pendaftar manual berhasil ditambahkan. Status: Belum bayar.');

        $pesanan = PesanProgram::query()->where('email', strtolower($jenis).'@domain-tidak-ada-xyz.test')->sole();

        expect($pesanan->status)->toBe($status)
            ->and($pesanan->paid_at)->toBeNull()
            ->and($pesanan->lunas_at)->toBeNull()
            ->and($pesanan->total_tagihan)->toBe(1500000)
            ->and($pesanan->total_dibayar)->toBe(0)
            ->and($pesanan->payment_type)->toBe('manual')
            ->and(PembayaranPesanan::query()->where('pesan_program_id', $pesanan->id)->count())->toBe(0);
    }

    // Umur lebih dari 72 jam: tetap bukan "menggantung" dan tidak ikut kandidat Tandai batal massal
    PesanProgram::query()->update(['created_at' => now()->subDays(10)]);
    expect(DashboardMetrics::menggantung()->count())->toBe(0)
        ->and(DashboardMetrics::menungguAktif()->count())->toBe(0);
});
