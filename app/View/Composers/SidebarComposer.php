<?php

namespace App\View\Composers;

use App\Models\FmsOutbox;
use App\Models\PembayaranPesanan;
use App\Services\Fms\FmsKonfigurasi;
use App\Support\FiturModul;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Throwable;

/**
 * Menentukan grup menu sidebar admin mana yang terbuka/aktif berdasarkan URL.
 *
 * Status aktif murni pencocokan path /admin/...; disediakan sebagai $sidebarActive ke layouts.admin.sidebar.
 *
 * Pembacaan database: angka badge menu Pembayaran > Perlu Rekonsiliasi ($jumlahPerluRekonsiliasi), hanya untuk
 * super-admin; menu dan angka badge Pembayaran > Sinkron FMS ($fmsTampil, $jumlahFmsPerluTindakan), untuk admin dan
 * super-admin dan hanya bila integrasi FMS menyala; dan status aktif modul bertombol ON/OFF ($fiturAktif, ber-cache).
 * Dihitung di sini, bukan di Blade, supaya view sidebar tetap bebas query.
 */
class SidebarComposer
{
    /**
     * Pola URL per grup menu. Perbedaan 'pages' (admin vs super-admin) dipertahankan
     * apa adanya dari sidebar sebelumnya: menu Testimonial hanya ada di sidebar admin.
     */
    public const GROUPS = [
        'pendaftaran' => ['admin/pesan-program*', 'admin/pesan-webinar*'],
        'pages' => ['admin/card*', 'admin/program*', 'admin/categories*', 'admin/article*', 'admin/portofolio*', 'admin/partner*', 'admin/testimonial*'],
        'pagesSuperadmin' => ['admin/card*', 'admin/program*', 'admin/categories*', 'admin/article*', 'admin/portofolio*', 'admin/partner*'],
        'fb' => ['admin/fbAds*', 'admin/fbMessage*'],
        'promoReferral' => ['admin/promo-code*', 'admin/referral-code*', 'admin/cashback-report*'],
        'sertifikasi' => ['admin/peserta*', 'admin/esertif*', 'admin/sertifikat-kompetensi*', 'admin/surat*'],
        'setting' => ['admin/schema*', 'admin/user*', 'admin/data-sertifikasi*', 'admin/activity-log*', 'admin/modul*'],
        'pembayaran' => ['admin/pembayaran*'],
    ];

    public function __construct(private Request $request) {}

    public function compose(View $view): void
    {
        [$fmsTampil, $jumlahFms] = $this->fms();

        $view->with('sidebarActive', $this->activeGroups())
            ->with('jumlahPerluRekonsiliasi', $this->jumlahPerluRekonsiliasi())
            ->with('fmsTampil', $fmsTampil)
            ->with('jumlahFmsPerluTindakan', $jumlahFms)
            ->with('fiturAktif', $this->fiturAktif());
    }

    /**
     * Menu "Sinkron FMS" dan angka badge-nya: [tampil, jumlah baris yang menunggu tindakan admin]. Hanya untuk admin dan
     * super-admin, dan hanya bila sakelar FMS_ENABLED menyala (bawaan mati: tanpa menu, tanpa query). Sama dengan badge
     * rekonsiliasi, kegagalan membaca (mis. tabel belum ada pada jendela antara kode baru terpasang dan `migrate`) tidak boleh
     * merusak SETIAP halaman admin hanya karena sebuah angka badge: menu disembunyikan dan angkanya 0.
     *
     * @return array{0: bool, 1: int}
     */
    private function fms(): array
    {
        if (! $this->request->user()?->hasAnyRole(['admin', 'super-admin']) || ! (new FmsKonfigurasi)->diaktifkan()) {
            return [false, 0];
        }

        try {
            return [true, FmsOutbox::query()->perluTindakan()->count()];
        } catch (Throwable) {
            return [false, 0];
        }
    }

    /**
     * Status aktif tiap modul bertombol ON/OFF (FiturModul), kunci = nama modul, mis. $fiturAktif['surat']. Satu
     * pembacaan ber-cache per modul (FiturModul::aktif): dua halaman admin berurutan tidak menyentuh tabel settings
     * lagi. Sidebar hanya membaca nilai ini, tidak memanggil FiturModul sendiri. Gagal membaca dianggap aktif (bawaan):
     * menu tetap tampil, sedangkan penolakan yang sebenarnya dilakukan middleware fitur:{modul}.
     *
     * @return array<string, bool>
     */
    private function fiturAktif(): array
    {
        $hasil = [];

        foreach (array_keys(FiturModul::DAFTAR) as $modul) {
            try {
                $hasil[$modul] = FiturModul::aktif($modul);
            } catch (Throwable) {
                $hasil[$modul] = true;
            }
        }

        return $hasil;
    }

    /**
     * Jumlah pembayaran yang menunggu rekonsiliasi (definisi yang sama dengan halaman rekonsiliasi), 0 untuk selain
     * super-admin. Kegagalan membaca (mis. tabel belum ada pada jendela antara kode baru terpasang dan `migrate`) tidak
     * boleh merusak SETIAP halaman admin hanya karena sebuah angka badge, jadi dianggap 0.
     */
    private function jumlahPerluRekonsiliasi(): int
    {
        if (! $this->request->user()?->hasRole('super-admin')) {
            return 0;
        }

        try {
            return PembayaranPesanan::query()->menungguRekonsiliasi()->count();
        } catch (Throwable) {
            return 0;
        }
    }

    /**
     * @return array<string, bool>
     */
    public function activeGroups(): array
    {
        return array_map(fn (array $patterns) => $this->request->is(...$patterns), self::GROUPS);
    }
}
