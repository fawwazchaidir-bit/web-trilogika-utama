<?php

use App\Models\Program;
use App\Models\Setting;
use App\Models\User;
use App\Support\AuditLog;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;

/**
 * Log aktivitas: otentikasi, perubahan data, aksi sensitif, masking rahasia, halaman super-admin, retensi.
 */
beforeEach(function () {
    foreach (['super-admin', 'admin', 'alumni', 'guest'] as $role) {
        Role::findOrCreate($role);
    }

    $this->superAdmin = User::factory()->create(['name' => 'Super Satu', 'email' => 'super@example.test']);
    $this->superAdmin->assignRole('super-admin');
    $this->admin = User::factory()->create(['name' => 'Admin Biasa', 'email' => 'admin@example.test']);
    $this->admin->assignRole('admin');
    $this->alumni = User::factory()->create(['name' => 'Alumni Satu', 'email' => 'alumni@example.test']);
    $this->alumni->assignRole('alumni');

    // Buang log yang lahir dari pembuatan data uji di atas.
    Activity::query()->delete();
});

function dtRequest($test, array $extra = [])
{
    $param = array_merge([
        'draw' => 1, 'start' => 0, 'length' => 50,
        'search' => ['value' => '', 'regex' => 'false'],
        'order' => [['column' => 0, 'dir' => 'desc']],
        'columns' => [
            ['data' => 'created_at', 'name' => 'created_at', 'searchable' => 'true', 'orderable' => 'true'],
            ['data' => 'pelaku', 'searchable' => 'false', 'orderable' => 'false'],
            ['data' => 'jenis', 'name' => 'log_name', 'searchable' => 'true', 'orderable' => 'true'],
            ['data' => 'event', 'name' => 'event', 'searchable' => 'true', 'orderable' => 'true'],
            ['data' => 'objek', 'searchable' => 'false', 'orderable' => 'false'],
            ['data' => 'ip_address', 'name' => 'ip_address', 'searchable' => 'true', 'orderable' => 'true'],
            ['data' => 'detail', 'searchable' => 'false', 'orderable' => 'false'],
        ],
    ], $extra);

    return $test->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'])
        ->get(route('admin.activity-log.index').'?'.http_build_query($param));
}

// ---- otentikasi ---------------------------------------------------------------------------------------

test('login dan logout admin tercatat dengan pelaku, IP, dan user agent', function () {
    $this->withHeaders(['User-Agent' => 'UjiBrowser/1.0'])
        ->post('/login', ['email' => $this->admin->email, 'password' => 'password']);
    $this->post('/logout');

    $login = Activity::where('log_name', 'auth')->where('event', 'login')->firstOrFail();
    expect($login->causer_id)->toBe($this->admin->id)
        ->and($login->ip_address)->not->toBeNull()
        ->and($login->user_agent)->toBe('UjiBrowser/1.0');
    expect(Activity::where('log_name', 'auth')->where('event', 'logout')->where('causer_id', $this->admin->id)->exists())->toBeTrue();
});

test('login alumni tidak dicatat', function () {
    $this->post('/login', ['email' => $this->alumni->email, 'password' => 'password']);
    $this->assertAuthenticatedAs($this->alumni);
    $this->post('/logout');

    expect(Activity::whereIn('event', ['login', 'logout'])->count())->toBe(0);
});

test('login gagal dicatat untuk email apa pun tanpa menyimpan password', function () {
    $this->post('/login', ['email' => $this->admin->email, 'password' => 'RAHASIA-SALAH-123']);
    $this->post('/login', ['email' => 'tidak-ada@example.test', 'password' => 'RAHASIA-SALAH-456']);

    $rows = Activity::where('event', 'login_gagal')->get();
    expect($rows)->toHaveCount(2)
        ->and($rows->pluck('properties.email')->all())->toContain($this->admin->email, 'tidak-ada@example.test');

    $semua = DB::table('activity_log')->get()->map(fn ($r) => json_encode($r))->implode('');
    expect($semua)->not->toContain('RAHASIA-SALAH');
});

test('akun admin yang terkunci karena terlalu banyak percobaan tercatat', function () {
    foreach (range(1, 6) as $i) {
        $this->post('/login', ['email' => $this->admin->email, 'password' => 'salah-'.$i]);
    }

    expect(Activity::where('event', 'login_terkunci')->where('causer_id', $this->admin->id)->exists())->toBeTrue();
});

// ---- perubahan data -----------------------------------------------------------------------------------

test('perubahan harga program tercatat dengan nilai lama dan baru', function () {
    $program = Program::create(['title' => 'Program Uji', 'content' => 'c', 'status' => 'active', 'slug' => 'program-uji', 'link' => 'program-uji', 'harga' => 1000000]);
    Activity::query()->delete();

    $this->actingAs($this->admin);
    $program->update(['harga' => 1500000]);

    $log = Activity::where('log_name', 'data')->where('event', 'updated')->firstOrFail();
    expect($log->subject_id)->toBe($program->id)
        ->and($log->causer_id)->toBe($this->admin->id)
        ->and((int) $log->properties['old']['harga'])->toBe(1000000)
        ->and((int) $log->properties['attributes']['harga'])->toBe(1500000)
        ->and($log->ip_address)->not->toBeNull();
});

test('form edit user tidak bisa lagi mengganti password dan tidak ada password di log', function () {
    $hashLama = $this->alumni->password;

    $this->actingAs($this->superAdmin)->put(route('admin.user.update', $this->alumni->id), [
        'name' => 'Alumni Baru', 'email' => $this->alumni->email,
        'password' => 'PasswordBaruRahasia9', 'password_confirmation' => 'PasswordBaruRahasia9',
    ])->assertRedirect();

    $semuaProperties = DB::table('activity_log')->pluck('properties')->implode(' ');

    expect($this->alumni->fresh()->password)->toBe($hashLama)
        ->and($semuaProperties)->not->toContain('password')
        ->and($semuaProperties)->not->toContain('PasswordBaruRahasia9')
        ->and($semuaProperties)->not->toContain($hashLama)
        ->and(Activity::where('event', 'updated')->where('subject_id', $this->alumni->id)->exists())->toBeTrue();
});

test('setting berkunci rahasia tidak menyimpan nilainya di log', function () {
    $this->actingAs($this->superAdmin);

    Setting::setValue('midtrans_server_key', 'SB-Mid-server-SANGAT-RAHASIA');
    Setting::setValue('sertifikat_pejabat_nama', 'Nama Pejabat');
    Setting::setValue('midtrans_server_key', 'SB-Mid-server-KEDUA');

    $properties = DB::table('activity_log')->where('subject_type', Setting::class)->pluck('properties')->implode(' ');

    expect($properties)->not->toContain('SANGAT-RAHASIA')
        ->and($properties)->not->toContain('SB-Mid-server-KEDUA')
        ->and($properties)->toContain('Nama Pejabat')              // setting biasa tetap tercatat
        ->and($properties)->toContain(AuditLog::HIDDEN);
});

test('pendaftaran baru tidak membanjiri log, tetapi perubahan statusnya tercatat', function () {
    $program = Program::create(['title' => 'P', 'content' => 'c', 'status' => 'active', 'slug' => 'p-1', 'link' => 'p-1', 'harga' => 100000]);
    $order = \App\Models\PesanProgram::create([
        'nama' => 'Peserta', 'email' => 'p@example.test', 'no_hp' => '0812', 'tempat_lahir' => 'Y', 'tgl_lahir' => '1995-01-01',
        'jenis_kelamin' => 'L', 'profesi' => 'g', 'instansi' => 'i', 'alamat_ktp' => 'a', 'alamat_domisili' => 'a',
        'pendidikan' => 'S1', 'nama_sekolah' => 'U', 'id_program' => $program->id, 'payment_method' => 'bank_transfer',
    ]);
    expect(Activity::where('subject_type', \App\Models\PesanProgram::class)->count())->toBe(0);

    $order->forceFill(['status' => 'paid_full'])->save();

    $log = Activity::where('subject_type', \App\Models\PesanProgram::class)->firstOrFail();
    expect($log->properties['attributes']['status'])->toBe('paid_full')->and($log->causer_id)->toBeNull();
});

// ---- AuditLog -----------------------------------------------------------------------------------------

test('AuditLog membuang kunci sensitif di seluruh kedalaman, tanpa membedakan huruf besar kecil', function () {
    $bersih = AuditLog::sanitize([
        'email' => 'a@b.c', 'password' => 'x', 'Password_Confirmation' => 'x', 'remember_token' => 't', 'token' => 't',
        'api_key' => 'k', 'server_key' => 'k', 'client_key' => 'k', 'midtrans_secret' => 's', 'lms_API-KEY' => 'k',
        'bersarang' => ['aman' => 1, 'access_token' => 't', 'dalam' => ['PASSWORD' => 'x', 'ok' => true]],
    ]);

    expect($bersih)->toBe(['email' => 'a@b.c', 'bersarang' => ['aman' => 1, 'dalam' => ['ok' => true]]]);
});

test('AuditLog::record mengisi pelaku, objek, properti, IP, dan user agent', function () {
    $this->actingAs($this->admin);

    $activity = AuditLog::record('uji_aksi', $this->alumni, ['catatan' => 'ok', 'password' => 'x']);

    expect($activity->log_name)->toBe('admin')
        ->and($activity->event)->toBe('uji_aksi')
        ->and($activity->causer_id)->toBe($this->admin->id)
        ->and($activity->subject_id)->toBe($this->alumni->id)
        ->and($activity->properties->all())->toBe(['catatan' => 'ok'])
        ->and($activity->ip_address)->not->toBeNull();
});

// ---- aksi sensitif ------------------------------------------------------------------------------------

test('ubah role tercatat dengan role lama dan baru, hapus user tercatat', function () {
    $this->actingAs($this->superAdmin)
        ->patchJson(route('admin.user.update-role', $this->alumni->id), ['role' => 'guest'])->assertOk();

    $log = Activity::where('event', 'role_diubah')->firstOrFail();
    expect($log->properties->all())->toBe(['role_lama' => 'alumni', 'role_baru' => 'guest'])
        ->and($log->causer_id)->toBe($this->superAdmin->id);

    $this->delete(route('admin.user.destroy', $this->alumni->id))->assertRedirect();
    expect(Activity::where('event', 'user_dihapus')->where('subject_id', $this->alumni->id)->exists())->toBeTrue();
});

test('reset password alumni tercatat sebagai link terkirim, tanpa password atau token', function () {
    \Illuminate\Support\Facades\Notification::fake();
    $this->actingAs($this->superAdmin);

    $response = $this->postJson(route('admin.alumni.reset-password', $this->alumni->id))->assertOk();

    expect($response->json())->not->toHaveKey('password');

    $log = Activity::where('event', 'reset_password_dikirim')->where('subject_id', $this->alumni->id)->firstOrFail();
    $semua = DB::table('activity_log')->get()->map(fn ($r) => json_encode($r))->implode('');

    expect($log->causer_id)->toBe($this->superAdmin->id)
        ->and($semua)->not->toContain('token')
        ->and($semua)->not->toContain('/reset-password/');
});

// ---- halaman log --------------------------------------------------------------------------------------

test('halaman log aktivitas: super-admin 200, admin 403, tamu diarahkan ke login', function () {
    $this->get(route('admin.activity-log.index'))->assertRedirect(route('login'));

    $this->actingAs($this->admin)->get(route('admin.activity-log.index'))->assertForbidden();
    dtRequest($this->actingAs($this->admin))->assertForbidden();

    $this->flushHeaders()->actingAs($this->superAdmin)->get(route('admin.activity-log.index'))->assertOk()->assertSee('Log Aktivitas');
});

test('menu Log Aktivitas hanya tampil untuk super-admin', function () {
    $this->actingAs($this->superAdmin)->get(route('admin.user.index'))->assertSee(route('admin.activity-log.index'));
    $this->actingAs($this->admin)->get(route('admin.user.index'))->assertDontSee(route('admin.activity-log.index'));
});

test('data log menampilkan pelaku, objek, dan detail, serta aman dari XSS', function () {
    $jahat = User::factory()->create(['name' => '<script>alert(1)</script>', 'email' => 'xss@example.test']);
    $jahat->assignRole('admin');
    Activity::query()->delete();

    $this->actingAs($jahat);
    AuditLog::record('role_diubah', $this->alumni, ['role_lama' => 'alumni', 'role_baru' => 'guest']);

    $res = dtRequest($this->actingAs($this->superAdmin))->assertOk()->json();

    expect($res['recordsTotal'])->toBe(1)
        ->and($res['data'][0]['event'])->toBe('role_diubah')
        ->and($res['data'][0]['pelaku'])->not->toContain('<script>')
        ->and($res['data'][0]['pelaku'])->toContain('&lt;script&gt;')
        ->and($res['data'][0]['objek'])->toContain('User #'.$this->alumni->id)
        ->and(json_decode($res['data'][0]['detail'], true)['properties'])->toBe(['role_lama' => 'alumni', 'role_baru' => 'guest']);
});

test('filter log: jenis, event, pelaku, dan rentang tanggal', function () {
    $this->actingAs($this->admin);
    AuditLog::record('export_data');
    AuditLog::record('role_diubah', $this->alumni, [], 'admin');
    $this->actingAs($this->alumni);
    AuditLog::record('login', null, [], 'auth');

    $this->actingAs($this->superAdmin);
    expect(dtRequest($this)->json('recordsFiltered'))->toBe(3)
        ->and(dtRequest($this, ['log_name' => 'auth'])->json('recordsFiltered'))->toBe(1)
        ->and(dtRequest($this, ['event' => 'export_data'])->json('recordsFiltered'))->toBe(1)
        ->and(dtRequest($this, ['causer' => 'admin@example'])->json('recordsFiltered'))->toBe(2)
        ->and(dtRequest($this, ['date_from' => now()->addDay()->toDateString()])->json('recordsFiltered'))->toBe(0)
        ->and(dtRequest($this, ['date_from' => now()->subDay()->toDateString(), 'date_to' => now()->toDateString()])->json('recordsFiltered'))->toBe(3)
        ->and(dtRequest($this, ['log_name' => "x'; DROP TABLE activity_log;--"])->json('recordsFiltered'))->toBe(3);
});

test('tidak ada rute untuk mengubah atau menghapus log', function () {
    $methods = collect(app('router')->getRoutes()->getRoutes())
        ->filter(fn ($r) => str_contains($r->uri(), 'activity-log'))
        ->flatMap(fn ($r) => $r->methods())->unique()->values()->all();

    expect($methods)->toBe(['GET', 'HEAD']);
});

// ---- retensi ------------------------------------------------------------------------------------------

test('retensi: log auth lebih dari 180 hari dihapus, log data dan auth baru dipertahankan', function () {
    $buat = fn (string $log, int $hariLalu) => tap(activity($log)->event('x')->log('x'), fn ($a) => $a->forceFill(['created_at' => now()->subDays($hariLalu)])->save());
    $buat('auth', 200);
    $buat('auth', 10);
    $buat('data', 200);

    $this->artisan('audit:prune-auth')->assertSuccessful();

    expect(Activity::where('log_name', 'auth')->count())->toBe(1)
        ->and(Activity::where('log_name', 'data')->count())->toBe(1);

    $this->artisan('activitylog:clean --days=365 --force')->assertSuccessful();
    expect(Activity::where('log_name', 'data')->count())->toBe(1);
});

test('retensi terjadwal harian', function () {
    $perintah = collect(app(Schedule::class)->events())->map(fn ($e) => $e->command)->implode("\n");

    expect($perintah)->toContain('audit:prune-auth --days=180')->toContain('activitylog:clean --days=365');
});
