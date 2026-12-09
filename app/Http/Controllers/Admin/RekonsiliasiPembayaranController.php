<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\PembayaranDitolak;
use App\Http\Controllers\Concerns\MenanganiPembayaranDitolak;
use App\Http\Controllers\Controller;
use App\Http\Requests\Pembayaran\BukanPelunasanRequest;
use App\Http\Requests\Pembayaran\KonfirmasiRekonsiliasiRequest;
use App\Http\Requests\Pembayaran\KoreksiPembayaranRequest;
use App\Models\PembayaranPesanan;
use App\Services\Payment\PembayaranService;
use App\Support\Rupiah;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Halaman "Perlu Rekonsiliasi" (super-admin): daftar pembayaran hasil backfill yang nominal atau tanggalnya tidak bisa
 * dipastikan dari data lama, dengan aksi per baris: Konfirmasi, Ubah tanggal/nominal, dan (khusus baris pelunasan hasil
 * backfill) Bukan pelunasan (harga program naik). Daftar yang kosong adalah tanda backfill tuntas.
 *
 * Controller ini hanya menerjemahkan permintaan web. Seluruh aturan dan penulisan (termasuk log aktivitas dan hitung
 * ulang status pesanan) ada di PembayaranService::konfirmasiRekonsiliasi, ::koreksi, dan ::bukanPelunasan.
 */
class RekonsiliasiPembayaranController extends Controller
{
    use MenanganiPembayaranDitolak;

    private const PER_HALAMAN = 25;

    public function __construct(private readonly PembayaranService $pembayaran) {}

    public function index(Request $request): View|RedirectResponse
    {
        $daftar = PembayaranPesanan::query()
            ->menungguRekonsiliasi()
            // Eager load eksplisit: lazy loading dilarang di luar produksi, dan satu baris satu query pesanan = N+1.
            // harga, diskon, dan harga program ikut dimuat: menjadi bahan penilaian aksi "Bukan pelunasan (harga program naik)"
            ->with(['pesanan:id,order_id,nama,id_program,deleted_at,harga,discount_amount,total_tagihan', 'pesanan.program:id,title,harga'])
            ->orderBy('dibayar_at')
            ->orderBy('id')
            ->paginate(self::PER_HALAMAN);

        // Setelah baris terakhir di halaman terakhir diselesaikan, tautan lama ke halaman itu tidak boleh menampilkan
        // tabel kosong padahal masih ada baris di halaman sebelumnya.
        if ($daftar->isEmpty() && $daftar->total() > 0) {
            return redirect()->route('admin.pembayaran.rekonsiliasi.index', ['page' => $daftar->lastPage()]);
        }

        return view('admin.pembayaran.rekonsiliasi', ['daftar' => $daftar]);
    }

    /** Tanggal dan nominal sudah benar: tandai selesai tanpa mengubah apa pun. */
    public function konfirmasi(KonfirmasiRekonsiliasiRequest $request, PembayaranPesanan $pembayaran): RedirectResponse
    {
        try {
            $this->pembayaran->konfirmasiRekonsiliasi($pembayaran, $request->user());
        } catch (PembayaranDitolak $e) {
            return $this->tanggapiPenolakan($e, route('admin.pembayaran.rekonsiliasi.index'));
        }

        return redirect()->route('admin.pembayaran.rekonsiliasi.index')
            ->with('success', 'Pembayaran '.$this->ringkas($pembayaran).' ('.Rupiah::format($pembayaran->nominal).', '
                .$pembayaran->dibayar_at->translatedFormat('d M Y').') dikonfirmasi: tanggal dan nominal sudah benar.');
    }

    /** Ubah tanggal bayar dan/atau nominal dengan alasan wajib; omzet berpindah ke tanggal yang baru. */
    public function koreksi(KoreksiPembayaranRequest $request, PembayaranPesanan $pembayaran): RedirectResponse
    {
        try {
            $this->pembayaran->koreksi($pembayaran, $request->nominal(), $request->dibayarAt(), $request->alasan(), $request->user());
        } catch (PembayaranDitolak $e) {
            return $this->tanggapiPenolakan($e, route('admin.pembayaran.rekonsiliasi.index'));
        }

        return redirect()->route('admin.pembayaran.rekonsiliasi.index')
            ->with('success', 'Pembayaran '.$this->ringkas($pembayaran).' dikoreksi menjadi '.Rupiah::format($pembayaran->nominal)
                .' pada '.$pembayaran->dibayar_at->translatedFormat('d M Y').'. Perubahan tercatat di Log Aktivitas.');
    }

    /**
     * Baris pelunasan hasil backfill ternyata bukan pelunasan (harga program naik sesudah pesanan lunas): void, tagihan
     * turun ke uang yang diterima, tanpa menambah potongan harga dan tanpa mengubah status.
     */
    public function bukanPelunasan(BukanPelunasanRequest $request, PembayaranPesanan $pembayaran): RedirectResponse
    {
        try {
            $this->pembayaran->bukanPelunasan($pembayaran, $request->alasan(), $request->user());
        } catch (PembayaranDitolak $e) {
            return $this->tanggapiPenolakan($e, route('admin.pembayaran.rekonsiliasi.index'));
        }

        $pembayaran->unsetRelation('pesanan')->load('pesanan:id,order_id,total_tagihan');

        return redirect()->route('admin.pembayaran.rekonsiliasi.index')
            ->with('success', 'Pelunasan '.Rupiah::format($pembayaran->nominal).' pesanan '.($pembayaran->pesanan?->order_id ?? '-')
                .' dibuang karena bukan pelunasan (harga program naik). Tagihan pesanan kini '.Rupiah::format($pembayaran->pesanan?->total_tagihan ?? 0)
                .', potongan harga tidak berubah. Tercatat di Log Aktivitas.');
    }

    /** "Pelunasan pesanan ORD-123" untuk pesan sukses. */
    private function ringkas(PembayaranPesanan $pembayaran): string
    {
        // Relasi dimuat eksplisit karena lazy loading dilarang di luar produksi; withTrashed pada relasinya menjamin
        // pesanan yang sudah dihapus tetap ditemukan.
        $pembayaran->unsetRelation('pesanan')->load('pesanan:id,order_id');

        return $pembayaran->labelJenis().' pesanan '.($pembayaran->pesanan?->order_id ?? '-');
    }
}
