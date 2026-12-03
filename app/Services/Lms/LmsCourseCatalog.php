<?php

namespace App\Services\Lms;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Daftar kursus di LMS untuk pilihan "Link ke LMS Course" pada form program admin.
 *
 * Hanya-baca dan tidak boleh menghalangi admin: konfigurasi kosong, respons
 * gagal, atau jaringan bermasalah semuanya menghasilkan daftar kosong (form
 * tetap tampil, pilihan LMS menunjukkan "tidak dapat mengambil data"). Tidak
 * ada cache; setiap pembukaan form memanggil LMS dengan timeout 5 detik.
 */
class LmsCourseCatalog
{
    /**
     * @return array<int, array<string, mixed>> kursus dari LMS (minimal id dan title), atau [] bila tak tersedia
     */
    public function courses(): array
    {
        try {
            $lmsApiUrl = rtrim((string) config('services.lms.url'), '/');
            $apiKey = (string) config('services.lms.api_key');

            if ($lmsApiUrl === '' || $apiKey === '') {
                return [];
            }

            $response = Http::timeout(5)
                ->withHeaders([
                    'X-API-KEY' => $apiKey,
                ])
                ->get($lmsApiUrl.'/courses');

            if ($response->successful()) {
                return $response->json('data') ?? $response->json() ?? [];
            }
        } catch (\Exception $e) {
            Log::warning('Failed to fetch LMS courses: '.$e->getMessage());
        }

        return [];
    }
}
