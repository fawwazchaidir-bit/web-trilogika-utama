<?php

namespace App\Observers;

use App\Models\PesanProgram;
use App\Services\Payment\MidtransPaymentService;
use App\Services\Payment\PembayaranService;
use Illuminate\Support\Facades\Log;
use Throwable;

class PesanProgramObserver
{
    /** Kolom ringkasan yang hanya boleh ditulis PembayaranService (status lunas dinilai terpisah di bawah). */
    private const KOLOM_MILIK_PINTU = ['paid_at', 'total_dibayar', 'lunas_at', 'total_tagihan'];

    private const STATUS_LUNAS = ['paid_full', 'paid_dp', 'full', 'dp'];

    public function __construct(private MidtransPaymentService $payments) {}

    /**
     * Jaring pengaman RUNTIME untuk "satu pintu tulis" pembayaran (pelengkap pemindai di PembayaranSatuPintuTest, yang
     * hanya membaca teks kode). Menulis status lunas, paid_at, total_dibayar, lunas_at, atau total_tagihan pada pesanan
     * yang sudah ada dari kode aplikasi di LUAR PembayaranService dicatat sebagai peringatan di log aplikasi, lengkap
     * dengan berkas:baris penulisnya. Penulisan tetap berjalan (tidak ditolak): menolak di produksi bisa memutus
     * pendaftaran atau webhook karena satu kode yang terlewat, sedangkan jejak perubahannya sudah tercatat di Log Aktivitas.
     *
     * Batasnya: hanya melihat penulisan lewat model (save/update pada instance). Query massal (`PesanProgram::...->update()`)
     * dan DB::table() tidak memicu event model; itu urusan pemindai. Penulisan dari tes, tinker, atau skrip (penulis
     * bukan berkas di app/) tidak dilaporkan supaya fixture tes tidak membanjiri log.
     */
    public function updating(PesanProgram $pesanProgram): void
    {
        if (PembayaranService::sedangDiPintu()) {
            return;
        }

        try {
            $kolom = array_values(array_filter(self::KOLOM_MILIK_PINTU, fn (string $k) => $pesanProgram->isDirty($k)));

            if ($pesanProgram->isDirty('status') && in_array($pesanProgram->status, self::STATUS_LUNAS, true)) {
                $kolom[] = 'status';
            }

            if ($kolom === []) {
                return;
            }

            $lokasi = $this->lokasiPenulis();

            if ($lokasi !== null) {
                Log::warning('Penulisan ringkasan pembayaran pesanan di luar PembayaranService (satu pintu tulis dilanggar)', [
                    'pesan_program_id' => $pesanProgram->getKey(),
                    'kolom' => $kolom,
                    'lokasi' => $lokasi,
                ]);
            }
        } catch (Throwable) {
            // Penjaga tidak boleh menggagalkan penyimpanan pesanan.
        }
    }

    /**
     * Berkas:baris kode aplikasi yang memanggil save()/update() (bingkai terdekat di luar vendor dan observer ini), atau
     * null bila penulisnya bukan berkas di app/ (tes, tinker, skrip).
     */
    protected function lokasiPenulis(): ?string
    {
        $vendor = base_path('vendor').DIRECTORY_SEPARATOR;
        $aplikasi = base_path('app').DIRECTORY_SEPARATOR;

        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 40) as $bingkai) {
            $berkas = $bingkai['file'] ?? null;

            if ($berkas === null || $berkas === __FILE__ || str_starts_with($berkas, $vendor)) {
                continue;
            }

            return str_starts_with($berkas, $aplikasi)
                ? substr($berkas, strlen(base_path()) + 1).':'.($bingkai['line'] ?? 0)
                : null;
        }

        return null;
    }

    /**
     * Kuota kode promo/referral dihitung tepat satu kali ketika pesanan
     * berstatus lunas, dari jalur mana pun (webhook, sinkronisasi otomatis,
     * maupun admin yang mengubah status secara manual).
     */
    public function saved(PesanProgram $pesanProgram): void
    {
        $this->payments->countCodeUsage($pesanProgram);
    }
}
