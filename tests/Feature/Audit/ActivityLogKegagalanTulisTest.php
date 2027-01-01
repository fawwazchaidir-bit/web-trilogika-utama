<?php

use App\Exceptions\Handler;
use App\Exceptions\JejakAktivitasTidakTerbacaException;
use App\Models\ESertif;
use App\Models\PesanProgram;
use App\Models\Peserta;
use App\Models\Program;
use App\Models\PromoCode;
use App\Models\Schema as SchemaModel;
use App\Models\SertifikatKompetensi;
use App\Models\Setting;
use App\Models\Surat;
use App\Models\User;
use App\Providers\AppServiceProvider;
use App\Services\SertifikatService;
use App\Services\SuratService;
use App\Support\AuditLog;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Activitylog\ActivityLogger;
use Spatie\Activitylog\CauserResolver;
use Spatie\Activitylog\Exceptions\InvalidConfiguration;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;

/**
 * Kegagalan MENULIS log aktivitas tidak boleh menggagalkan aksi bisnis (audit putaran 2, bagian 1 butir 1).
 *
 * Kegagalan disimulasikan dengan dua cara, keduanya pada penulisan ke activity_log: hook Activity::saving yang
 * melempar RuntimeException ("hook"), dan tabel activity_log yang tidak ada ("tabel", QueryException dari
 * database). Seluruh jalur tulis diuji: AuditLog::record, log otomatis model (spatie LogsActivity, termasuk yang
 * terjadi di dalam DB::transaction milik aksi bisnis), dan listener otentikasi (beserta pembatas penulisannya).
 */

/** Pengganti exception handler yang mencatat semua yang dilaporkan lewat report(), tetapi tetap merender seperti biasa. */
class PenangkapLaporanLog extends Handler
{
    /** @var array<int, Throwable> */
    public array $laporan = [];

    public function report(Throwable $e): void
    {
        $this->laporan[] = $e;
    }

    /** @return array<int, string> */
    public function pesan(): array
    {
        return array_map(fn (Throwable $e) => $e->getMessage(), $this->laporan);
    }
}

/** Exception handler yang pelaporannya sendiri gagal (mis. folder log tidak bisa ditulis). */
class PelaporanRusakUntukLog extends Handler
{
    public function report(Throwable $e): void
    {
        throw new RuntimeException('pelaporan ikut gagal (uji)');
    }
}

/** Setting yang sanitasi propertinya gagal: menguji bahwa kegagalan sanitasi TIDAK berujung baris log mentah. */
class SettingSanitasiGagal extends Setting
{
    protected $table = 'settings';

    protected function sanitizeAuditProperties(array $properties): array
    {
        throw new RuntimeException('sanitasi gagal (uji)');
    }
}

/** User yang pencarian perannya gagal (mis. tabel role bermasalah): listener otentikasi memakainya untuk memilah staf. */
class UserPeranRusakUntukLog extends User
{
    protected $table = 'users';

    public function hasAnyRole(...$roles): bool
    {
        throw new RuntimeException('pencarian peran gagal (uji)');
    }
}

/** Cache yang menolak semua kunci pembatas log (audit:auth:*), seperti tabel cache yang belum dibuat. */
class ArrayStoreRusakUntukLog extends ArrayStore
{
    public function get($key)
    {
        $this->tolakBilaKunciLog($key);

        return parent::get($key);
    }

    public function put($key, $value, $seconds)
    {
        $this->tolakBilaKunciLog($key);

        return parent::put($key, $value, $seconds);
    }

    public function increment($key, $value = 1)
    {
        $this->tolakBilaKunciLog($key);

        return parent::increment($key, $value);
    }

    private function tolakBilaKunciLog(string $key): void
    {
        if (str_contains($key, 'audit:auth:')) {
            throw new RuntimeException('cache pembatas log rusak (uji)');
        }
    }
}

beforeEach(function () {
    foreach (['super-admin', 'admin', 'alumni', 'guest'] as $role) {
        Role::findOrCreate($role);
    }

    $this->super = User::factory()->create(['email' => 'super-gagal@example.test']);
    $this->super->assignRole('super-admin');
    $this->admin = User::factory()->create(['email' => 'admin-gagal@example.test']);
    $this->admin->assignRole('admin');
    $this->alumni = User::factory()->create(['email' => 'alumni-gagal@example.test', 'password' => Hash::make('PasswordLamaAlumni1')]);
    $this->alumni->assignRole('alumni');

    // Gambar QR memerlukan ekstensi imagick yang tidak ada di lingkungan tes; alur publish selebihnya asli.
    Storage::fake('public');
    $this->partialMock(SertifikatService::class, fn ($mock) => $mock
        ->shouldReceive('generateQRCode')->andReturnUsing(fn ($uuid) => 'qrcodes/'.$uuid.'.png'));
    $this->partialMock(SuratService::class, fn ($mock) => $mock
        ->shouldReceive('generateQRCode')->andReturnUsing(fn ($uuid) => 'qrcodes/surat_'.$uuid.'.png'));

    Activity::query()->delete();
});

afterEach(fn () => Activity::flushEventListeners());

/** Rusakkan penulisan ke activity_log. $mode: 'hook' (INSERT dibatalkan hook) atau 'tabel' (tabel tidak ada). */
function rusakkanLog(string $mode): void
{
    if ($mode === 'hook') {
        Activity::saving(function () {
            throw new RuntimeException('simulasi: INSERT activity_log gagal');
        });

        return;
    }

    // SQLite (CI): tabelnya benar-benar dihapus; DDL ikut dibatalkan oleh rollback RefreshDatabase. MySQL/MariaDB
    // melakukan commit implisit pada DROP TABLE, jadi di sana model diarahkan ke tabel yang tidak ada (galat
    // "table doesn't exist" dari database yang sama, tanpa DDL).
    if (DB::connection()->getDriverName() === 'sqlite') {
        Schema::drop('activity_log');
    } else {
        config(['activitylog.table_name' => 'activity_log_tidak_ada']);
    }
}

/** Pasang penangkap report(); semua exception yang dilaporkan aplikasi terkumpul di ->laporan. */
function tangkapLaporan(): PenangkapLaporanLog
{
    $penangkap = new PenangkapLaporanLog(app());
    app()->instance(ExceptionHandler::class, $penangkap);

    return $penangkap;
}

function gagalProgram(array $lain = []): Program
{
    return Program::create(array_merge([
        'title' => 'Program Uji', 'content' => 'c', 'status' => 'active',
        'slug' => 'program-uji-'.Str::random(5), 'link' => 'program-uji-'.Str::random(5), 'harga' => 1000000,
    ], $lain));
}

dataset('cara log gagal', ['hook Activity::saving melempar' => 'hook', 'tabel activity_log tidak ada' => 'tabel']);

// ---- AuditLog::record ---------------------------------------------------------------------------------

test('AuditLog::record tidak melempar bila penulisan gagal, mengembalikan null, dan melaporkan exception-nya', function (string $mode) {
    $this->actingAs($this->admin);
    $penangkap = tangkapLaporan();
    rusakkanLog($mode);

    $hasil = AuditLog::record('uji_aksi', $this->alumni, ['catatan' => 'ok']);

    expect($hasil)->toBeNull()
        ->and($penangkap->laporan)->toHaveCount(1);
    expect($penangkap->pesan()[0])->toContain($mode === 'hook' ? 'INSERT activity_log gagal' : 'activity_log');
})->with('cara log gagal');

test('AuditLog::record juga aman bila kegagalan terjadi SEBELUM tahap tulis (resolusi pelaku)', function () {
    $penangkap = tangkapLaporan();
    app(CauserResolver::class)->resolveUsing(fn () => throw new RuntimeException('pelaku tidak bisa ditentukan (uji)'));

    $hasil = AuditLog::record('uji_aksi', $this->alumni);

    expect($hasil)->toBeNull()
        ->and($penangkap->pesan())->toBe(['pelaku tidak bisa ditentukan (uji)']);
});

test('AuditLog::record yang berhasil tetap mengembalikan baris log dan tidak melaporkan apa pun', function () {
    $this->actingAs($this->admin);
    $penangkap = tangkapLaporan();

    $hasil = AuditLog::record('uji_aksi', $this->alumni, ['catatan' => 'ok']);

    expect($hasil)->not->toBeNull()
        ->and($hasil->exists)->toBeTrue()
        ->and($penangkap->laporan)->toBe([]);
});

test('kegagalan log menghasilkan satu baris peringatan yang mudah dicari, selain laporan exception-nya', function () {
    $this->actingAs($this->admin);
    tangkapLaporan();
    Log::spy();
    rusakkanLog('hook');

    AuditLog::record('uji_aksi', $this->alumni);

    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $pesan, array $konteks) => $pesan === 'Log aktivitas gagal ditulis; aksi bisnis tetap dilanjutkan.'
        && $konteks['konteks'] === 'event uji_aksi'
        && $konteks['exception'] === RuntimeException::class);
});

test('pelaporan yang ikut gagal tetap tidak menggagalkan aksi bisnis', function () {
    $this->actingAs($this->super);
    app()->instance(ExceptionHandler::class, new PelaporanRusakUntukLog(app()));
    rusakkanLog('hook');

    $this->postJson(route('admin.alumni.reset-password', $this->alumni->id))->assertOk()->assertJson(['success' => true]);

    expect(AuditLog::record('uji_aksi'))->toBeNull();
});

test('logger yang gagal menulis tidak membawa sisa baris gagal ke penulisan berikutnya pada instance yang sama', function () {
    tangkapLaporan();
    $gagal = true;
    Activity::saving(function () use (&$gagal) {
        if ($gagal) {
            throw new RuntimeException('gagal sekali (uji)');
        }
    });

    $logger = app(ActivityLogger::class);
    expect($logger->performedOn($this->alumni)->withProperties(['sisa' => 'harus-hilang'])->log('pertama'))->toBeNull();

    $gagal = false;
    $hasil = $logger->event('kedua')->log('kedua');

    expect($hasil)->not->toBeNull()
        ->and($hasil->properties->all())->toBe([])
        ->and($hasil->subject_id)->toBeNull();
});

test('config activitylog yang hilang (config:cache lama) dipulihkan dari berkas config, jadi log dan aksi tetap jalan', function () {
    $this->actingAs($this->admin);
    $penangkap = tangkapLaporan();

    // Cache config buatan sebelum rilis ini tidak punya bagian 'activitylog' (mergeConfigFrom paket dilewati).
    config(['activitylog' => null]);
    app()->getProvider(AppServiceProvider::class)->register();

    Setting::setValue('sertifikat_pejabat_nama', 'Pejabat Cache Lama');   // log otomatis model
    $this->postJson(route('admin.alumni.reset-password', $this->alumni->id))->assertOk();   // AuditLog::record

    expect(Setting::where('key', 'sertifikat_pejabat_nama')->value('value'))->toBe('Pejabat Cache Lama')
        ->and(Activity::where('event', 'created')->where('subject_type', Setting::class)->count())->toBe(1)
        ->and(Activity::where('event', 'reset_password_dikirim')->count())->toBe(1)
        ->and($penangkap->laporan)->toBe([]);
});

// ---- aksi bisnis administrator ------------------------------------------------------------------------

// PR-C (#41): reset password alumni oleh admin tidak lagi membuat password baru, melainkan mengirim LINK reset ke
// email pemilik akun. Aksi bisnisnya kini "link terkirim"; kontrak PR-A yang diuji tetap sama: log yang gagal ditulis
// tidak boleh menggagalkannya (dan tidak boleh membuat link yang sudah dikirim terlihat gagal bagi admin).
test('admin mengirim link reset password alumni tetap berhasil dan link benar-benar terkirim walau log gagal', function (string $mode) {
    Notification::fake();
    $this->actingAs($this->super);
    $penangkap = tangkapLaporan();
    rusakkanLog($mode);

    $res = $this->postJson(route('admin.alumni.reset-password', $this->alumni->id))->assertOk()->assertJson(['success' => true]);

    Notification::assertSentTo($this->alumni, ResetPassword::class);
    expect($res->json())->not->toHaveKey('password')
        ->and(Hash::check('PasswordLamaAlumni1', $this->alumni->fresh()->password))->toBeTrue()
        ->and($penangkap->laporan)->not->toBe([]);
})->with('cara log gagal');

// PR-B (#40): form kelola user hanya mengubah nama/email; field password diabaikan (ada tombol reset khusus).
// Yang diuji tetap kontrak PR-A: log gagal tidak menggagalkan penyimpanan.
test('admin mengubah nama user lewat form kelola user tetap berhasil walau log gagal, password tidak berubah', function (string $mode) {
    $this->actingAs($this->super);
    $penangkap = tangkapLaporan();
    rusakkanLog($mode);

    $this->put(route('admin.user.update', $this->alumni->id), [
        'name' => 'Alumni Diubah', 'email' => $this->alumni->email,
        'password' => 'PasswordBaruAlumni9', 'password_confirmation' => 'PasswordBaruAlumni9',
    ])->assertRedirect(route('admin.user.index'))->assertSessionHas('success');

    $alumni = $this->alumni->fresh();
    expect($alumni->name)->toBe('Alumni Diubah')
        ->and(Hash::check('PasswordBaruAlumni9', $alumni->password))->toBeFalse()
        ->and(Hash::check('PasswordLamaAlumni1', $alumni->password))->toBeTrue()
        ->and($penangkap->laporan)->not->toBe([]);
})->with('cara log gagal');

// Hapus permanen dua sisi: gagal MENULIS log tidak menggagalkan aksi (kontrak PR-A), tetapi gagal MEMBACA log
// (pengaman hasTransactionalData) menolak aksinya: hapus tidak bisa dibatalkan, jadi log yang tidak terbaca tidak
// boleh dianggap "tidak ada jejak" (fail-closed, audit putaran 2 temuan hapus fail-open). Dulu satu tes ini
// menegaskan 200 untuk kedua cara log rusak; mode 'tabel' kini 503 karena pengamannya ikut tidak bisa membaca.
test('menghapus user tetap berhasil (JSON 200) walau PENULISAN log gagal', function () {
    $target = User::factory()->create(['email' => 'target-hapus@example.test']);
    $target->assignRole('guest');
    $this->actingAs($this->super);
    $penangkap = tangkapLaporan();
    rusakkanLog('hook');

    $this->deleteJson(route('admin.user.destroy', $target))
        ->assertOk()
        ->assertExactJson(['message' => 'data berhasil di hapus']);

    expect(User::find($target->id))->toBeNull()
        ->and($penangkap->laporan)->not->toBe([]);
});

test('menghapus user ditolak 503 bila log tidak bisa DIBACA, akun tetap ada, dan kegagalannya dilaporkan', function () {
    $target = User::factory()->create(['email' => 'target-hapus@example.test']);
    $target->assignRole('guest');
    $this->actingAs($this->super);
    $penangkap = tangkapLaporan();
    rusakkanLog('tabel');

    $this->deleteJson(route('admin.user.destroy', $target))
        ->assertStatus(503)
        ->assertExactJson(['message' => JejakAktivitasTidakTerbacaException::PESAN]);

    expect(User::find($target->id))->not->toBeNull()
        ->and($penangkap->laporan)->not->toBe([]);
});

test('mengubah role user tetap berhasil walau log gagal', function (string $mode) {
    $this->actingAs($this->super);
    rusakkanLog($mode);

    $this->patchJson(route('admin.user.update-role', $this->alumni->id), ['role' => 'guest'])->assertOk();

    expect($this->alumni->fresh()->hasRole('guest'))->toBeTrue();
})->with('cara log gagal');

test('membuat user baru lewat form admin tetap berhasil walau log gagal', function (string $mode) {
    $this->actingAs($this->super);
    rusakkanLog($mode);

    $this->post(route('admin.user.store'), [
        'name' => 'Admin Baru', 'email' => 'admin-baru@example.test', 'role' => 'admin',
        'password' => 'PasswordAdminBaru9', 'password_confirmation' => 'PasswordAdminBaru9',
    ])->assertRedirect(route('admin.user.index'))->assertSessionHas('success');

    expect(User::where('email', 'admin-baru@example.test')->first()?->hasRole('admin'))->toBeTrue();
})->with('cara log gagal');

// ---- publish (di dalam DB::transaction milik aksi bisnis) ---------------------------------------------

function gagalDrafSertifikat(string $kelas): Model
{
    $program = Program::unguarded(fn () => Program::create(['title' => 'Program Sert', 'link' => 'program-sert-'.Str::random(5), 'harga' => 1000, 'content' => 'isi', 'status' => 'active']));
    $schema = SchemaModel::unguarded(fn () => SchemaModel::create(['nomor' => 'SKM-'.Str::random(5), 'jenis' => 'KKNI', 'judul' => 'Skema Uji']));
    $peserta = Peserta::unguarded(fn () => Peserta::create(['nama' => 'Peserta Sert', 'email' => 'peserta-sert@example.test', 'alamat' => 'Jl. Uji']));

    return $kelas::unguarded(fn () => $kelas::create([
        'peserta_id' => $peserta->id, 'program_id' => $program->id, 'schema_id' => $schema->id, 'status' => 'draft',
    ]));
}

test('publish e-sertifikat tetap terbit dan sukses walau log gagal (update di dalam transaksi service)', function (string $mode) {
    $draf = gagalDrafSertifikat(ESertif::class);
    $this->actingAs($this->super);
    $penangkap = tangkapLaporan();
    rusakkanLog($mode);

    $this->post(route('admin.esertif.publish', $draf->id))
        ->assertSessionHas('success')
        ->assertSessionMissing('error');

    $draf = $draf->fresh();
    expect($draf->status)->toBe('published')
        ->and($draf->no_sertifikat)->not->toBeNull()
        ->and($draf->uuid)->not->toBeNull()
        ->and($penangkap->laporan)->not->toBe([]);
})->with('cara log gagal');

test('publish sertifikat kompetensi tetap terbit dan sukses walau log gagal', function (string $mode) {
    $draf = gagalDrafSertifikat(SertifikatKompetensi::class);
    $this->actingAs($this->super);
    rusakkanLog($mode);

    $this->post(route('admin.sertifikat-kompetensi.publish', $draf->id))
        ->assertSessionHas('success')
        ->assertSessionMissing('error');

    expect($draf->fresh()->status)->toBe('published');
})->with('cara log gagal');

test('publish surat tetap terbit dan sukses walau log gagal', function (string $mode) {
    $surat = Surat::forceCreate([
        'tipe' => 'external', 'perihal' => 'Penawaran', 'tanggal_surat' => '2026-12-01', 'tujuan_nama' => 'Bapak Uji',
        'isi_surat' => '<p>Isi</p>', 'penandatangan_nama' => 'CEO', 'penandatangan_jabatan' => 'Direktur',
        'status' => 'draft', 'created_by' => $this->admin->id,
    ]);
    $this->actingAs($this->super);
    rusakkanLog($mode);

    $this->post(route('admin.surat.publish', $surat->id))
        ->assertSessionHas('success')
        ->assertSessionMissing('error');

    $surat = $surat->fresh();
    expect($surat->status)->toBe('published')->and($surat->nomor_surat)->not->toBeNull();
})->with('cara log gagal');

// ---- log otomatis model -------------------------------------------------------------------------------

test('create, update, dan delete model teraudit tetap tersimpan walau log gagal', function (string $mode) {
    $program = gagalProgram();
    $order = PesanProgram::create([
        'nama' => 'Peserta', 'email' => 'p-gagal@example.test', 'no_hp' => '0812', 'tempat_lahir' => 'Y', 'tgl_lahir' => '1995-01-01',
        'jenis_kelamin' => 'L', 'profesi' => 'g', 'instansi' => 'i', 'alamat_ktp' => 'a', 'alamat_domisili' => 'a',
        'pendidikan' => 'S1', 'nama_sekolah' => 'U', 'id_program' => $program->id, 'payment_method' => 'bank_transfer',
    ]);
    $promo = PromoCode::create(['code' => 'GAGAL1', 'name' => 'Promo', 'value' => 50000, 'is_percentage' => false, 'is_active' => true, 'used_count' => 0]);
    $this->actingAs($this->admin);
    $penangkap = tangkapLaporan();
    rusakkanLog($mode);

    $program->update(['harga' => 2500000]);
    $order->forceFill(['status' => 'paid_full'])->save();
    $promo->update(['name' => 'Promo Baru']);
    Setting::setValue('sertifikat_pejabat_nama', 'Pejabat Baru');
    $baru = gagalProgram(['title' => 'Program Baru']);
    $baru->delete();
    $this->admin->update(['name' => 'Admin Ganti Nama']);

    expect((int) $program->fresh()->harga)->toBe(2500000)
        ->and($order->fresh()->status)->toBe('paid_full')
        ->and($promo->fresh()->name)->toBe('Promo Baru')
        ->and(Setting::where('key', 'sertifikat_pejabat_nama')->value('value'))->toBe('Pejabat Baru')
        ->and(Program::onlyTrashed()->whereKey($baru->id)->exists())->toBeTrue()
        ->and($this->admin->fresh()->name)->toBe('Admin Ganti Nama')
        ->and($penangkap->laporan)->not->toBe([]);
})->with('cara log gagal');

test('kegagalan log di dalam DB::transaction tidak membatalkan transaksi bisnis dan tidak merusak nesting', function (string $mode) {
    $program = gagalProgram();
    $this->actingAs($this->admin);
    $penangkap = tangkapLaporan();
    rusakkanLog($mode);
    $levelAwal = DB::transactionLevel();

    DB::transaction(function () use ($program) {
        Setting::setValue('transaksi_sebelum', 'a');           // sebelum log gagal
        $program->update(['harga' => 3000000]);                // log otomatis model gagal di sini
        AuditLog::record('uji_di_transaksi', $program);        // log eksplisit gagal di sini
        Setting::setValue('transaksi_sesudah', 'b');           // sesudahnya masih satu transaksi yang sama
        $program->update(['harga' => 3500000]);
    });

    expect(DB::transactionLevel())->toBe($levelAwal)
        ->and(Setting::where('key', 'transaksi_sebelum')->value('value'))->toBe('a')
        ->and(Setting::where('key', 'transaksi_sesudah')->value('value'))->toBe('b')
        ->and((int) $program->fresh()->harga)->toBe(3500000)
        ->and(count($penangkap->laporan))->toBeGreaterThanOrEqual(3);
})->with('cara log gagal');

test('log yang gagal pada model tidak meninggalkan baris setengah jadi dan tidak mengganggu log berikutnya yang sehat', function () {
    $program = gagalProgram();
    Activity::query()->delete();
    $this->actingAs($this->admin);
    tangkapLaporan();

    $gagal = true;
    Activity::saving(function () use (&$gagal) {
        if ($gagal) {
            throw new RuntimeException('gagal sekali (uji)');
        }
    });

    $program->update(['harga' => 1111111]);    // log gagal
    expect(Activity::count())->toBe(0);

    $gagal = false;
    $program->update(['harga' => 2222222]);    // log sehat: old/new tidak terkontaminasi kegagalan sebelumnya

    $log = Activity::where('event', 'updated')->sole();
    expect((int) $log->properties['old']['harga'])->toBe(1111111)
        ->and((int) $log->properties['attributes']['harga'])->toBe(2222222);
});

test('kegagalan SANITASI properti tidak berujung baris log mentah: baris dibatalkan seluruhnya dan aksi tetap jalan', function () {
    $penangkap = tangkapLaporan();

    // Jangan menelan kegagalan di tapActivity lalu lanjut menyimpan: spatie tetap save() dengan properties mentah,
    // sehingga nilai rahasia ini akan tertulis ke tabel log.
    $setting = SettingSanitasiGagal::create(['key' => 'midtrans_server_key', 'value' => 'SB-Mid-server-RAHASIA-MENTAH', 'type' => 'text']);

    expect(Setting::where('key', 'midtrans_server_key')->value('value'))->toBe('SB-Mid-server-RAHASIA-MENTAH')
        ->and($setting->exists)->toBeTrue()
        ->and(Activity::count())->toBe(0)
        ->and(DB::table('activity_log')->get()->map(fn ($r) => json_encode($r))->implode(''))->not->toContain('RAHASIA-MENTAH')
        ->and($penangkap->pesan())->toContain('sanitasi gagal (uji)');
});

// ---- otentikasi (listener) ----------------------------------------------------------------------------

test('login admin tetap berhasil, logout tetap jalan, walau log otentikasi gagal', function (string $mode) {
    $penangkap = tangkapLaporan();
    rusakkanLog($mode);

    $this->post('/login', ['email' => $this->admin->email, 'password' => 'password'])->assertRedirect();
    $this->assertAuthenticatedAs($this->admin);

    $this->post('/logout')->assertRedirect();
    $this->assertGuest();

    expect($penangkap->laporan)->not->toBe([]);
})->with('cara log gagal');

test('login gagal dijawab error validasi biasa (bukan 500) walau log gagal, juga setelah melewati batas penguncian', function (string $mode) {
    $penangkap = tangkapLaporan();
    rusakkanLog($mode);

    // 6 kali: percobaan keenam memicu Lockout; akun staff nyata, jadi jalur login_gagal dan login_terkunci keduanya terpakai.
    foreach (range(1, 6) as $i) {
        $this->post('/login', ['email' => $this->admin->email, 'password' => 'salah-'.$i])
            ->assertRedirect()
            ->assertSessionHasErrors('email');
    }
    $this->post('/login', ['email' => 'tidak-ada@example.test', 'password' => 'salah'])->assertSessionHasErrors('email');
    $this->assertGuest();

    expect($penangkap->laporan)->not->toBe([]);
})->with('cara log gagal');

test('event reset password staf tidak melempar walau log gagal', function (string $mode) {
    $penangkap = tangkapLaporan();
    rusakkanLog($mode);

    event(new PasswordReset($this->admin));

    expect($penangkap->laporan)->not->toBe([]);
})->with('cara log gagal');

test('listener otentikasi tidak melempar walau pencarian peran akun gagal (Login, Logout, Failed, PasswordReset)', function () {
    $penangkap = tangkapLaporan();
    $user = new UserPeranRusakUntukLog;
    $user->forceFill(['id' => 999, 'email' => 'peran-rusak@example.test']);

    event(new Login('web', $user, false));
    event(new Logout('web', $user));
    event(new Failed('web', $user, ['email' => 'peran-rusak@example.test', 'password' => 'x']));
    event(new PasswordReset($user));

    expect($penangkap->pesan())->toBe(array_fill(0, 4, 'pencarian peran gagal (uji)'));
});

test('pembatas penulisan log yang gagal (cache rusak) tidak menggagalkan penguncian akun staf (Lockout)', function () {
    Cache::extend('rusak-untuk-log', fn () => new Repository(new ArrayStoreRusakUntukLog));
    config(['cache.stores.rusak-untuk-log' => ['driver' => 'rusak-untuk-log'], 'cache.default' => 'rusak-untuk-log']);
    $penangkap = tangkapLaporan();

    // Percobaan keenam terhadap akun staf nyata memicu Lockout: jalur Cache::add + AuthLogLimiter::reserve.
    foreach (range(1, 7) as $i) {
        $this->post('/login', ['email' => $this->admin->email, 'password' => 'salah-'.$i])->assertSessionHasErrors('email');
    }

    expect($penangkap->pesan())->toContain('cache pembatas log rusak (uji)');
    $this->assertGuest();
});

test('pembatas penulisan log yang gagal (cache rusak) tidak menggagalkan login gagal maupun login berhasil', function () {
    Cache::extend('rusak-untuk-log', fn () => new Repository(new ArrayStoreRusakUntukLog));
    config(['cache.stores.rusak-untuk-log' => ['driver' => 'rusak-untuk-log'], 'cache.default' => 'rusak-untuk-log']);
    $penangkap = tangkapLaporan();

    $this->post('/login', ['email' => $this->admin->email, 'password' => 'salah'])->assertSessionHasErrors('email');
    $this->post('/login', ['email' => 'tidak-ada@example.test', 'password' => 'salah'])->assertSessionHasErrors('email');
    $this->post('/login', ['email' => $this->alumni->email, 'password' => 'PasswordLamaAlumni1'])->assertRedirect();
    $this->assertAuthenticatedAs($this->alumni);

    expect($penangkap->pesan())->toContain('cache pembatas log rusak (uji)');
});

test('memperbarui baris ringkasan login_gagal_ditekan yang gagal tidak menggagalkan login gagal', function () {
    // AuthLogLimiter menghitung per IP dengan jendela tetap per menit (kunci cache memakai YmdHi). Tanpa waktu yang
    // dibekukan, pergantian menit di antara dua POST mengosongkan hitungan dan baris ringkasan tidak pernah terbentuk.
    $this->travelTo(now()->startOfMinute()->addSeconds(10));

    config(['audit.login_gagal.per_ip_per_menit' => 1]);
    $penangkap = tangkapLaporan();

    $this->post('/login', ['email' => 'a@example.test', 'password' => 'x'])->assertSessionHasErrors('email');   // baris rinci
    $this->post('/login', ['email' => 'b@example.test', 'password' => 'x'])->assertSessionHasErrors('email');   // membuat baris ringkasan
    expect(Activity::where('event', 'login_gagal_ditekan')->count())->toBe(1);

    rusakkanLog('hook');
    $this->post('/login', ['email' => 'c@example.test', 'password' => 'x'])->assertSessionHasErrors('email');   // update ringkasan gagal

    expect($penangkap->pesan())->toContain('simulasi: INSERT activity_log gagal');
});

// ---- kegagalan SEBELUM tahap tulis pada log otomatis model (audit putaran 2, review independen) -----------

test('log otomatis model: pelaku yang gagal ditentukan tidak menggagalkan aksi; baris dibatalkan dan kegagalannya dilaporkan', function () {
    $this->actingAs($this->admin);
    $penangkap = tangkapLaporan();
    app(CauserResolver::class)->resolveUsing(fn () => throw new RuntimeException('pelaku tidak bisa ditentukan (uji)'));

    // Setiap panggilan di bawah menyentuh getActivity() di luar log(): create, update, delete, dan Setting::setValue.
    Setting::setValue('sertifikat_pejabat_nama', 'Pejabat Uji');
    $program = gagalProgram();
    $program->update(['harga' => 2500000]);
    $program->delete();

    expect(Setting::where('key', 'sertifikat_pejabat_nama')->value('value'))->toBe('Pejabat Uji')
        ->and((int) Program::withTrashed()->find($program->id)->harga)->toBe(2500000)
        ->and(Program::onlyTrashed()->whereKey($program->id)->exists())->toBeTrue()
        ->and(Activity::count())->toBe(0)
        ->and(array_unique($penangkap->pesan()))->toBe(['pelaku tidak bisa ditentukan (uji)'])
        ->and(count($penangkap->laporan))->toBe(4);
});

test('log otomatis model: pelaku yang gagal ditentukan tidak merusak transaksi bisnis yang membungkusnya', function () {
    $program = gagalProgram();
    Activity::query()->delete();
    $penangkap = tangkapLaporan();
    app(CauserResolver::class)->resolveUsing(fn () => throw new RuntimeException('pelaku tidak bisa ditentukan (uji)'));
    $levelAwal = DB::transactionLevel();

    DB::transaction(function () use ($program) {
        Setting::setValue('transaksi_sebelum', 'a');
        $program->update(['harga' => 3000000]);
        Setting::setValue('transaksi_sesudah', 'b');
    });

    expect(DB::transactionLevel())->toBe($levelAwal)
        ->and(Setting::where('key', 'transaksi_sebelum')->value('value'))->toBe('a')
        ->and(Setting::where('key', 'transaksi_sesudah')->value('value'))->toBe('b')
        ->and((int) $program->fresh()->harga)->toBe(3000000)
        ->and($penangkap->laporan)->not->toBe([]);
});

test('log otomatis model: penulisan berikutnya sehat begitu pelaku bisa ditentukan lagi, tanpa sisa dari kegagalan sebelumnya', function () {
    $program = gagalProgram();
    Activity::query()->delete();
    $this->actingAs($this->admin);
    tangkapLaporan();
    $gagal = true;
    app(CauserResolver::class)->resolveUsing(function () use (&$gagal) {
        if ($gagal) {
            throw new RuntimeException('gagal sekali (uji)');
        }

        return $this->admin;
    });

    $program->update(['harga' => 1111111]);    // pelaku gagal: baris dibatalkan
    expect(Activity::count())->toBe(0);

    $gagal = false;
    $program->update(['harga' => 2222222]);    // sehat: old/new tidak terkontaminasi, pelaku terisi

    $log = Activity::where('event', 'updated')->sole();
    expect((int) $log->properties['old']['harga'])->toBe(1111111)
        ->and((int) $log->properties['attributes']['harga'])->toBe(2222222)
        ->and($log->causer_id)->toBe($this->admin->id);
});

test('logger yang gagal menyiapkan baris (pelaku) tidak membawa sisa ke penulisan berikutnya pada instance yang sama', function () {
    tangkapLaporan();
    $gagal = true;
    app(CauserResolver::class)->resolveUsing(function () use (&$gagal) {
        if ($gagal) {
            throw new RuntimeException('gagal sekali (uji)');
        }

        return null;
    });

    $logger = app(ActivityLogger::class);
    // Kegagalan terjadi pada performedOn() (getActivity() pertama), jauh sebelum log().
    expect($logger->performedOn($this->alumni)->withProperties(['sisa' => 'harus-hilang'])->log('pertama'))->toBeNull()
        ->and(Activity::count())->toBe(0);

    $gagal = false;
    $hasil = $logger->event('kedua')->log('kedua');

    expect($hasil)->not->toBeNull()
        ->and($hasil->properties->all())->toBe([])
        ->and($hasil->subject_id)->toBeNull()
        ->and(Activity::count())->toBe(1);
});

test('activity_model yang tidak valid (config rusak) tidak menggagalkan log otomatis model maupun AuditLog::record', function () {
    $penangkap = tangkapLaporan();
    config(['activitylog.activity_model' => stdClass::class]);

    Setting::setValue('sertifikat_pejabat_nama', 'Pejabat Config Rusak');
    $program = gagalProgram();
    $program->update(['harga' => 2500000]);
    $hasil = AuditLog::record('uji_aksi', $this->alumni);

    expect($hasil)->toBeNull()
        ->and(Setting::where('key', 'sertifikat_pejabat_nama')->value('value'))->toBe('Pejabat Config Rusak')
        ->and((int) $program->fresh()->harga)->toBe(2500000)
        ->and(DB::table('activity_log')->count())->toBe(0)
        ->and(collect($penangkap->laporan)->every(fn (Throwable $e) => $e instanceof InvalidConfiguration))->toBeTrue()
        ->and(count($penangkap->laporan))->toBe(4);
});

// ---- deadlock dan koneksi putus di dalam transaksi bisnis (review independen) ------------------------------

/**
 * Exception database yang berarti SERVER sudah membatalkan transaksi bisnis (bukan hanya satu statement):
 * deadlock InnoDB (SQLSTATE 40001, MySQL 1213) dan koneksi yang putus. Menelannya membuat Laravel mengira transaksi masih
 * hidup padahal statement berikutnya berjalan satu per satu (autocommit) dan commit akhirnya gagal.
 */
function kegagalanDb(string $jenis): QueryException
{
    $pdo = match ($jenis) {
        'deadlock' => pdoUji('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction', ['40001', 1213, 'Deadlock found when trying to get lock; try restarting transaction'], '40001'),
        // Tiap penanda deadlock diuji sendirian (pesan sengaja tidak memuat teks deadlock): sistem basis data lain
        // mengisi SQLSTATE saja, driver-nya saja, atau hanya kode pada PDOException tanpa errorInfo.
        'deadlock hanya SQLSTATE 40001' => pdoUji('serialization failure (uji)', ['40001', 7, 'serialization failure (uji)'], '40001'),
        'deadlock hanya kode 1213' => pdoUji('korban transaksi (uji)', ['HY000', 1213, 'korban transaksi (uji)'], 'HY000'),
        'deadlock hanya kode PDO 40001' => pdoUji('serialization failure (uji)', null, '40001'),
        'koneksi putus' => pdoUji('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away', null, 'HY000'),
        // Hanya statement terakhir yang dibatalkan (innodb_rollback_on_timeout=OFF, bawaan MySQL/MariaDB): transaksinya hidup.
        'lock wait timeout' => pdoUji('SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded; try restarting transaction', ['HY000', 1205, 'Lock wait timeout exceeded; try restarting transaction'], 'HY000'),
    };

    return new QueryException('mysql', 'insert into `activity_log` (`log_name`) values (?)', ['data'], $pdo);
}

/** PDOException seperti yang dilempar driver: kode berupa string SQLSTATE dan errorInfo ([SQLSTATE, kode driver, pesan]). */
function pdoUji(string $pesan, ?array $errorInfo, string $kode): PDOException
{
    $pdo = new PDOException($pesan);
    $pdo->errorInfo = $errorInfo;
    (new ReflectionProperty(Exception::class, 'code'))->setValue($pdo, $kode);

    return $pdo;
}

/** INSERT log pertama gagal dengan exception database $jenis; sesudahnya sehat. */
function gagalkanInsertLogSekali(string $jenis): void
{
    $sudah = false;
    Activity::saving(function () use (&$sudah, $jenis) {
        if (! $sudah) {
            $sudah = true;

            throw kegagalanDb($jenis);
        }
    });
}

/** Jalur tulis yang diuji: log otomatis model (ActivityLoggerAman) dan AuditLog::record (tahanGagal). */
function tulisLogDiDalamTransaksi(string $jalur, Program $program): void
{
    if ($jalur === 'log otomatis model') {
        $program->update(['harga' => 3000000]);

        return;
    }

    AuditLog::record('uji_di_transaksi', $program);
}

dataset('jalur tulis log', ['log otomatis model', 'AuditLog::record']);
dataset('kegagalan yang mematikan transaksi', ['deadlock', 'deadlock hanya SQLSTATE 40001', 'deadlock hanya kode 1213', 'deadlock hanya kode PDO 40001', 'koneksi putus']);

test('deadlock atau koneksi putus pada INSERT log di dalam transaksi bisnis dilempar ulang, bukan ditelan', function (string $jalur, string $jenis) {
    $program = gagalProgram();
    $this->actingAs($this->admin);
    tangkapLaporan();
    $levelAwal = DB::transactionLevel();
    gagalkanInsertLogSekali($jenis);

    $kena = null;

    try {
        DB::transaction(function () use ($jalur, $program) {
            tulisLogDiDalamTransaksi($jalur, $program);               // INSERT log jadi korban: transaksi sudah mati di server
            Setting::setValue('transaksi_sesudah', 'b');              // tidak boleh jalan satu per satu di luar transaksi
        });
    } catch (Throwable $e) {
        $kena = $e;
    }

    // Laravel membungkus deadlock pada transaksi bersarang menjadi DeadlockException (turunan PDOException); pada tingkat
    // terluar exception aslinya (QueryException) dilempar ulang. Keduanya sah: yang penting exception itu sampai.
    expect($kena)->not->toBeNull()
        ->and($kena instanceof QueryException || $kena instanceof PDOException)->toBeTrue()
        ->and(DB::transactionLevel())->toBe($levelAwal)
        ->and(Setting::where('key', 'transaksi_sesudah')->exists())->toBeFalse();
})->with('jalur tulis log')->with('kegagalan yang mematikan transaksi');

test('koneksi putus saat menentukan pelaku di dalam transaksi bisnis juga dilempar ulang', function () {
    tangkapLaporan();
    app(CauserResolver::class)->resolveUsing(fn () => throw kegagalanDb('koneksi putus'));
    $levelAwal = DB::transactionLevel();

    expect(fn () => DB::transaction(function () {
        Setting::setValue('transaksi_sebelum', 'a');      // getActivity() gagal karena koneksi putus
        Setting::setValue('transaksi_sesudah', 'b');
    }))->toThrow(function (QueryException $e) {
        expect($e->getMessage())->toContain('server has gone away');
    });

    expect(DB::transactionLevel())->toBe($levelAwal)
        ->and(Setting::where('key', 'transaksi_sesudah')->exists())->toBeFalse();
});

test('deadlock yang terbungkus exception lain (rantai previous) di dalam transaksi tetap dikenali dan dilempar ulang', function () {
    $program = gagalProgram();
    $this->actingAs($this->admin);
    tangkapLaporan();
    $sudah = false;
    Activity::saving(function () use (&$sudah) {
        if (! $sudah) {
            $sudah = true;

            throw new RuntimeException('penulisan log gagal (uji)', 0, kegagalanDb('deadlock'));
        }
    });

    expect(fn () => DB::transaction(function () use ($program) {
        $program->update(['harga' => 3000000]);
        Setting::setValue('transaksi_sesudah', 'b');
    }))->toThrow(RuntimeException::class, 'penulisan log gagal (uji)');

    expect(Setting::where('key', 'transaksi_sesudah')->exists())->toBeFalse();
});

test('pesan "went away" dari exception NON-database (mis. cache) di dalam transaksi bukan tanda transaksi mati: tetap ditelan', function () {
    $program = gagalProgram();
    $this->actingAs($this->admin);
    $penangkap = tangkapLaporan();
    Activity::saving(fn () => throw new RuntimeException('Redis server went away (uji)'));

    DB::transaction(function () use ($program) {
        $program->update(['harga' => 3000000]);
        Setting::setValue('transaksi_sesudah', 'b');
    });

    expect(Setting::where('key', 'transaksi_sesudah')->value('value'))->toBe('b')
        ->and($penangkap->laporan)->not->toBe([]);
});

test('lock wait timeout pada INSERT log di dalam transaksi tetap ditelan: server hanya membatalkan statement itu', function (string $jalur) {
    $program = gagalProgram();
    $this->actingAs($this->admin);
    $penangkap = tangkapLaporan();
    $levelAwal = DB::transactionLevel();
    gagalkanInsertLogSekali('lock wait timeout');

    DB::transaction(function () use ($jalur, $program) {
        tulisLogDiDalamTransaksi($jalur, $program);
        Setting::setValue('transaksi_sesudah', 'b');
    });

    expect(DB::transactionLevel())->toBe($levelAwal)
        ->and(Setting::where('key', 'transaksi_sesudah')->value('value'))->toBe('b')
        ->and($penangkap->laporan)->not->toBe([]);
})->with('jalur tulis log');

test('deadlock pada INSERT log DI LUAR transaksi tetap ditelan: tidak ada transaksi yang mati', function (string $jalur) {
    $penangkap = tangkapLaporan();
    gagalkanInsertLogSekali('deadlock');

    // Di MySQL/MariaDB tes berjalan di dalam transaksi pembungkus RefreshDatabase (SQLite in-memory tidak); lepaskan
    // sebentar supaya benar-benar tanpa transaksi. Tidak ada baris yang ditulis di sini (hook melempar sebelum INSERT),
    // jadi tidak ada data yang bocor ke tes lain.
    $pembungkus = DB::transactionLevel();
    DB::rollBack(0);

    try {
        expect(DB::transactionLevel())->toBe(0);

        $hasil = $jalur === 'AuditLog::record'
            ? AuditLog::record('uji_di_luar_transaksi')
            : app(ActivityLogger::class)->event('uji_di_luar_transaksi')->log('uji_di_luar_transaksi');
    } finally {
        for ($i = 0; $i < $pembungkus; $i++) {
            DB::beginTransaction();
        }
    }

    expect($hasil)->toBeNull()
        ->and($penangkap->laporan)->toHaveCount(1);
})->with('jalur tulis log');
