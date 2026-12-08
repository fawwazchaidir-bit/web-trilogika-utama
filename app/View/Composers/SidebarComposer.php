<?php

namespace App\View\Composers;

use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Menentukan grup menu sidebar admin mana yang terbuka/aktif berdasarkan URL.
 *
 * Sidebar tidak membaca database; ini murni pencocokan path /admin/...
 * Disediakan sebagai $sidebarActive ke layouts.admin.sidebar.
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
    ];

    public function __construct(private Request $request) {}

    public function compose(View $view): void
    {
        $view->with('sidebarActive', $this->activeGroups());
    }

    /**
     * @return array<string, bool>
     */
    public function activeGroups(): array
    {
        return array_map(fn (array $patterns) => $this->request->is(...$patterns), self::GROUPS);
    }
}
