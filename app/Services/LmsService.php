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
        $this->baseUrl = rtrim(env('LMS_API_URL', 'http://127.0.0.1:8000/api/v1'), '/');
        // Gunakan API Key untuk autentikasi server-to-server
        $this->apiKey = env('LMS_API_KEY');
    }

    /**
     * Helper untuk membuat HTTP request dengan auth headers
     */
    protected function client()
    {
        return Http::withHeaders([
            'X-API-KEY' => $this->apiKey,
            'Accept' => 'application/json',
        ]);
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

            Log::error('LMS Enrollment Failed: ' . $response->body());
            return [
                'success' => false, 
                'message' => 'Failed to enroll to LMS: ' . $response->status() . ' - Detail: ' . $response->body()
            ];

        } catch (\Exception $e) {
            Log::error('LMS Service Exception: ' . $e->getMessage());
            return [
                'success' => false, 
                'message' => 'Connection Error: ' . $e->getMessage()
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

            Log::error('LMS Reset Password Failed: ' . $response->body());
            return [
                'success' => false, 
                'message' => 'Failed to reset password: ' . $response->status() . ' - ' . $response->body()
            ];

        } catch (\Exception $e) {
            Log::error('LMS Service Exception: ' . $e->getMessage());
            return [
                'success' => false, 
                'message' => 'Connection Error: ' . $e->getMessage()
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
