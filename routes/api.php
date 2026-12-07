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

// Protected API endpoints for receiving data from APL (revive-apl branch)
Route::prefix('peserta')->middleware(ValidateApiKey::class)->group(function () {
    // Receive peserta data from APL when status changes to "diterima"
    Route::post('/from-apl', [PesertaController::class, 'storeFromApl']);
    
    // Check if peserta exists by email
    Route::get('/check-email', [PesertaController::class, 'checkByEmail']);
    
    // Check if peserta exists by NIK
    Route::get('/check-nik', [PesertaController::class, 'checkByNik']);
});

// LMS Certificate API endpoints
Route::prefix('lms')->middleware(ValidateApiKey::class)->group(function () {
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
