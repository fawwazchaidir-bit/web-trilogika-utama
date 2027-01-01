<?php

use App\Http\Controllers\API\PesertaController;
use App\Http\Middleware\ValidateApiKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/

Route::middleware(['noindex', 'auth:sanctum'])->get('/user', function (Request $request) {
    return $request->user();
});

// Data APL peserta dari aplikasi LSP (kunci APL_API_KEY)
Route::prefix('peserta')->middleware(ValidateApiKey::class.':apl')->group(function () {
    // Menerima data peserta dari LSP saat status pendaftaran menjadi "diterima" atau admin LSP menekan "Kirim ulang"
    Route::post('/from-apl', [PesertaController::class, 'storeFromApl']);
    
    // Cek apakah peserta sudah ada berdasarkan email
    Route::get('/check-email', [PesertaController::class, 'checkByEmail']);
    
    // Cek apakah peserta sudah ada berdasarkan NIK
    Route::get('/check-nik', [PesertaController::class, 'checkByNik']);
});

// LMS Certificate API endpoints
Route::prefix('lms')->middleware(ValidateApiKey::class.':lms')->group(function () {
    // Create certificate from LMS course completion
    Route::post('/certificates', [\App\Http\Controllers\API\LmsCertificateController::class, 'store']);
    
    // Get certificates by email
    Route::get('/certificates/by-email', [\App\Http\Controllers\API\LmsCertificateController::class, 'byEmail']);
});

// Public endpoint - validate certificate by UUID (no auth required)
Route::get('/lms/certificates/validate/{uuid}', [\App\Http\Controllers\API\LmsCertificateController::class, 'validateCertificate'])->middleware('noindex');

// LMS Webhook - receive course updates from LMS (secured by X-LMS-Signature header)
Route::post('/webhooks/lms/course-update', [\App\Http\Controllers\API\LmsWebhookController::class, 'handleCourseUpdate']);

// Midtrans HTTP Notification (webhook). Diverifikasi dengan signature_key,
// lalu status diambil ulang dari API Midtrans. Tanpa CSRF/session.
// Limit default grup api (60/menit) diganti limit khusus supaya notifikasi
// Midtrans tidak tertahan saat trafik ramai.
Route::post('/payments/midtrans/notification', \App\Http\Controllers\Payment\MidtransNotificationController::class)
    ->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class.':api')
    ->middleware('throttle:600,1')
    ->name('midtrans.notification');
