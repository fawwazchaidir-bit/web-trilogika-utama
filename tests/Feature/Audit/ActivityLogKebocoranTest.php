<?php

use App\Models\PesanProgram;
use App\Models\Program;
use App\Models\Setting;
use App\Models\User;
use App\Support\AuditLog;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;

/**
 * Sisi tulis log aktivitas: kunci sensitif/PII dibuang, dan nilai Setting hanya dicatat bila kuncinya tidak sensitif.
 */
beforeEach(function () {
    foreach (['super-admin', 'admin', 'alumni', 'guest'] as $role) {
        Role::findOrCreate($role);
    }

    $this->superAdmin = User::factory()->create(['name' => 'Super Satu', 'email' => 'super@example.test']);
    $this->superAdmin->assignRole('super-admin');

    Activity::query()->delete();
});

test('AuditLog::sanitize membuang kunci PII dan rahasia tambahan, tetapi mempertahankan kunci audit yang sah', function () {
    $dibuang = [
        'alamat_ktp', 'alamat_domisili', 'alamat', 'no_hp', 'nomor_hp', 'noHp', 'telepon', 'phone', 'hp', 'nik', 'ktp',
        'snap_token', 'midtrans_response', 'midtrans_payload', 'signature', 'signature_key', 'authorization', 'bearer',
        'cookie', 'session', 'dsn', 'salt', 'private_key', 'Private',
    ];
    foreach ($dibuang as $kunci) {
        $this->assertSame(['aman' => 1], AuditLog::sanitize([$kunci => 'x', 'aman' => 1]), "kunci '$kunci' harus dibuang");
    }

    $dipertahankan = ['email' => 'a@b.c', 'nama' => 'N', 'role_lama' => 'a', 'role_baru' => 'b', 'berhasil' => true, 'akun_ditemukan' => false,
        'jenis' => 'x', 'dari' => 'd', 'sampai' => 's', 'status' => 'p', 'midtrans_status' => 'settlement', 'harga' => 1, 'paid_at' => 't',
        'no_sertifikat' => '001', 'unik' => 1, 'teknik' => 2, 'php' => 3, 'target' => 4];
    expect(AuditLog::sanitize($dipertahankan))->toBe($dipertahankan);
});

test('nilai Setting hanya dicatat bila kuncinya tidak sensitif', function () {
    $this->actingAs($this->superAdmin);

    foreach (['midtrans_server_key', 'payment_gateway_sk', 'lms_api_credential', 'midtrans_client_key', 'xendit_private_token',
        'webhook_signature', 'smtp_password', 'sso_bearer', 'oauth_client', 'app_salt', 'mail_auth_user', 'pay_SK'] as $i => $kunci) {
        Setting::setValue($kunci, "NILAI-RAHASIA-$i-awal");
        Setting::setValue($kunci, "NILAI-RAHASIA-$i-akhir");
    }
    foreach (['sertifikat_pejabat_nama' => 'Nama Pejabat', 'referral_cashback_percentage' => '7'] as $kunci => $nilai) {
        Setting::setValue($kunci, $nilai);
    }

    $tersimpan = DB::table('activity_log')->where('subject_type', Setting::class)->pluck('properties')->implode(' ');

    expect($tersimpan)->not->toContain('NILAI-RAHASIA')
        ->and($tersimpan)->toContain('Nama Pejabat')
        ->and($tersimpan)->toContain(AuditLog::HIDDEN);
});

test('mengganti nama kunci Setting dari biasa ke sensitif tidak membuka nilai lama maupun baru', function () {
    $this->actingAs($this->superAdmin);
    $setting = Setting::setValue('catatan_umum', 'NILAI-AWAL-KKK111');   // kunci biasa: pembuatannya wajar tercatat apa adanya
    $setting->update(['key' => 'catatan_server_key', 'value' => 'NILAI-AKHIR-LLL222']);

    $perubahan = DB::table('activity_log')->where('subject_type', Setting::class)->where('event', 'updated')->pluck('properties')->implode(' ');

    expect($perubahan)->not->toBe('')
        ->and($perubahan)->not->toContain('NILAI-AWAL-KKK111')
        ->and($perubahan)->not->toContain('NILAI-AKHIR-LLL222')
        ->and($perubahan)->toContain(AuditLog::HIDDEN);
});

test('mengganti nama kunci Setting dari sensitif ke biasa tetap menyembunyikan nilai lama dan baru', function () {
    $this->actingAs($this->superAdmin);
    $setting = Setting::setValue('midtrans_server_key', 'NILAI-LAMA-MMM333');
    $setting->update(['key' => 'catatan_umum', 'value' => 'NILAI-BARU-NNN444']);

    $perubahan = DB::table('activity_log')->where('subject_type', Setting::class)->where('event', 'updated')->pluck('properties')->implode(' ');

    expect($perubahan)->not->toBe('')
        ->and($perubahan)->not->toContain('NILAI-LAMA-MMM333')
        ->and($perubahan)->not->toContain('NILAI-BARU-NNN444');
});

test('Setting tanpa kunci yang bisa dinilai disembunyikan nilainya (bawaan aman)', function () {
    $this->actingAs($this->superAdmin);
    Setting::create(['key' => '', 'value' => 'NILAI-TANPA-KUNCI-OOO555', 'type' => 'text']);

    $tersimpan = DB::table('activity_log')->where('subject_type', Setting::class)->pluck('properties')->implode(' ');

    expect($tersimpan)->not->toBe('')->and($tersimpan)->not->toContain('NILAI-TANPA-KUNCI-OOO555');
});

test('tiap model beraudit hanya mencatat atribut yang aman', function () {
    $dilarang = '/(password|token|secret|alamat|ktp|no_hp|nik|telepon|phone|snap|signature|credential|api_key|server_key)/i';

    foreach ([
        User::class, Program::class, PesanProgram::class, \App\Models\PromoCode::class, \App\Models\ReferralCode::class,
        \App\Models\SertifikatKompetensi::class, \App\Models\ESertif::class, \App\Models\Certificate::class,
    ] as $kelas) {
        $atribut = (new ReflectionMethod($kelas, 'auditAttributes'))->invoke(new $kelas);
        $this->assertSame([], preg_grep($dilarang, $atribut), "$kelas mencatat atribut sensitif");
    }

    // Setting: kolom 'value' memang dicatat, tetapi hanya untuk kunci yang tidak sensitif (diuji di atas).
    expect((new ReflectionMethod(Setting::class, 'auditAttributes'))->invoke(new Setting))->toBe(['key', 'value', 'type']);
});
