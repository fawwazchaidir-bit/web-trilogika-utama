<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class LmsService
{
    protected $baseUrl;
    protected $apiKey;

    public function __construct()
    {
        // Pastikan URL tidak diakhiri dengan trailing slash
        $this->baseUrl = rtrim((string) config('services.lms.url'), '/');
        // Gunakan API Key untuk autentikasi server-to-server
        $this->apiKey = config('services.lms.api_key');
    }

    /**
     * Helper untuk membuat HTTP request dengan auth headers
     */
    protected function client()
    {
        // Timeout 15 detik: LMS yang lambat tidak boleh membuat klik enroll admin menggantung
        // sampai batas bawaan Laravel (30 detik) atau batas waktu PHP.
        return Http::timeout(15)->withHeaders([
            'X-API-KEY' => $this->apiKey,
            'Accept' => 'application/json',
        ]);
    }

    /**
     * Alamat LMS untuk dibagikan ke pengguna sebagai tempat login: asal (skema, host, port) dari
     * LMS_API_URL, mis. https://lms.example.com/api/v1 menjadi https://lms.example.com.
     * Null bila URL LMS belum diisi atau tidak valid.
     */
    public function loginUrl(): ?string
    {
        $bagian = parse_url($this->baseUrl);

        if (empty($bagian['scheme']) || empty($bagian['host'])) {
            return null;
        }

        return $bagian['scheme'].'://'.$bagian['host'].(isset($bagian['port']) ? ':'.$bagian['port'] : '');
    }

    /**
     * Enroll user to LMS Course
     * 
     * @param array $userData
     * @return array
     */
    public function enrollUser(array $userData)
    {
        try {
            if (empty($this->apiKey)) {
                Log::error('LMS Service: API Key not configured.');
                return ['success' => false, 'message' => 'LMS Configuration Error'];
            }

            // Kirim Request ke LMS
            $response = $this->client()->post($this->baseUrl . '/enroll', [
                'name' => $userData['name'],
                'email' => $userData['email'],
                'course_id' => $userData['lms_course_id'],
                'payment_ref' => $userData['payment_ref'] ?? null,
            ]);

            if ($response->successful()) {
                Log::info('LMS Enrollment Success: ' . $userData['email']);
                return [
                    'success' => true, 
                    'data' => $response->json()
                ];
            }

            Log::error('LMS Enrollment Failed', ['status' => $response->status(), 'body' => $response->body()]);
            return [
                'success' => false,
                'message' => 'LMS menolak permintaan enroll. Silakan coba lagi atau hubungi developer.'
            ];

        } catch (\Exception $e) {
            Log::error('LMS Service Exception: ' . $e->getMessage());
            return [
                'success' => false, 
                'message' => 'Tidak dapat terhubung ke LMS. Silakan coba lagi nanti.'
            ];
        }
    }

    /**
     * Reset user password via LMS API
     * 
     * @param string $email
     * @return array
     */
    public function resetPassword(string $email)
    {
        try {
            if (empty($this->apiKey)) {
                Log::error('LMS Service: API Key not configured.');
                return ['success' => false, 'message' => 'LMS Configuration Error'];
            }

            $response = $this->client()->post($this->baseUrl . '/reset-password', [
                'email' => $email,
            ]);

            if ($response->successful()) {
                Log::info('LMS Reset Password Success: ' . $email);
                return [
                    'success' => true, 
                    'data' => $response->json()
                ];
            }

            Log::error('LMS Reset Password Failed', ['status' => $response->status(), 'body' => $response->body()]);
            return [
                'success' => false,
                'message' => 'LMS menolak permintaan reset password. Silakan coba lagi atau hubungi developer.'
            ];

        } catch (\Exception $e) {
            Log::error('LMS Service Exception: ' . $e->getMessage());
            return [
                'success' => false, 
                'message' => 'Tidak dapat terhubung ke LMS. Silakan coba lagi nanti.'
            ];
        }
    }

    /**
     * Get list of courses from LMS
     */
    public function getCourses()
    {
        try {
            $response = $this->client()->get($this->baseUrl . '/courses');
            
            if ($response->successful()) {
                return $response->json();
            }
            
            return [];
        } catch (\Exception $e) {
            Log::error('LMS Service getCourses Exception: ' . $e->getMessage());
            return [];
        }
    }
}
