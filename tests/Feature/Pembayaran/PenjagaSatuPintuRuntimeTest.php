<?php

use App\Models\PesanProgram;
use App\Observers\PesanProgramObserver;
use App\Services\Payment\MidtransPaymentService;
use App\Services\Payment\PembayaranService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Tests\Support\PembayaranFixtures as F;

/**
 * Penjaga RUNTIME "satu pintu tulis" (PesanProgramObserver::updating): pelengkap pemindai teks di
 * PembayaranSatuPintuTest. Penulisan status lunas, paid_at, total_dibayar, lunas_at, atau total_tagihan pada pesanan yang
 * sudah ada dari kode aplikasi di luar PembayaranService dicatat sebagai peringatan (tidak ditolak). Yang sah, yaitu semua
 * method tulis PembayaranService, tidak boleh pernah memicunya.
 */
const PESAN_PENJAGA = 'satu pintu tulis dilanggar';

beforeEach(function () {
    F::siapkanPeran();
    $this->travelTo(Carbon::parse('2026-12-08 10:00:00', config('app.timezone')));
});

/** Pengamat yang menganggap penulisnya berkas di app/ (di tes, penulis aslinya tests/ sehingga sengaja tidak dilaporkan). */
function penjagaDariAplikasi(string $lokasi = 'app/Contoh/PenulisLiar.php:42'): PesanProgramObserver
{
    return new class(app(MidtransPaymentService::class), $lokasi) extends PesanProgramObserver
    {
        public function __construct(MidtransPaymentService $payments, private string $lokasiTiruan)
        {
            parent::__construct($payments);
        }

        protected function lokasiPenulis(): ?string
        {
            return $this->lokasiTiruan;
        }
    };
}

function tidakAdaPeringatanPenjaga(): void
{
    Log::shouldNotHaveReceived('warning', fn ($pesan) => str_contains((string) $pesan, PESAN_PENJAGA));
}

it('melaporkan penulisan ringkasan pembayaran dari kode aplikasi di luar PembayaranService, lengkap dengan kolom dan lokasinya', function () {
    $pesanan = F::pesanan('FULL');
    $pesanan->forceFill(['status' => 'paid_full', 'paid_at' => now(), 'total_dibayar' => 1500000, 'lunas_at' => now(), 'total_tagihan' => 1400000]);
    Log::spy();

    penjagaDariAplikasi()->updating($pesanan);

    Log::shouldHaveReceived('warning')->once()->withArgs(function ($pesan, $konteks) use ($pesanan) {
        return str_contains($pesan, PESAN_PENJAGA)
            && $konteks['pesan_program_id'] === $pesanan->id
            && $konteks['lokasi'] === 'app/Contoh/PenulisLiar.php:42'
            && $konteks['kolom'] === ['paid_at', 'total_dibayar', 'lunas_at', 'total_tagihan', 'status'];
    });
});

it('melaporkan juga status lunas versi lama (paid_dp, full, dp) tetapi tidak status lain', function (string $status, bool $dilaporkan) {
    $pesanan = F::pesanan('FULL');
    $pesanan->forceFill(['status' => $status]);
    Log::spy();

    penjagaDariAplikasi()->updating($pesanan);

    $dilaporkan
        ? Log::shouldHaveReceived('warning')->once()->withArgs(fn ($pesan) => str_contains($pesan, PESAN_PENJAGA))
        : tidakAdaPeringatanPenjaga();
})->with([
    'paid_full' => ['paid_full', true],
    'paid_dp' => ['paid_dp', true],
    'full (lama)' => ['full', true],
    'dp (lama)' => ['dp', true],
    'canceled' => ['canceled', false],
    'process_dp' => ['process_dp', false],
    'process_full' => ['process_full', false],
]);

it('tidak melaporkan perubahan kolom lain (nama, status midtrans, jenis pembayaran, diskon)', function () {
    $pesanan = F::pesanan('FULL');
    $pesanan->forceFill(['nama' => 'Nama Baru', 'midtrans_status' => 'pending', 'payment_type' => 'qris', 'discount_amount' => 5000, 'is_alumni' => true]);
    Log::spy();

    penjagaDariAplikasi()->updating($pesanan);

    tidakAdaPeringatanPenjaga();
});

it('tidak melaporkan penulisan dari luar berkas aplikasi (tes, tinker, skrip), supaya fixture tidak membanjiri log', function () {
    $pesanan = F::pesanan('FULL');
    Log::spy();

    // Penulisan nyata dari tes ini sendiri: penulisnya tests/, bukan app/
    $pesanan->forceFill(['status' => 'paid_full', 'paid_at' => now(), 'total_dibayar' => 1500000])->save();

    tidakAdaPeringatanPenjaga();
    expect($pesanan->fresh()->status)->toBe('paid_full');
});

it('semua method tulis PembayaranService lolos tanpa peringatan penjaga, walau penulisnya berkas aplikasi (PembayaranService.php)', function () {
    $super = F::superAdmin();
    $admin = F::admin();
    $layanan = F::layanan();
    Log::spy();

    // Penjaga yang SELALU menganggap penulisnya berkas app/: tanpa penanda "sedang di pintu", semua ini akan dilaporkan.
    // Dipasang pada instance observer yang sama dengan yang berjalan, lewat pendengar tambahan yang meniru updating().
    $penjaga = penjagaDariAplikasi('app/Services/Payment/PembayaranService.php:1');
    PesanProgram::updating(fn (PesanProgram $p) => $penjaga->updating($p));

    $dp = F::pesanan('DP');
    $baris = $layanan->catat($dp, F::data(), $admin);
    $layanan->catat($dp->fresh(), F::data(['jenis' => 'pelunasan', 'nominal' => 300000, 'dibayar_at' => '2026-12-05']), $admin);
    $layanan->koreksi($baris, 450000, '2026-12-01 09:00:00', 'Sesuai kwitansi', $super);
    $layanan->anggapLunas($dp->fresh(), 'Keringanan', $super);
    $layanan->catatRefund($dp->fresh(), 50000, 'Kelebihan transfer', $super);

    $penuh = F::pesanan();
    $layanan->batalkan($layanan->catat($penuh, F::data(['jenis' => 'penuh', 'nominal' => 1500000]), $admin), 'Salah input', $super);
    $layanan->tandaiBatal(F::pesanan(), $admin);
    $layanan->hitungUlang(F::lama()); // sentuhan pertama pesanan lama (migrasi)

    $midtrans = F::pesanan();
    app(MidtransPaymentService::class)->apply($midtrans, (object) [
        'order_id' => $midtrans->order_id, 'transaction_status' => 'settlement', 'fraud_status' => 'accept',
        'gross_amount' => '1500000.00', 'payment_type' => 'qris',
    ]);

    expect($midtrans->fresh()->status)->toBe('paid_full');
    tidakAdaPeringatanPenjaga();
});

it('penanda "sedang di pintu" dipulihkan walau method service gagal di tengah (tidak bocor ke penulisan berikutnya)', function () {
    $pesanan = F::pesanan('FULL');

    expect(PembayaranService::sedangDiPintu())->toBeFalse();

    F::tolak(fn () => F::layanan()->catat($pesanan, F::data(['nominal' => 99999999, 'jenis' => 'penuh']), F::admin()));

    expect(PembayaranService::sedangDiPintu())->toBeFalse();

    // Penulisan liar sesudahnya tetap dilaporkan
    $pesanan->forceFill(['total_dibayar' => 7]);
    Log::spy();
    penjagaDariAplikasi()->updating($pesanan);
    Log::shouldHaveReceived('warning')->once()->withArgs(fn ($pesan) => str_contains($pesan, PESAN_PENJAGA));
});

it('penjaga tidak pernah menggagalkan penyimpanan pesanan, walau penentuan lokasi penulisnya error', function () {
    $pengamat = new class(app(MidtransPaymentService::class)) extends PesanProgramObserver
    {
        protected function lokasiPenulis(): ?string
        {
            throw new RuntimeException('gagal membaca backtrace');
        }
    };

    $pesanan = F::pesanan('FULL');
    $pesanan->forceFill(['total_dibayar' => 7]);

    expect(fn () => $pengamat->updating($pesanan))->not->toThrow(Throwable::class);
});

it('lokasiPenulis asli mengembalikan null bila penulisnya bukan berkas di app/ (di sini: tes)', function () {
    $pengamat = new class(app(MidtransPaymentService::class)) extends PesanProgramObserver
    {
        public function lokasi(): ?string
        {
            return $this->lokasiPenulis();
        }
    };

    expect($pengamat->lokasi())->toBeNull();
});
