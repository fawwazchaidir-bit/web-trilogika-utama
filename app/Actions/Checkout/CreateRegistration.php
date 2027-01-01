<?php

namespace App\Actions\Checkout;

use App\Models\PesanProgram;
use App\Models\Program;
use App\Models\ProgramSchedule;
use App\Services\Checkout\PriceQuote;
use App\Services\Checkout\PricingService;
use App\Services\Payment\MidtransPaymentService;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Membuat pesanan pendaftaran dalam satu transaksi, termasuk pengecekan kuota
 * kode promo/referral. Pemanggilan Snap (Midtrans) SENGAJA bukan bagian dari
 * sini: jaringan lambat tidak boleh menahan kunci baris (lihat RequestSnapToken).
 *
 * Pengecekan kode + kunci kuota + penyimpanan pesanan ada di simpanDalamTransaksi() dan dipakai bersama oleh pendaftaran
 * publik (handle) dan pendaftar manual (CreateManualRegistration), sehingga aturan kuota tidak punya dua salinan.
 */
class CreateRegistration
{
    public function __construct(private PricingService $pricing) {}

    /**
     * @param  array<string, mixed>  $data  hasil validasi StoreRegistrationRequest
     *
     * @throws ValidationException bila kode promo/referral tidak valid atau kuotanya penuh
     */
    public function handle(array $data, ?CodeSelection $selection): Registration
    {
        $program = Program::with('schedules')->find($data['id_program']);
        $schedule = $program?->schedules->firstWhere('id', $data['program_schedule_id']);

        if (! $program || ! $schedule) {
            abort(404);
        }

        // Pendaftaran ditolak bila program nonaktif ATAU jadwal yang dipilih tidak terbuka
        // (status bukan 'open' atau end_time sudah lewat). Aturannya sama dengan halaman publik
        // (Program::isScheduleOpenForRegistration); tanpa ini request langsung ke server tetap
        // membuat pesanan (termasuk lunas gratis lewat promo 100%) pada program/jadwal yang ditutup.
        if (! $program->isScheduleOpenForRegistration($schedule)) {
            abort(404);
        }

        $this->pastikanHargaProgram($program);

        $paymentMethod = $data['payment_method'];
        $quote = $this->pricing->quote($program, $data['harga'], $paymentMethod);

        // Konfigurasi Midtrans di-set sekali di AppServiceProvider (config/midtrans.php)

        return $this->simpanDalamTransaksi($data, $program, $schedule, $quote, $selection, $paymentMethod);
    }

    /**
     * Harga NULL (data lama/impor) atau NEGATIF (salah ketik admin) bukan program gratis.
     * Gratis harus eksplisit (harga 0); tanpa ini harga <= 0 dihitung Rp0 dan pendaftar
     * langsung lunas tanpa membayar.
     *
     * @throws ValidationException
     */
    public function pastikanHargaProgram(Program $program): void
    {
        if ($program->harga === null || $program->harga < 0) {
            throw ValidationException::withMessages([
                'harga' => 'Harga program ini belum ditetapkan. Silakan hubungi admin.',
            ]);
        }
    }

    /**
     * Pengecekan kode promo/referral + kunci kuota + penyimpanan pesanan dalam SATU transaksi. Dipakai bersama pendaftaran
     * publik (handle) dan pendaftar manual; pemanggil lain hanya menyambung lewat OpsiSimpan, bukan menyalin logika ini.
     *
     * @param  array<string, mixed>  $data  isian peserta (hasil validasi form); payment_method hanya dipakai bila diberikan
     * @param  string|null  $paymentMethod  kunci config('payment.channels'); null untuk pesanan manual (tanpa channel Midtrans)
     *
     * @throws ValidationException bila kode promo/referral tidak valid atau kuotanya penuh
     */
    public function simpanDalamTransaksi(
        array $data,
        Program $program,
        ProgramSchedule $schedule,
        PriceQuote $quote,
        ?CodeSelection $selection,
        ?string $paymentMethod,
        ?OpsiSimpan $opsi = null,
    ): Registration {
        // Promo/Referral code only applies to FULL payment, not DP.
        // Kuota kode TIDAK dihitung di sini; dihitung saat pembayaran lunas
        // (MidtransPaymentService::countCodeUsage). Selama belum dibayar,
        // pesanan hanya "memesan" slot kuota (lihat ReservesUsageQuota).
        //
        // Cek kuota + simpan pesanan dilakukan dalam SATU transaksi, dan baris
        // kode dikunci (lockForUpdate) bila punya max_usage. Pesanan juga
        // langsung disimpan dengan status process_*, supaya langsung menahan
        // slot kuota sebelum request berikutnya mengecek. Tanpa ini, dua
        // pendaftar bersamaan sama-sama melihat "sisa 1" lalu keduanya lolos.
        $useCode = $quote->acceptsCode() && $selection !== null;

        // Apakah kode ini ber-kuota? Dicek DI LUAR transaksi (autocommit), karena
        // di InnoDB (REPEATABLE READ) SELECT biasa pertama di dalam transaksi
        // membentuk snapshot. Jika SELECT itu terjadi sebelum kunci diperoleh,
        // count() reservasi setelah kunci tetap memakai snapshot lama dan tidak
        // melihat pesanan yang baru di-commit pendaftar lain, sehingga kuota
        // tetap bisa jebol. Karena itu, di dalam transaksi query PERTAMA harus
        // langsung lockForUpdate (locking read tidak membentuk snapshot) dan
        // JANGAN menaruh SELECT biasa di atasnya.
        $isPromo = $selection?->isPromo ?? false;
        $codeModelClass = $selection?->modelClass() ?? \App\Models\ReferralCode::class;

        $findCode = fn (bool $lock) => $codeModelClass::query()
            ->whereKey($selection?->id)
            ->where('code', $selection?->text)
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->first();

        $needsLock = $useCode && (bool) optional($findCode(false))->max_usage;

        return DB::transaction(function () use ($data, $program, $schedule, $paymentMethod, $quote, $useCode, $needsLock, $isPromo, $findCode, $opsi) {
            $promoCodeId = null;
            $referralCodeId = null;
            $codeModel = null;

            if ($useCode) {
                // Kode (teks) wajib dikirim dan harus cocok dengan ID hasil validasi,
                // supaya ID promo tidak bisa ditebak-tebak tanpa mengetahui kodenya.
                // Kode ber-kuota: pendaftar lain yang memakai kode sama menunggu
                // transaksi ini selesai, lalu menghitung kuota dari data terbaru.
                $codeModel = $findCode($needsLock);

                $error = $codeModel
                    ? $codeModel->getValidationError($program->id)
                    : ($isPromo ? 'Kode promo tidak valid, silakan terapkan ulang.' : 'Kode referral tidak valid, silakan terapkan ulang.');
                if ($error) {
                    throw ValidationException::withMessages(['promo_code' => $error]);
                }

                if ($isPromo) {
                    $promoCodeId = $codeModel->id;
                    $quote = $this->pricing->applyPromo($quote, $codeModel);
                } else {
                    $referralCodeId = $codeModel->id;
                    // Cashback dihitung untuk pemilik kode, bukan user yang mendaftar
                    $quote = $this->pricing->applyReferral($quote, $codeModel);
                }
            }

            // Pemeriksaan yang harus atomik dengan penyimpanan, SESUDAH kunci kode (urutan kunci: kode lalu jadwal);
            // alur publik tidak punya.
            if ($opsi?->sesudahKunciKode !== null) {
                ($opsi->sesudahKunciKode)($schedule);
            }

            // Penyesuaian harga setelah kode (harga khusus pendaftar manual); alur publik tidak punya.
            if ($opsi?->sesudahKode !== null) {
                $quote = ($opsi->sesudahKode)($quote, $codeModel);
            }

            $order = $this->saveOrder($data, $schedule->id, $paymentMethod, $quote, $promoCodeId, $referralCodeId, $program, $opsi?->isiTambahan);

            if ($opsi?->sesudahSimpan !== null) {
                ($opsi->sesudahSimpan)($order, $quote);
            }

            return new Registration($order, $program, $schedule, $quote);
        });
    }

    private function saveOrder(array $data, int $scheduleId, ?string $paymentMethod, PriceQuote $quote, ?int $promoCodeId, ?int $referralCodeId, Program $program, ?Closure $isiTambahan = null): PesanProgram
    {
        $order = new PesanProgram([
            'nama' => $data['nama'],
            'email' => $data['email'],
            'no_hp' => $data['no_hp'],
            'tempat_lahir' => $data['tempat_lahir'],
            'tgl_lahir' => $data['tgl_lahir'],
            'jenis_kelamin' => $data['jenis_kelamin'],
            'profesi' => $data['profesi'],
            'instansi' => $data['instansi'],
            'alamat_ktp' => $data['alamat_ktp'],
            'alamat_domisili' => $data['alamat_domisili'],
            'pendidikan' => $data['pendidikan'],
            'nama_sekolah' => $data['nama_sekolah'],
            'id_program' => $data['id_program'],
            'program_schedule_id' => $scheduleId,
            'payment_method' => $paymentMethod,
        ]);

        // Kolom sensitif (harga, biaya, status, promo/referral) dihitung server dan
        // sengaja bukan $fillable, jadi di-set eksplisit dengan forceFill.
        $order->forceFill([
            'harga' => $quote->harga,
            'admin_fee' => $quote->adminFee,
            'status' => $quote->status,
            // Promo and Referral code data
            'promo_code_id' => $promoCodeId,
            'referral_code_id' => $referralCodeId,
            'discount_amount' => $quote->discountAmount,
            'cashback_amount' => $quote->cashbackAmount,
            // Tagihan penuh disimpan SEKALI saat pesanan dibuat, supaya sisa tagihan tidak ikut berubah bila harga program
            // diedit kemudian (lihat totalTagihan()). `harga` tetap nominal transaksi Midtrans pertama.
            'total_tagihan' => $this->totalTagihan($quote, $program),
        ]);

        // Isian tambahan pemanggil non-publik (pendaftar manual). SEBELUM aturan gratis di bawah: total Rp0 selalu menang
        // (payment_type free), apa pun yang diisi di sini.
        if ($isiTambahan !== null) {
            $isiTambahan($order, $quote);
        }

        // Total Rp0 (promo 100%, promo nominal >= harga, program gratis): langsung lunas, tanpa
        // Midtrans. Status lunas dari awal berarti PesanProgramObserver menghitung kuota kode
        // tepat sekali pada save() ini (code_usage_counted_at mencegah hitung ganda). Jalur ini
        // hanya tercapai SETELAH kode lolos validasi di dalam transaksi yang sama.
        // Kode hanya berlaku untuk FULL, jadi total Rp0 tidak pernah terjadi pada opsi DP;
        // bila suatu saat terjadi, tetap dicatat paid_full sesuai keputusan manajemen.
        if ($quote->isFree()) {
            $order->forceFill([
                'status' => MidtransPaymentService::STATUS_PAID_FULL,
                'admin_fee' => 0,
                'paid_at' => now(),
                'payment_type' => MidtransPaymentService::PAYMENT_TYPE_FREE,
                'midtrans_status' => MidtransPaymentService::PAYMENT_TYPE_FREE,
            ]);
        }

        $order->save();

        // uuid dibuat di event creating; order_id Midtrans = uuid
        $order->forceFill(['order_id' => $order->uuid])->save();

        return $order;
    }

    /**
     * Jumlah yang harus dibayar penuh peserta (tanpa biaya admin):
     *  - FULL  : harga setelah promo ($quote->harga sudah dipotong applyPromo);
     *  - DP    : harga program PENUH. Promo/referral tidak berlaku untuk DP (PriceQuote::acceptsCode hanya menerima
     *            kode untuk FULL), jadi tidak ada potongan yang perlu dikurangkan; $quote->harga di sini hanya nominal DP;
     *  - gratis: 0 (pesanan langsung lunas tanpa Midtrans dan tanpa baris pembayaran).
     */
    private function totalTagihan(PriceQuote $quote, Program $program): int
    {
        if ($quote->isFree()) {
            return 0;
        }

        $nilai = $quote->status === MidtransPaymentService::STATUS_PROCESS_DP ? $program->harga : $quote->harga;

        return (int) round((float) $nilai);
    }
}
