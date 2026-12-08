<?php

use App\Models\PesanProgram;
use App\Models\User;
use App\Providers\RouteServiceProvider;
use App\Services\Payment\MidtransPaymentService;
use Carbon\Carbon;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mockery\MockInterface;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;

/**
 * Jalur tulis ke activity_log yang bisa dipicu pihak tanpa login: pendaftaran publik, login Google, webhook, API.
 * Pembatas login ada di LoginThrottleTest dan ActivityLogBanjirTest.
 */
beforeEach(function () {
    foreach (['super-admin', 'admin', 'alumni', 'guest'] as $role) {
        Role::findOrCreate($role);
    }

    $this->travelTo(Carbon::parse('2026-12-07 10:10:00', config('app.timezone')));

    $this->superAdmin = User::factory()->create(['email' => 'super@example.test']);
    $this->superAdmin->assignRole('super-admin');

    Activity::query()->delete();
});

// ---- pendaftaran publik dan login Google ------------------------------------------------------------------

test('pendaftaran publik membuat user tanpa menulis baris log', function () {
    $this->post('/register', [
        'name' => 'Pendaftar Baru', 'email' => 'baru@example.test',
        'password' => 'SandiKuat-2026!x', 'password_confirmation' => 'SandiKuat-2026!x',
    ])->assertRedirect();

    expect(User::where('email', 'baru@example.test')->exists())->toBeTrue()
        ->and(Activity::count())->toBe(0);
});

test('POST register dibatasi per IP seperti form publik lain', function () {
    foreach (range(1, RouteServiceProvider::PUBLIC_FORM_PER_MINUTE) as $i) {
        $this->post('/register', [])->assertStatus(302);
    }

    $this->post('/register', [])->assertStatus(429)->assertSee('Terlalu banyak permintaan');
});

// ---- admin dan webhook ------------------------------------------------------------------------------------

test('admin yang menambah user tetap tercatat satu kali lewat aksi eksplisit', function () {
    $this->actingAs($this->superAdmin)->post(route('admin.user.store'), [
        'name' => 'User Tambahan', 'email' => 'tambahan@example.test',
        'password' => 'SandiKuat-2026!x', 'password_confirmation' => 'SandiKuat-2026!x', 'role' => 'guest',
    ])->assertRedirect();

    expect(Activity::where('event', 'user_dibuat')->count())->toBe(1)
        ->and(Activity::where('subject_type', User::class)->where('event', 'created')->count())->toBe(0);
});

test('login Google yang membuat user baru tidak menulis baris log', function () {
    $google = (new SocialiteUser)->setRaw(['verified_email' => true])->map([
        'id' => 'google-123', 'name' => 'Pengguna Google', 'email' => 'google@example.test',
    ]);
    $google->user = ['verified_email' => true];

    $user = app(\App\Http\Controllers\Auth\SocialiteController::class)->findOrCreateUser('google', $google);

    expect($user)->not->toBeNull()
        ->and(User::where('email', 'google@example.test')->exists())->toBeTrue()
        ->and(Activity::count())->toBe(0);
});

test('webhook dan API server-to-server yang ditolak tidak menulis baris log', function () {
    $this->postJson('/api/payments/midtrans/notification', [
        'order_id' => 'X-1', 'status_code' => '200', 'gross_amount' => '1000.00', 'signature_key' => 'palsu',
    ])->assertForbidden();

    $this->postJson('/api/webhooks/lms/course-update', ['event' => 'course.created', 'course' => ['id' => 1, 'title' => 'T', 'status' => 'published']])
        ->assertUnauthorized();

    $this->postJson('/api/lms/certificates', ['email' => 'a@example.test'])->assertUnauthorized();

    expect(Activity::count())->toBe(0);
});

test('webhook Midtrans yang sah tetap mencatat perubahan status pembayaran', function () {
    $serverKey = 'SB-Mid-server-TEST';
    config(['midtrans.server_key' => $serverKey]);

    $order = new PesanProgram([
        'id_program' => 1, 'nama' => 'Peserta Uji', 'email' => 'peserta@example.test', 'no_hp' => '081234567890',
        'tempat_lahir' => 'Yogyakarta', 'tgl_lahir' => '1995-01-01', 'jenis_kelamin' => 'L',
        'alamat_ktp' => 'Jl. Uji', 'alamat_domisili' => 'Jl. Uji', 'pendidikan' => 'S1',
    ]);
    $order->forceFill(['harga' => 1000000, 'admin_fee' => 4440])->save();
    $order->forceFill(['status' => 'process_full', 'order_id' => $order->uuid])->save();
    Activity::query()->delete();

    $transaksi = [
        'order_id' => $order->uuid, 'transaction_status' => 'settlement', 'fraud_status' => 'accept',
        'status_code' => '200', 'gross_amount' => '1004440.00', 'settlement_time' => '2026-12-07 10:00:00',
    ];
    $this->partialMock(MidtransPaymentService::class, function (MockInterface $mock) use ($transaksi) {
        $mock->shouldReceive('fetchStatus')->andReturn((object) $transaksi);
    });

    $this->postJson('/api/payments/midtrans/notification', $transaksi + [
        'signature_key' => hash('sha512', $transaksi['order_id'].$transaksi['status_code'].$transaksi['gross_amount'].$serverKey),
    ])->assertOk();

    $log = Activity::where('subject_type', PesanProgram::class)->where('subject_id', $order->id)->firstOrFail();
    expect($order->fresh()->status)->toBe('paid_full')
        ->and($log->properties['attributes']['status'])->toBe('paid_full')
        ->and($log->causer_id)->toBeNull();
});
