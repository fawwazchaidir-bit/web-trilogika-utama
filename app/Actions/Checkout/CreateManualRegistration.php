<?php

namespace App\Actions\Checkout;

use App\Models\PembayaranPesanan;
use App\Models\PesanProgram;
use App\Models\Program;
use App\Models\ProgramSchedule;
use App\Models\ReferralCode;
use App\Models\User;
use App\Services\Checkout\PriceQuote;
use App\Services\Checkout\PricingService;
use App\Services\Payment\MidtransPaymentService;
use App\Services\Payment\PembayaranService;
use App\Support\AuditLog;
use App\Support\DashboardMetrics;
use App\Support\Rupiah;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Pendaftar manual: admin menginput peserta yang membayar langsung di kantor atau lokasi (tunai, transfer ke rekening,
 * EDC). Pesanan tetap masuk omzet dashboard, LMS, ekspor, dan log aktivitas, tanpa lewat Midtrans.
 *
 * Tidak ada salinan logika checkout: pengecekan kode promo/referral, kunci kuota, dan penyimpanan pesanan dikerjakan
 * CreateRegistration::simpanDalamTransaksi (yang dipakai juga alur publik); di sini hanya yang khas manual:
 *  - jadwal: admin hanya boleh jadwal terbuka, super-admin boleh jadwal tertutup/lewat (input susulan);
 *  - harga: PricingService::quoteManual (biaya admin selalu 0), promo/referral hanya FULL, lalu HARGA KHUSUS super-admin
 *    (menggantikan harga SETELAH promo; alasan wajib; dicatat sebagai harga_sistem vs harga_dipakai di log). Cashback
 *    referral ikut harga akhir (dihitung ulang, Rp0 berarti 0; cashback_sistem vs cashback_dipakai di log bila berubah);
 *  - penanda: payment_type = midtrans_status = manual, payment_method null, order_id = uuid, Snap tidak pernah dipanggil;
 *  - sudah bayar: pembayaran dicatat lewat PembayaranService::catat (baris dp atau penuh, sumber manual; metode, no.
 *    kwitansi, bukti, dan catatan ada di baris itu). Status dan paid_at DITURUNKAN service, tidak ditulis di sini; kuota
 *    kode promo dihitung sekali saat lunas oleh PesanProgramObserver, seperti pesanan lain;
 *  - belum bayar: status awal process_full/process_dp tanpa baris pembayaran; total_tagihan terisi seperti pesanan publik;
 *  - total Rp0 (promo 100%, harga khusus 0): tetap payment_type free, lunas, tanpa baris pembayaran (aturan gratis yang ada);
 *  - cek duplikat email di jadwal yang sama (peringatan, bisa dikonfirmasi): diperiksa di awal (gagal cepat) dan DIULANG di
 *    dalam transaksi sesudah baris jadwal dikunci, supaya dua permintaan serentak tidak sama-sama lolos;
 *  - AuditLog pendaftar_manual_dibuat setelah tersimpan (model PesanProgram tidak mencatat event created).
 *
 * Tidak dibungkus transaksi di sini: pengecekan kode promo ber-kuota harus memulai transaksinya dengan locking read tanpa
 * SELECT biasa di atasnya (lihat catatan di CreateRegistration::simpanDalamTransaksi). Pencatatan pembayaran berjalan di
 * transaksi yang sama lewat OpsiSimpan, jadi pembayaran yang ditolak membatalkan pesanannya.
 */
class CreateManualRegistration
{
    public const EVENT_DIBUAT = 'pendaftar_manual_dibuat';

    public const PESAN_JADWAL_TUTUP = 'Jadwal ini sudah ditutup. Hubungi super-admin untuk input susulan.';

    public const PESAN_PROGRAM_NONAKTIF = 'Program ini sedang tidak aktif. Hubungi super-admin untuk input susulan.';

    public function __construct(
        private CreateRegistration $register,
        private PricingService $pricing,
        private PembayaranService $buku,
    ) {}

    /**
     * @param  array<string, mixed>  $data  hasil validasi StoreManualRegistrationRequest
     *
     * @throws ValidationException jadwal tertutup (admin), duplikat tanpa konfirmasi, kode promo tidak valid, dan sejenisnya
     * @throws \App\Exceptions\PembayaranDitolak penolakan bisnis pencatatan pembayaran (pesanan ikut dibatalkan)
     */
    public function handle(array $data, ?CodeSelection $kode, User $admin): Registration
    {
        $superAdmin = $admin->hasRole('super-admin');

        [$program, $schedule] = $this->muatProgramDanJadwal($data);
        $jadwalTerbuka = $program->isScheduleOpenForRegistration($schedule);

        if (! $superAdmin) {
            if ($program->status !== 'active') {
                throw ValidationException::withMessages(['id_program' => self::PESAN_PROGRAM_NONAKTIF]);
            }

            if (! $jadwalTerbuka) {
                throw ValidationException::withMessages(['program_schedule_id' => self::PESAN_JADWAL_TUTUP]);
            }
        }

        $this->register->pastikanHargaProgram($program);

        $jenis = (string) $data['jenis_bayar'];
        $quote = $this->pricing->quoteManual($program, $jenis);

        if ($jenis === 'DP' && $quote->status !== MidtransPaymentService::STATUS_PROCESS_DP) {
            throw ValidationException::withMessages(['jenis_bayar' => 'Program ini tidak menyediakan pembayaran DP.']);
        }

        if ($kode !== null && ! $quote->acceptsCode()) {
            throw ValidationException::withMessages(['promo_code' => 'Kode promo atau referral hanya berlaku untuk pembayaran penuh (FULL).']);
        }

        $hargaKhusus = $this->hargaKhusus($data, $program, $quote, $superAdmin);

        $konfirmasiDuplikat = (bool) ($data['konfirmasi_duplikat'] ?? false);

        // Pemeriksaan awal di luar transaksi: gagal cepat dengan pesan yang sama tanpa menahan kunci apa pun. Yang
        // menentukan adalah pemeriksaan ulang di dalam transaksi (sesudahKunciKode di bawah).
        if (! $konfirmasiDuplikat) {
            $this->tolakBilaDuplikat($data, $schedule);
        }

        $sudahBayar = ($data['status_bayar'] ?? null) === 'sudah';
        $hargaSistem = null;
        $cashbackSistem = null;
        $cashbackDipakai = null;
        $baris = null;

        $opsi = new OpsiSimpan(
            // Cek duplikat harus atomik dengan penyimpanan: dua permintaan yang sama persis (klik ganda, dua tab, retry
            // proxy) sama-sama lolos pemeriksaan awal dan membuat dua pesanan lunas (omzet ganda). Di dalam transaksi,
            // baris jadwal dikunci (sesudah kunci baris kode, jadi urutannya selalu kode lalu jadwal), sehingga permintaan
            // kedua menunggu yang pertama commit lalu melihat pesanannya. Tanpa konfirmasi admin saja: pendaftaran ganda
            // yang sudah dikonfirmasi memang diizinkan dan tidak perlu diserialkan.
            sesudahKunciKode: function (ProgramSchedule $jadwal) use ($data, $konfirmasiDuplikat): void {
                if ($konfirmasiDuplikat) {
                    return;
                }

                ProgramSchedule::query()->whereKey($jadwal->getKey())->lockForUpdate()->first(['id']);

                $this->tolakBilaDuplikat($data, $jadwal, kunci: true);
            },
            // Harga khusus menggantikan harga SETELAH promo/referral (kode sudah divalidasi dan dikunci di transaksi).
            // Cashback referral ikut harga akhir: dihitung ulang dengan aturan yang sama dengan alur publik (persen dari
            // harga, tidak pernah melebihi harga; harga akhir Rp0 berarti cashback 0). Tanpa ini pemilik kode dibayar
            // cashback dari harga sistem untuk uang yang tidak pernah masuk.
            sesudahKode: function (PriceQuote $setelahKode, ?Model $kodeDipakai) use ($hargaKhusus, &$hargaSistem, &$cashbackSistem, &$cashbackDipakai): PriceQuote {
                $hargaSistem = $this->rupiah($setelahKode->harga);

                if ($hargaKhusus === null) {
                    return $setelahKode;
                }

                $akhir = $setelahKode->withHarga($hargaKhusus);

                if ($kodeDipakai instanceof ReferralCode) {
                    $akhir = $this->pricing->applyReferral($akhir, $kodeDipakai);

                    if ($this->rupiah($akhir->cashbackAmount) !== $this->rupiah($setelahKode->cashbackAmount)) {
                        $cashbackSistem = $this->rupiah($setelahKode->cashbackAmount);
                        $cashbackDipakai = $this->rupiah($akhir->cashbackAmount);
                    }
                }

                return $akhir;
            },
            isiTambahan: function (PesanProgram $order) use ($data, $admin, $hargaKhusus): void {
                $order->forceFill([
                    'payment_type' => MidtransPaymentService::PAYMENT_TYPE_MANUAL,
                    'midtrans_status' => MidtransPaymentService::PAYMENT_TYPE_MANUAL,
                    'payment_method' => null,
                    'admin_fee' => 0,
                    'catatan_admin' => $this->teks($data['catatan_admin'] ?? null),
                    'dibuat_oleh' => $admin->getKey(),
                    'alasan_harga_khusus' => $hargaKhusus === null ? null : $this->teks($data['alasan_harga_khusus'] ?? null),
                ]);
            },
            sesudahSimpan: function (PesanProgram $order, PriceQuote $akhir) use ($data, $admin, $sudahBayar, &$baris): void {
                // Total Rp0 mengikuti aturan gratis yang ada: lunas tanpa baris pembayaran, tidak dicatat sebagai bayar manual.
                if (! $sudahBayar || $akhir->isFree()) {
                    return;
                }

                $baris = $this->buku->catat($order, [
                    'jenis' => $akhir->status === MidtransPaymentService::STATUS_PROCESS_DP
                        ? PembayaranPesanan::JENIS_DP
                        : PembayaranPesanan::JENIS_PENUH,
                    'nominal' => $this->rupiah($akhir->harga),
                    'dibayar_at' => $data['tanggal_bayar'] ?? null,
                    'metode' => $data['metode_bayar_manual'] ?? null,
                    'no_kwitansi' => $data['no_kwitansi'] ?? null,
                    'bukti_bayar' => $data['bukti_bayar'] ?? null,
                    'catatan' => $data['catatan_admin'] ?? null,
                ], $admin);
            },
        );

        try {
            $registration = $this->register->simpanDalamTransaksi($data, $program, $schedule, $quote, $kode, null, $opsi);
        } catch (Throwable $e) {
            // Transaksi dibatalkan: berkas bukti yang sempat tersimpan tidak boleh tertinggal tanpa pemilik.
            if ($baris?->bukti_bayar !== null) {
                Storage::disk('local')->delete($baris->bukti_bayar);
            }

            throw $e;
        }

        // Pesanan yang sudah bayar membuang cache dasbor lewat PembayaranService::catat. Belum bayar (kartu Belum bayar
        // manual) dan gratis (kartu Gratis) tidak melewati service itu, jadi cache dilupakan di sini; kartu tagihan tidak
        // boleh basi sampai TTL habis tepat saat admin membuka dasbor sesudah menginput. Setelah commit terluar, dan
        // kegagalan cache tidak boleh membatalkan pesanan yang sudah tersimpan.
        if (! $sudahBayar || $registration->isFree()) {
            DB::afterCommit(fn () => AuditLog::tahanGagal(fn () => DashboardMetrics::lupakanCache(), 'lupakan cache dashboard setelah pendaftar manual'));
        }

        $this->catatLog($registration, $data, $admin, $jadwalTerbuka, $hargaSistem, $hargaKhusus, $baris, $cashbackSistem, $cashbackDipakai);

        return $registration;
    }

    /** "Lunas DP", "Lunas Penuh", atau "Belum bayar": status pesanan dalam bahasa admin (pesan sukses dan peringatan duplikat). */
    public static function labelStatus(PesanProgram $pesanan): string
    {
        return match ($pesanan->status) {
            MidtransPaymentService::STATUS_PAID_DP, 'dp' => 'Lunas DP',
            MidtransPaymentService::STATUS_PAID_FULL, 'full' => 'Lunas Penuh',
            MidtransPaymentService::STATUS_CANCELED => 'Dibatalkan',
            default => 'Belum bayar',
        };
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: Program, 1: ProgramSchedule}
     *
     * @throws ValidationException
     */
    private function muatProgramDanJadwal(array $data): array
    {
        $program = Program::with('schedules')->find($data['id_program']);

        if (! $program) {
            throw ValidationException::withMessages(['id_program' => 'Program tidak ditemukan.']);
        }

        $schedule = $program->schedules->firstWhere('id', $data['program_schedule_id']);

        if (! $schedule) {
            throw ValidationException::withMessages(['program_schedule_id' => 'Jadwal tidak sesuai dengan program yang dipilih.']);
        }

        return [$program, $schedule];
    }

    /**
     * Harga khusus (nego) dalam rupiah bulat, atau null bila tidak dipakai. Hanya super-admin (server menolak 403 untuk
     * admin biasa, juga bila request-nya lolos Form Request), alasan wajib. Pada DP, harga khusus menggantikan nominal
     * DP dan harus di antara Rp1 dan harga program (DP tidak boleh melampaui tagihan penuh).
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     */
    private function hargaKhusus(array $data, Program $program, PriceQuote $quote, bool $superAdmin): ?int
    {
        $nilai = $data['harga_khusus'] ?? null;

        if ($nilai === null || $nilai === '') {
            return null;
        }

        if (! $superAdmin) {
            abort(403, 'Harga khusus hanya boleh diatur oleh super-admin.');
        }

        if ($this->teks($data['alasan_harga_khusus'] ?? null) === null) {
            throw ValidationException::withMessages(['alasan_harga_khusus' => 'Alasan harga khusus wajib diisi.']);
        }

        $harga = $this->rupiah($nilai);

        if ($quote->status === MidtransPaymentService::STATUS_PROCESS_DP) {
            $batas = $this->rupiah($program->harga);

            if ($harga < 1 || $harga > $batas) {
                throw ValidationException::withMessages([
                    'harga_khusus' => 'Harga khusus untuk DP harus lebih dari Rp 0 dan tidak boleh melebihi harga program ('.Rupiah::format($batas).').',
                ]);
            }
        }

        return $harga;
    }

    /**
     * Email yang sama (tanpa membedakan huruf besar/kecil) di jadwal yang sama, belum dihapus (soft delete) dan tidak
     * dibatalkan: bisa jadi pendaftaran ganda, jadi admin diminta mengonfirmasi. Pesan memuat status dan tanggal pesanan
     * yang ada supaya admin bisa memutuskan; isian form dipertahankan oleh pemanggil (ValidationException = withInput).
     *
     * @param  array<string, mixed>  $data
     * @param  bool  $kunci  pemeriksaan di dalam transaksi setelah baris jadwal terkunci: locking read, supaya pesanan yang
     *                       baru di-commit permintaan lain terbaca walau snapshot transaksi ini sudah terbentuk lebih awal
     *                       (InnoDB REPEATABLE READ; SELECT biasa memakai snapshot lama)
     *
     * @throws ValidationException
     */
    private function tolakBilaDuplikat(array $data, ProgramSchedule $schedule, bool $kunci = false): void
    {
        $email = mb_strtolower(trim((string) $data['email']));

        $lama = PesanProgram::query()
            ->where('program_schedule_id', $schedule->getKey())
            ->whereRaw('LOWER(email) = ?', [$email])
            ->where('status', '!=', MidtransPaymentService::STATUS_CANCELED)
            ->when($kunci, fn ($q) => $q->lockForUpdate())
            ->orderByDesc('id')
            ->first(['id', 'status', 'created_at']);

        if ($lama === null) {
            return;
        }

        throw ValidationException::withMessages([
            'konfirmasi_duplikat' => 'Peserta dengan email ini sudah terdaftar di jadwal yang sama (status: '.self::labelStatus($lama)
                .', tanggal: '.$lama->created_at?->format('d-m-Y').'). Centang konfirmasi bila memang ingin menambah pendaftaran baru.',
        ]);
    }

    /**
     * Satu entri log untuk pembuatan (model PesanProgram hanya mencatat updated/deleted/restored). Tanpa data pribadi
     * peserta; harga_sistem vs harga_dipakai hanya bila harga khusus dipakai.
     *
     * @param  array<string, mixed>  $data
     */
    private function catatLog(Registration $registration, array $data, User $admin, bool $jadwalTerbuka, ?int $hargaSistem, ?int $hargaKhusus, ?PembayaranPesanan $baris, ?int $cashbackSistem, ?int $cashbackDipakai): void
    {
        $order = $registration->order;
        $schedule = $registration->schedule;

        $rincian = [
            'pesan_program_id' => $order->getKey(),
            'order_id' => (string) $order->order_id,
            'program_id' => $registration->program->getKey(),
            'program' => $registration->program->title,
            'program_schedule_id' => $schedule->getKey(),
            'jadwal' => $schedule->start_time?->format('d-m-Y').' s/d '.$schedule->end_time?->format('d-m-Y'),
            'jadwal_tertutup' => ! $jadwalTerbuka,
            'jenis_bayar' => $data['jenis_bayar'],
            'status_bayar' => $data['status_bayar'],
            'status_pesanan' => $order->status,
            'gratis' => $registration->isFree(),
            'nominal' => $this->rupiah($order->harga),
            'tagihan' => (int) $order->total_tagihan,
            'dibayar' => (int) $order->total_dibayar,
            'metode' => $baris?->metode,
            'no_kwitansi' => $baris?->no_kwitansi,
            'tanggal_bayar' => $baris?->dibayar_at?->toIso8601String(),
            'bukti_diunggah' => $baris?->bukti_bayar !== null,
            'promo_code_id' => $order->promo_code_id,
            'referral_code_id' => $order->referral_code_id,
            'dibuat_oleh' => $admin->getKey(),
        ];

        if ($hargaKhusus !== null) {
            $rincian += [
                'harga_khusus' => true,
                'harga_sistem' => $hargaSistem,
                'harga_dipakai' => $hargaKhusus,
                'alasan_harga_khusus' => $this->teks($data['alasan_harga_khusus'] ?? null),
            ];

            // Cashback referral hanya dicatat bila harga khusus mengubahnya (lama dari harga sistem, baru dari harga dipakai).
            if ($cashbackDipakai !== null) {
                $rincian += ['cashback_sistem' => $cashbackSistem, 'cashback_dipakai' => $cashbackDipakai];
            }
        }

        AuditLog::record(self::EVENT_DIBUAT, $order, $rincian, 'admin', $admin);
    }

    private function rupiah(mixed $nilai): int
    {
        return (int) round((float) $nilai);
    }

    private function teks(mixed $nilai): ?string
    {
        $nilai = trim((string) $nilai);

        return $nilai === '' ? null : $nilai;
    }
}
