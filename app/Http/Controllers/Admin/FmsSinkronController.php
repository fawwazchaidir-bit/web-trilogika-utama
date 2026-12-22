<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Fms\BangunUlangFmsRequest;
use App\Http\Requests\Fms\FmsAksiRequest;
use App\Http\Requests\Fms\KirimUlangEmailFmsRequest;
use App\Http\Requests\Fms\KirimUlangFmsRequest;
use App\Http\Requests\Fms\PerbaikiEmailPesertaRequest;
use App\Http\Requests\Fms\TandaiSelesaiFmsRequest;
use App\Models\FmsOutbox;
use App\Services\Fms\FmsKonfigurasi;
use App\Services\Fms\FmsPenanganan;
use App\Services\Fms\FmsPenangananDitolak;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Halaman "Sinkron FMS: perlu tindakan" (menu Pembayaran, admin dan super-admin) dan tombol-tombolnya. Controller tipis:
 * seluruh aturan, wewenang, penulisan, dan Activity Log ada di FmsPenanganan; Form Request mengurus bentuk isian dan
 * otorisasi lapis pertama. Tombol yang sama juga ada di panel FMS pada detail pesanan; `kembali` menentukan ke mana admin
 * dikembalikan.
 *
 * Halaman daftar mengikuti pola halaman Rekonsiliasi: satu kartu per baris, dengan tombol aksi. Hanya baris yang butuh
 * tindakan manusia (FmsOutbox::scopePerluTindakan); yang masih mencoba otomatis tidak ditampilkan di sini.
 */
class FmsSinkronController extends Controller
{
    private const PER_HALAMAN = 25;

    public function __construct(private readonly FmsPenanganan $penanganan) {}

    public function index(Request $request): View|RedirectResponse
    {
        $daftar = FmsOutbox::query()
            ->perluTindakan()
            // Eager load eksplisit (lazy loading dilarang di non-produksi, dan satu baris satu query = N+1). Payload TIDAK
            // dimuat ke tampilan: kolom dipilih tanpa payload.
            ->select([
                'id', 'pesan_program_id', 'order_uuid', 'status_sinkron', 'alasan', 'pesan_terakhir', 'status_email', 'email_pesan_terakhir',
                'email_sent_at', 'email_percobaan', 'percobaan', 'fms_request_id', 'fms_invoice_number', 'updated_at', 'created_at',
            ])
            ->selectRaw('(payload is not null) as ada_payload')
            ->with(['pesanan:id,uuid,nama,id_program,deleted_at', 'pesanan.program:id,title'])
            ->orderBy('updated_at')
            ->orderBy('id')
            ->paginate(self::PER_HALAMAN);

        // Setelah baris terakhir di halaman terakhir diselesaikan, tautan lama ke halaman itu tidak boleh menampilkan tabel kosong.
        if ($daftar->isEmpty() && $daftar->total() > 0) {
            return redirect()->route('admin.fms.index', ['page' => $daftar->lastPage()]);
        }

        return view('admin.fms.index', [
            'daftar' => $daftar,
            'pengguna' => $request->user(),
            'sakelarMenyala' => (new FmsKonfigurasi)->diaktifkan(),
        ]);
    }

    public function kirimUlang(KirimUlangFmsRequest $request, FmsOutbox $fmsOutbox): RedirectResponse
    {
        return $this->jalankan($request, fn () => $this->penanganan->kirimUlang($fmsOutbox, $request->user()),
            'Dijadwalkan kirim ulang ke FMS dengan kunci baru. Pengiriman berjalan dalam satu menit; muat ulang halaman untuk melihat hasilnya.');
    }

    public function bangunUlang(BangunUlangFmsRequest $request, FmsOutbox $fmsOutbox): RedirectResponse
    {
        return $this->jalankan($request, fn () => $this->penanganan->bangunUlangDanKirim($fmsOutbox, $request->user()),
            'Data dibangun ulang dari data pesanan terkini dan dijadwalkan kirim ke FMS dengan kunci baru. Pengiriman berjalan dalam satu menit.');
    }

    public function emailUlang(KirimUlangEmailFmsRequest $request, FmsOutbox $fmsOutbox): RedirectResponse
    {
        return $this->jalankan($request, fn () => $this->penanganan->kirimUlangEmail($fmsOutbox, $request->user(), $request->dikonfirmasi()),
            'Email invoice dijadwalkan kirim ulang. Pengiriman berjalan dalam satu menit.');
    }

    public function selesai(TandaiSelesaiFmsRequest $request, FmsOutbox $fmsOutbox): RedirectResponse
    {
        return $this->jalankan($request, fn () => $this->penanganan->tandaiSelesai($fmsOutbox, $request->user(), $request->alasan()),
            'Ditandai ditangani manual. Pengiriman otomatis untuk baris ini dihentikan; tindakan tercatat di Log Aktivitas.');
    }

    public function perbaikiEmail(PerbaikiEmailPesertaRequest $request, FmsOutbox $fmsOutbox): RedirectResponse
    {
        return $this->jalankan($request, function () use ($request, $fmsOutbox): ?string {
            $this->penanganan->perbaikiEmail($fmsOutbox, $request->user(), $request->email());

            return FmsPenanganan::langkahSetelahPerbaikiEmail(FmsOutbox::query()->findOrFail($fmsOutbox->getKey()));
        }, 'Email peserta diperbaiki dan tercatat di Log Aktivitas (akun alumni atau LMS yang sudah dibuat tidak ikut berubah).');
    }

    /**
     * Jalankan satu tindakan lalu kembalikan admin ke tujuannya. Penolakan bisnis tanpa wewenang (403) atau tidak ditemukan
     * (404) menjadi halaman error; selebihnya kembali ke form dengan isian lama dan pesan di kolom terkait. Bila tindakan
     * mengembalikan teks, teks itu ditambahkan ke pesan sukses (mis. langkah berikutnya).
     *
     * @param  Closure(): mixed  $tindakan
     */
    private function jalankan(FmsAksiRequest $request, Closure $tindakan, string $pesanSukses): RedirectResponse
    {
        try {
            $tambahan = $tindakan();
        } catch (FmsPenangananDitolak $e) {
            if (in_array($e->httpStatus, [403, 404], true)) {
                abort($e->httpStatus, $e->getMessage());
            }

            return redirect($request->tujuan())->withInput()->withErrors([$e->kolom => $e->getMessage()]);
        }

        return redirect($request->tujuan())->with('success', is_string($tambahan) && $tambahan !== '' ? $pesanSukses.' '.$tambahan : $pesanSukses);
    }
}
