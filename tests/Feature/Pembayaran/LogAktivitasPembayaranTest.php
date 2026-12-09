<?php

use App\Http\Controllers\Admin\ActivityLogController;
use App\Models\PembayaranPesanan;
use App\Services\Payment\MidtransPaymentService;
use App\Services\Payment\PembayaranService;
use Illuminate\Support\Carbon;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\PembayaranFixtures as F;

/**
 * Event riwayat pembayaran di halaman Log Aktivitas (spesifikasi 4.x dan 6): semua event terdaftar (tidak yatim), punya
 * label bahasa Indonesia yang terbaca di dropdown dan tabel, bisa difilter, dan isinya tidak memuat data pribadi peserta.
 * Pendaftaran event terhadap PembayaranService::EVENTS dan pemindaian AuditLog::record di seluruh app/ dijaga juga oleh
 * PembayaranSatuPintuTest; berkas ini menambahkan sisi tampilan dan filter.
 */
beforeEach(function () {
    F::siapkanPeran();
    Carbon::setTestNow(Carbon::parse('2026-12-15 10:00:00', 'Asia/Jakarta'));

    $this->superAdmin = F::superAdmin();
    $this->admin = F::admin();
});

afterEach(function () {
    Carbon::setTestNow();
});

/** Permintaan DataTables ke halaman log, dengan filter tambahan. */
function lapTabel(array $filter = [])
{
    $param = $filter + [
        'draw' => 1, 'start' => 0, 'length' => 100,
        'search' => ['value' => '', 'regex' => 'false'],
        'order' => [['column' => 0, 'dir' => 'desc']],
        'columns' => [
            ['data' => 'created_at', 'name' => 'created_at', 'searchable' => 'true', 'orderable' => 'true'],
            ['data' => 'pelaku', 'searchable' => 'false', 'orderable' => 'false'],
            ['data' => 'jenis', 'name' => 'log_name', 'searchable' => 'true', 'orderable' => 'true'],
            ['data' => 'event', 'name' => 'event', 'searchable' => 'true', 'orderable' => 'true'],
            ['data' => 'objek', 'searchable' => 'false', 'orderable' => 'false'],
            ['data' => 'ip_address', 'name' => 'ip_address', 'searchable' => 'true', 'orderable' => 'true'],
            ['data' => 'detail', 'searchable' => 'false', 'orderable' => 'false'],
        ],
    ];

    return test()->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'])
        ->get(route('admin.activity-log.index').'?'.http_build_query($param));
}

/** Jalankan satu aksi untuk setiap event service sehingga log berisi semuanya. */
function lapBangkitkanSemuaEvent(): array
{
    $layanan = F::layanan();
    $super = test()->superAdmin;
    $admin = test()->admin;

    $pesanan = F::pesanan('DP', ['nama' => 'Ani Pribadi', 'email' => 'ani.pribadi@example.test', 'no_hp' => '081234567890']);
    $dp = $layanan->catat($pesanan, F::data(['nominal' => 500000, 'no_kwitansi' => 'KW-77']), $admin);
    $layanan->koreksi($dp, 450000, '2026-12-01 09:00:00', 'Sesuai kwitansi', $super);
    $layanan->catatRefund($pesanan, 50000, 'Kelebihan transfer', $super);
    $layanan->anggapLunas($pesanan, 'Keringanan', $super);

    $lain = F::pesanan();
    $layanan->batalkan($layanan->catat($lain, F::data(['jenis' => 'penuh', 'nominal' => 1500000]), $admin), 'Salah input', $super);
    $layanan->tandaiBatal(F::pesanan(), $admin);

    $baris = PembayaranPesanan::factory()->perluRekonsiliasi()->create(['pesan_program_id' => F::pesanan()->id]);
    $layanan->konfirmasiRekonsiliasi($baris, $super);

    // Pelunasan hasil backfill yang ternyata bukan pelunasan (harga program naik)
    $naik = F::pesanan('DP', ['total_tagihan' => 1500000]);
    PembayaranPesanan::factory()->migrasi()->penuh(1000000)->create(['pesan_program_id' => $naik->id, 'dibayar_at' => '2026-11-05 10:00:00']);
    $palsu = PembayaranPesanan::factory()->perluRekonsiliasi()->pelunasan(500000)->create(['pesan_program_id' => $naik->id, 'dibayar_at' => '2026-11-20 10:00:00']);
    $layanan->hitungUlang($naik);
    $layanan->bukanPelunasan($palsu, 'Harga program naik', $super);
    $layanan->hitungUlang(F::lama());

    // Uang Midtrans datang setelah pesanan dilunasi manual: tidak dibukukan, dilaporkan
    $sudahLunas = F::pesanan();
    $layanan->catat($sudahLunas, F::data(['jenis' => 'penuh', 'nominal' => 1500000]), $admin);
    app(MidtransPaymentService::class)->apply($sudahLunas->fresh(), (object) [
        'order_id' => $sudahLunas->order_id, 'transaction_status' => 'settlement', 'fraud_status' => 'accept',
        'gross_amount' => '1500000.00', 'payment_type' => 'qris',
    ]);

    return Activity::query()->pluck('event')->unique()->all();
}

// ---------------------------------------------------------------------------------------------------------------------
// Terdaftar dan berlabel
// ---------------------------------------------------------------------------------------------------------------------

it('setiap event service pembayaran terdaftar di daftar event dan punya label Indonesia yang terbaca', function () {
    foreach (PembayaranService::EVENTS as $event) {
        expect(ActivityLogController::EVENTS)->toContain($event);
        expect(ActivityLogController::EVENT_LABEL)->toHaveKey($event);

        $label = ActivityLogController::EVENT_LABEL[$event];
        // Terbaca: kalimat biasa, bukan kunci teknis berawalan huruf kecil bergaris bawah
        expect($label)->toBeString()->not->toContain('_')->not->toBe($event);
        expect(mb_substr($label, 0, 1))->toBe(mb_strtoupper(mb_substr($label, 0, 1)));
    }

    // Tidak ada label untuk event yang tidak dikenal (tidak ada label sisa yang yatim)
    expect(array_diff(array_keys(ActivityLogController::EVENT_LABEL), ActivityLogController::EVENTS))->toBe([]);
});

it('tidak ada event yatim: semua event yang benar-benar tercatat oleh aksi pembayaran ada di daftar event', function () {
    $dihasilkan = lapBangkitkanSemuaEvent();

    // Seluruh event service muncul, dan tidak ada event lain (termasuk bawaan model) yang luput dari dropdown filter
    expect(array_diff(PembayaranService::EVENTS, $dihasilkan))->toBe([]);

    $yatim = array_values(array_diff($dihasilkan, ActivityLogController::EVENTS));
    expect($yatim)->toBe([], 'Event tercatat tetapi tidak terdaftar: '.implode(', ', $yatim));
});

it('dropdown filter event menampilkan label Indonesia dengan nilai tetap kunci event', function () {
    $this->actingAs($this->superAdmin);

    $html = $this->get(route('admin.activity-log.index'))->assertOk()->getContent();

    foreach (PembayaranService::EVENTS as $event) {
        $label = ActivityLogController::EVENT_LABEL[$event];
        expect($html)->toContain('<option value="'.$event.'">'.e($label).'</option>');
    }

    // Event lama tanpa label tetap tampil apa adanya
    expect($html)->toContain('<option value="export_data">export_data</option>');
});

it('halaman memberi skrip tabel peta label event agar kolom Event terbaca', function () {
    $this->actingAs($this->superAdmin);

    $html = $this->get(route('admin.activity-log.index'))->assertOk()->getContent();

    expect($html)->toContain('Pembayaran dikoreksi')->toContain('Rekonsiliasi dikonfirmasi');
});

// ---------------------------------------------------------------------------------------------------------------------
// Filter dan isi
// ---------------------------------------------------------------------------------------------------------------------

it('filter event memisahkan tiap jenis event pembayaran dan nilai event di respons tetap kunci aslinya', function () {
    lapBangkitkanSemuaEvent();
    $this->actingAs($this->superAdmin);

    foreach (PembayaranService::EVENTS as $event) {
        $respons = lapTabel(['event' => $event])->assertOk()->json();

        expect($respons['recordsFiltered'])->toBe(Activity::query()->where('event', $event)->count())
            ->and($respons['recordsFiltered'])->toBeGreaterThan(0);

        foreach ($respons['data'] as $baris) {
            expect($baris['event'])->toBe($event);
        }
    }

    // Event yang tidak ada: kosong, bukan error
    expect(lapTabel(['event' => 'pembayaran_tidak_ada'])->assertOk()->json('recordsFiltered'))->toBe(0);
});

it('log pembayaran memuat rincian uang dan alasan tetapi tidak memuat data pribadi peserta', function () {
    lapBangkitkanSemuaEvent();
    $this->actingAs($this->superAdmin);

    $respons = lapTabel(['event' => 'pembayaran_dikoreksi'])->assertOk()->json();
    expect($respons['data'])->toHaveCount(1);

    $mentah = $respons['data'][0]['detail'];
    $detail = json_decode($mentah, true);

    expect($detail['properties']['alasan'])->toBe('Sesuai kwitansi')
        ->and($detail['properties']['sebelumnya']['nominal'])->toBe(500000)
        ->and($detail['properties']['sesudahnya']['nominal'])->toBe(450000)
        ->and($respons['data'][0]['objek'])->toStartWith('PembayaranPesanan #')
        ->and($respons['data'][0]['pelaku'])->toContain($this->superAdmin->email);

    // Nama, email, dan no. HP pendaftar tidak boleh ikut ke log mana pun
    foreach (lapTabel()->json('data') as $baris) {
        expect($baris['detail'])->not->toContain('ani.pribadi@example.test')
            ->and($baris['detail'])->not->toContain('Ani Pribadi')
            ->and($baris['detail'])->not->toContain('081234567890')
            ->and($baris['objek'])->not->toContain('Ani Pribadi');
    }
});

it('admin biasa tidak bisa membuka log pembayaran', function () {
    lapBangkitkanSemuaEvent();

    $this->actingAs($this->admin)->get(route('admin.activity-log.index'))->assertForbidden();
    lapTabel(['event' => 'pembayaran_dicatat'])->assertForbidden();
});
