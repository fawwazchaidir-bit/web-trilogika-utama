<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\PembayaranDitolak;
use App\Http\Controllers\Concerns\MenanganiPembayaranDitolak;
use App\Http\Controllers\Controller;
use App\Http\Requests\Pembayaran\AnggapLunasRequest;
use App\Http\Requests\Pembayaran\BatalkanPembayaranRequest;
use App\Http\Requests\Pembayaran\CatatPembayaranRequest;
use App\Http\Requests\Pembayaran\CatatRefundRequest;
use App\Models\PembayaranPesanan;
use App\Models\PesanProgram;
use App\Services\Payment\MidtransPaymentService;
use App\Services\Payment\PembayaranService;
use App\Support\Rupiah;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * Aksi pembayaran di halaman detail pesanan (panel "Pembayaran"). Controller ini hanya menerjemahkan permintaan web;
 * seluruh aturan bisnis dan penulisan ada di PembayaranService (satu pintu tulis).
 *
 * Hak akses (route group admin = admin atau super-admin; yang khusus super-admin dikunci DUA lapis: middleware route dan
 * authorize() Form Request):
 *  - catat pembayaran, unduh bukti : admin dan super-admin;
 *  - batalkan (void), refund, anggap lunas : hanya super-admin.
 */
class PembayaranPesananController extends Controller
{
    use MenanganiPembayaranDitolak;

    /**
     * Tipe isi bukti yang boleh disajikan, ditentukan dari ekstensi yang disimpan service (jenis berkas sudah diperiksa
     * dari ISI saat unggah). Tidak pernah memakai nama atau tipe kiriman klien. Hanya gambar yang ditampilkan di
     * peramban; PDF selalu diunduh.
     */
    private const TIPE_BUKTI = [
        'jpg' => ['image/jpeg', true],
        'jpeg' => ['image/jpeg', true],
        'png' => ['image/png', true],
        'pdf' => ['application/pdf', false],
    ];

    public function __construct(private readonly PembayaranService $pembayaran) {}

    /** Catat DP, pembayaran penuh, atau pelunasan. */
    public function store(CatatPembayaranRequest $request, PesanProgram $pesanProgram): RedirectResponse
    {
        try {
            $baris = $this->pembayaran->catat($pesanProgram, $request->dataPembayaran(), $request->user());
        } catch (PembayaranDitolak $e) {
            return $this->tanggapiPenolakan($e, $this->halamanDetail($pesanProgram));
        }

        return redirect($this->halamanDetail($pesanProgram))
            ->with('success', $baris->frasaPembayaran().' '.Rupiah::format($baris->nominal).' berhasil dicatat. '.$this->ringkasStatus($pesanProgram));
    }

    /** Void satu pembayaran. Baris tetap ada (dicoret) dengan alasan dan pembatalnya. */
    public function batalkan(BatalkanPembayaranRequest $request, PesanProgram $pesanProgram, PembayaranPesanan $pembayaran): RedirectResponse
    {
        $this->pastikanMilikPesanan($pesanProgram, $pembayaran);

        try {
            $this->pembayaran->batalkan($pembayaran, $request->alasan(), $request->user());
        } catch (PembayaranDitolak $e) {
            return $this->tanggapiPenolakan($e, $this->halamanDetail($pesanProgram));
        }

        // Objek pesanan dari route binding belum menerima hasil void; ambil ulang untuk ringkasan yang benar.
        $pesanProgram->refresh();

        return redirect($this->halamanDetail($pesanProgram))
            ->with('success', $pembayaran->frasaPembayaran().' '.Rupiah::format($pembayaran->nominal).' dibatalkan (baris tetap tercatat di riwayat). '.$this->ringkasStatus($pesanProgram));
    }

    /** Refund: uang dikembalikan ke peserta; mengurangi total dibayar dan omzet pada tanggal refund. */
    public function refund(CatatRefundRequest $request, PesanProgram $pesanProgram): RedirectResponse
    {
        $statusSebelumnya = (string) $pesanProgram->status;

        try {
            $baris = $this->pembayaran->catatRefund($pesanProgram, $request->nominal(), $request->alasan(), $request->user(), $request->dataTambahan());
        } catch (PembayaranDitolak $e) {
            return $this->tanggapiPenolakan($e, $this->halamanDetail($pesanProgram));
        }

        return redirect($this->halamanDetail($pesanProgram))
            ->with('success', 'Refund '.Rupiah::format($baris->nominal).' berhasil dicatat. '.$this->ringkasStatus($pesanProgram).$this->catatanSetelahRefund($pesanProgram, $statusSebelumnya));
    }

    /** Sisa tagihan ditutup sebagai potongan harga (total tagihan turun, diskon naik, pesanan lunas). */
    public function anggapLunas(AnggapLunasRequest $request, PesanProgram $pesanProgram): RedirectResponse
    {
        try {
            $this->pembayaran->anggapLunas($pesanProgram, $request->alasan(), $request->user());
        } catch (PembayaranDitolak $e) {
            return $this->tanggapiPenolakan($e, $this->halamanDetail($pesanProgram));
        }

        return redirect($this->halamanDetail($pesanProgram))
            ->with('success', 'Sisa tagihan dijadikan potongan dan pesanan dinyatakan lunas. '.$this->ringkasStatus($pesanProgram));
    }

    /**
     * Unduh bukti pembayaran dari disk PRIVATE (storage/app/bukti-bayar; tidak ada URL publiknya). Admin dan super-admin.
     *
     * Pengamanan: pembayaran harus milik pesanan di URL (anti-IDOR); path harus di bawah bukti-bayar/ tanpa "..";
     * Content-Type dari daftar tetap (bukan tebakan isi), nosniff, nama berkas dibuat server (bukan nama dari klien);
     * gambar disajikan inline dengan CSP tertutup, PDF selalu diunduh; tidak boleh disimpan di cache bersama.
     */
    public function bukti(PesanProgram $pesanProgram, PembayaranPesanan $pembayaran): Response
    {
        $this->pastikanMilikPesanan($pesanProgram, $pembayaran);

        $path = (string) $pembayaran->bukti_bayar;
        $prefiks = PembayaranService::FOLDER_BUKTI.'/';

        abort_if($path === '' || ! str_starts_with($path, $prefiks) || str_contains($path, '..'), 404);

        $disk = Storage::disk('local');
        // fileExists, bukan exists: exists() juga benar untuk direktori (mis. "bukti-bayar/" hasil data yang dimanipulasi),
        // lalu response() gagal mengambil ukuran berkas dan menjadi 500.
        abort_unless($disk->fileExists($path), 404);

        $ekstensi = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        [$tipe, $inline] = self::TIPE_BUKTI[$ekstensi] ?? ['application/octet-stream', false];
        $nama = 'bukti-pembayaran-'.$pesanProgram->getKey().'-'.$pembayaran->getKey().(isset(self::TIPE_BUKTI[$ekstensi]) ? '.'.$ekstensi : '');

        $header = [
            'Content-Type' => $tipe,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store, max-age=0',
        ];

        if ($inline) {
            $header['Content-Security-Policy'] = "default-src 'none'; sandbox";
        }

        return $disk->response($path, $nama, $header, $inline ? 'inline' : 'attachment');
    }

    /** Anti-IDOR: pembayaran harus milik pesanan yang ada di URL. */
    private function pastikanMilikPesanan(PesanProgram $pesanProgram, PembayaranPesanan $pembayaran): void
    {
        abort_unless((int) $pembayaran->pesan_program_id === (int) $pesanProgram->getKey(), 404);
    }

    private function halamanDetail(PesanProgram $pesanProgram): string
    {
        return route('admin.pesan-program.show', $pesanProgram);
    }

    /**
     * Akibat refund yang mudah mengejutkan, dijelaskan di pesan sukses (status diturunkan dari pembayaran, bukan diketik):
     *  - pesanan yang tadinya lunas kini punya sisa dan masuk Piutang DP, padahal bila refund itu potongan harga peserta tidak
     *    berutang lagi; jalan keluarnya "Anggap lunas" (super-admin, sama dengan pelaku refund);
     *  - seluruh uang kembali: pesanan kembali menunggu bayar, bukan batal; pembatalan tetap lewat tombol Canceled.
     */
    private function catatanSetelahRefund(PesanProgram $pesanProgram, string $statusSebelumnya): string
    {
        $tadinyaLunas = in_array($statusSebelumnya, [MidtransPaymentService::STATUS_PAID_FULL, 'full'], true);

        if ($tadinyaLunas && $pesanProgram->sisaTagihan() > 0) {
            return ' Pesanan ini tadinya lunas dan kini punya sisa '.Rupiah::format($pesanProgram->sisaTagihan())
                .' yang tercatat sebagai Piutang DP. Bila pengembalian ini adalah potongan harga (peserta tidak lagi berutang), tutup sisanya dengan "Anggap lunas".';
        }

        if ((int) $pesanProgram->total_dibayar <= 0 && in_array($pesanProgram->status, MidtransPaymentService::PENDING_STATUSES, true)) {
            return ' Seluruh pembayaran sudah dikembalikan, jadi pesanan kembali menunggu pembayaran. Bila pendaftaran dibatalkan, tandai pesanan Canceled.';
        }

        return '';
    }

    /** Status dan sisa tagihan sesudah aksi, untuk pesan sukses ("Status: paid_dp. Sisa tagihan: Rp 1.000.000."). */
    private function ringkasStatus(PesanProgram $pesanProgram): string
    {
        return 'Status pesanan: '.$pesanProgram->status.'. Sisa tagihan: '.Rupiah::format($pesanProgram->sisaTagihan()).'.';
    }
}
