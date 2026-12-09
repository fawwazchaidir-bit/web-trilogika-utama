<?php

namespace App\View\Composers;

use App\Models\PembayaranPesanan;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Throwable;

/**
 * Menentukan grup menu sidebar admin mana yang terbuka/aktif berdasarkan URL.
 *
 * Status aktif murni pencocokan path /admin/...; disediakan sebagai $sidebarActive ke layouts.admin.sidebar.
 *
 * Satu-satunya pembacaan database: angka badge menu Pembayaran > Perlu Rekonsiliasi ($jumlahPerluRekonsiliasi),
 * hanya untuk super-admin. Dihitung di sini, bukan di Blade, supaya view sidebar tetap bebas query.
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
        'setting' => ['admin/schema*', 'admin/user*', 'admin/data-sertifikasi*', 'admin/activity-log*'],
        'pembayaran' => ['admin/pembayaran*'],
    ];

    public function __construct(private Request $request) {}

    public function compose(View $view): void
    {
        $view->with('sidebarActive', $this->activeGroups())
            ->with('jumlahPerluRekonsiliasi', $this->jumlahPerluRekonsiliasi());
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
