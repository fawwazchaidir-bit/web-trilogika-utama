<?php

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;

/**
 * Pelaku tanpa login tidak boleh membanjiri tabel activity_log lewat percobaan login.
 *
 * Waktu dibekukan di awal jam supaya jendela per-menit dan per-jam tidak bergeser di tengah tes.
 */
beforeEach(function () {
    foreach (['super-admin', 'admin', 'alumni', 'guest'] as $role) {
        Role::findOrCreate($role);
    }

    $this->travelTo(Carbon::parse('2026-12-07 10:10:00', config('app.timezone')));
    Cache::flush();

    $this->superAdmin = User::factory()->create(['email' => 'super@example.test']);
    $this->superAdmin->assignRole('super-admin');
    $this->admin = User::factory()->create(['email' => 'admin@example.test']);
    $this->admin->assignRole('admin');
    $this->alumni = User::factory()->create(['email' => 'alumni@example.test']);
    $this->alumni->assignRole('alumni');

    Activity::query()->delete();

    // Batas kecil supaya tes cepat; nilai bawaan yang dikirim ke produksi diperiksa terpisah di bawah.
    config(['audit.login_gagal' => [
        'per_ip_per_menit' => 5,
        'global_per_jam' => 40,
        'staff_per_ip_per_menit' => 10,
        'staff_global_per_jam' => 40,
        'email_max_panjang' => 100,
    ]]);
});

/** Picu event Failed seperti yang dilakukan guard saat kredensial salah. */
function banjirGagal(string $email, ?User $user = null): void
{
    event(new Failed('web', $user, ['email' => $email, 'password' => 'salah-ketik']));
}

/** Atur IP request yang sedang berjalan (dipakai AuditLog::ip()). */
function banjirDariIp(string $ip): void
{
    request()->server->set('REMOTE_ADDR', $ip);
}

/** Jumlah seluruh percobaan yang terhitung: baris rinci ditambah isi semua baris ringkasan. */
function banjirTotalTerhitung(): int
{
    return Activity::where('event', 'login_gagal')->count()
        + (int) Activity::where('event', 'login_gagal_ditekan')->get()->sum(fn ($a) => $a->properties['jumlah']);
}

// ---- sisi tulis: batas per IP ---------------------------------------------------------------------------

test('300 percobaan login gagal dengan email berbeda dari satu IP tidak menjadi 300 baris', function () {
    banjirDariIp('203.0.113.7');

    foreach (range(1, 300) as $i) {
        banjirGagal("acak-{$i}@example.test");
    }

    $rinci = Activity::where('event', 'login_gagal')->get();
    $ringkasan = Activity::where('event', 'login_gagal_ditekan')->get();

    expect($rinci)->toHaveCount(5)
        ->and($rinci->pluck('ip_address')->unique()->all())->toBe(['203.0.113.7'])
        ->and($ringkasan)->toHaveCount(1)
        ->and($ringkasan->first()->log_name)->toBe('auth')
        ->and($ringkasan->first()->ip_address)->toBe('203.0.113.7')
        ->and($ringkasan->first()->properties['jumlah'])->toBe(295)
        ->and(Activity::count())->toBe(6);
});

test('ringkasan di-update per IP per jam, bukan baris baru', function () {
    banjirDariIp('203.0.113.7');
    foreach (range(1, 20) as $i) {
        banjirGagal("a-{$i}@example.test");
    }
    expect(Activity::where('event', 'login_gagal_ditekan')->count())->toBe(1);

    // Menit berikutnya, jam yang sama: jatah rinci per menit pulih, ringkasan yang sama terus bertambah.
    $this->travel(1)->minutes();
    foreach (range(1, 20) as $i) {
        banjirGagal("b-{$i}@example.test");
    }

    $ringkasan = Activity::where('event', 'login_gagal_ditekan')->get();
    expect($ringkasan)->toHaveCount(1)
        ->and($ringkasan->first()->properties['jumlah'])->toBe(15 + 15)
        ->and(Activity::where('event', 'login_gagal')->count())->toBe(10);

    $properties = $ringkasan->first()->properties;
    expect($properties)->toHaveKeys(['jumlah', 'periode_mulai', 'periode_selesai', 'terakhir'])
        ->and($properties['periode_mulai'])->toContain('10:00')
        ->and($properties['periode_selesai'])->toContain('11:00');

    // IP lain mendapat ringkasannya sendiri.
    banjirDariIp('203.0.113.8');
    foreach (range(1, 8) as $i) {
        banjirGagal("c-{$i}@example.test");
    }
    expect(Activity::where('event', 'login_gagal_ditekan')->count())->toBe(2);

    // Jam berikutnya: ringkasan baru (satu baris per IP per jam), bukan melanjutkan yang lama.
    $this->travel(1)->hours();
    banjirDariIp('203.0.113.7');
    foreach (range(1, 8) as $i) {
        banjirGagal("d-{$i}@example.test");
    }
    expect(Activity::where('event', 'login_gagal_ditekan')->where('ip_address', '203.0.113.7')->count())->toBe(2);
});

// ---- sisi tulis: batas global ---------------------------------------------------------------------------

test('rotasi banyak IP: total baris login gagal per jam dibatasi batas global', function () {
    foreach (range(1, 400) as $i) {
        banjirDariIp('10.1.'.intdiv($i, 250).'.'.(($i % 250) + 1));
        banjirGagal("acak-{$i}@example.test");
    }

    $ringkasan = Activity::where('event', 'login_gagal_ditekan')->get();

    expect(Activity::where('event', 'login_gagal')->count())->toBe(40)
        ->and($ringkasan)->toHaveCount(1)
        ->and($ringkasan->first()->properties['cakupan'])->toBe('global')
        ->and($ringkasan->first()->properties['jumlah'])->toBe(360)
        ->and($ringkasan->first()->ip_address)->toBeNull();
});

test('rotasi IP yang masing-masing melewati batas per IP tetap tidak menembus batas global', function () {
    foreach (range(1, 100) as $i) {
        banjirDariIp('10.2.0.'.$i);
        foreach (range(1, 8) as $j) {
            banjirGagal("acak-{$i}-{$j}@example.test");
        }
    }

    // Baris ringkasan per IP memakai jatah global yang sama, jadi total baris tetap <= batas + 1 ringkasan global.
    expect(Activity::count())->toBeLessThanOrEqual(41)
        // Tidak ada percobaan yang hilang tanpa terhitung.
        ->and(banjirTotalTerhitung())->toBe(800);
});

test('hitungan per IP dan global tidak menghalangi login gagal jam berikutnya', function () {
    foreach (range(1, 100) as $i) {
        banjirDariIp('10.3.0.'.$i);
        banjirGagal("acak-{$i}@example.test");
    }
    expect(Activity::where('event', 'login_gagal')->count())->toBe(40);

    $this->travel(1)->hours();
    banjirDariIp('10.3.1.1');
    banjirGagal('jam-berikutnya@example.test');

    expect(Activity::where('event', 'login_gagal')->count())->toBe(41);
});

// ---- email yang disimpan ---------------------------------------------------------------------------------

test('email 1 MB atau berisi karakter kontrol disimpan terpotong dan aman', function () {
    banjirGagal(str_repeat('a', 1_000_000).'@example.test');
    banjirGagal("adm\x00in\x1b[31m\r\n@example.test");
    banjirGagal("admin@example.test\r\n2026-12-07 login berhasil: super@example.test"); // memalsukan baris log
    banjirGagal("\xC3\x28rusak@example.test"); // UTF-8 tidak valid: tidak boleh membuat insert JSON gagal
    banjirGagal(str_repeat('x', 60).'@'.str_repeat('y', 63).'.'.str_repeat('z', 63).'.com'); // format sah tetapi panjang

    $rows = Activity::where('event', 'login_gagal')->get();
    expect($rows)->toHaveCount(5);

    foreach ($rows as $row) {
        $email = $row->properties['email'];

        expect(mb_strlen($email))->toBeLessThanOrEqual(100)
            ->and(preg_match('/[\x00-\x1F\x7F]/', $email))->toBe(0)
            ->and(mb_check_encoding($email, 'UTF-8'))->toBeTrue();
    }

    // Seluruh baris tetap kecil: string besar tidak pernah masuk kolom properties.
    expect(DB::table('activity_log')->get()->map(fn ($r) => strlen(json_encode($r)))->max())->toBeLessThan(2000);
});

test('string yang bukan format email (kemungkinan password salah ketik) tidak disimpan mentah', function () {
    $salah = 'KataSandiSalahKetik99!';
    banjirGagal($salah);
    banjirGagal('juga bukan email dan terlalu panjang '.str_repeat('q', 500));

    $rows = Activity::where('event', 'login_gagal')->get();

    expect($rows->pluck('properties.email')->first())->toBe('[bukan format email, '.mb_strlen($salah).' karakter]')
        ->and($rows->pluck('properties.email')->last())->toStartWith('[bukan format email, ')
        ->and(DB::table('activity_log')->pluck('properties')->implode(''))->not->toContain('KataSandiSalahKetik99');
});

test('email yang sah tetap disimpan apa adanya', function () {
    banjirGagal('Peserta.Baru+uji@example.test');

    expect(Activity::where('event', 'login_gagal')->firstOrFail()->properties['email'])->toBe('Peserta.Baru+uji@example.test');
});

// ---- percobaan yang relevan tetap tercatat --------------------------------------------------------------

test('percobaan terhadap akun staff yang nyata tetap tercatat lengkap dengan IP walau sedang dibanjiri', function () {
    // Banjir dari IP yang sama DAN dari banyak IP lain sampai seluruh jatah email umum habis.
    banjirDariIp('203.0.113.7');
    foreach (range(1, 100) as $i) {
        banjirGagal("acak-{$i}@example.test");
    }
    foreach (range(1, 100) as $i) {
        banjirDariIp('10.4.0.'.$i);
        banjirGagal("lain-{$i}@example.test");
    }

    foreach ([1, 2, 3] as $i) {
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
            ->post('/login', ['email' => $this->admin->email, 'password' => 'salah-'.$i])
            ->assertSessionHasErrors('email');
    }

    $milikAdmin = Activity::where('event', 'login_gagal')->get()
        ->filter(fn ($a) => ($a->properties['email'] ?? null) === $this->admin->email);

    expect($milikAdmin)->toHaveCount(3)
        ->and($milikAdmin->pluck('ip_address')->unique()->all())->toBe(['203.0.113.7'])
        ->and($milikAdmin->every(fn ($a) => $a->properties['akun_ditemukan'] === true))->toBeTrue();
});

test('login gagal pertama untuk email staff dari IP baru tercatat walau kuota global umum sudah habis', function () {
    foreach (range(1, 100) as $i) {
        banjirDariIp('10.5.0.'.$i);
        banjirGagal("acak-{$i}@example.test");
    }

    banjirDariIp('198.51.100.20');
    banjirGagal($this->superAdmin->email, $this->superAdmin);

    $row = Activity::where('event', 'login_gagal')->get()->first(fn ($a) => ($a->properties['email'] ?? null) === $this->superAdmin->email);
    expect($row)->not->toBeNull()
        ->and($row->ip_address)->toBe('198.51.100.20');
});

test('banjir terhadap akun staff dari satu IP juga dibatasi dan diringkas', function () {
    banjirDariIp('203.0.113.50');
    foreach (range(1, 100) as $i) {
        banjirGagal($this->admin->email, $this->admin);
    }

    expect(Activity::where('event', 'login_gagal')->count())->toBe(10)
        ->and(Activity::where('event', 'login_gagal_ditekan')->count())->toBe(1)
        ->and(banjirTotalTerhitung())->toBe(100);
});

test('login_terkunci berulang dari satu IP hanya menulis satu baris, sisanya diringkas', function () {
    $request = Request::create('/login', 'POST', ['email' => $this->admin->email]);
    banjirDariIp('203.0.113.9');

    foreach (range(1, 30) as $i) {
        event(new Lockout($request));
    }

    expect(Activity::where('event', 'login_terkunci')->count())->toBe(1)
        ->and(Activity::where('event', 'login_gagal_ditekan')->count())->toBe(1)
        ->and((int) Activity::where('event', 'login_gagal_ditekan')->first()->properties['jumlah'])->toBe(29);
});

test('login_terkunci dari banyak akun staff atau banyak IP tetap dibatasi jatah staff', function () {
    // Dedupe per akun + IP tidak cukup: banyak akun dari satu IP, atau satu akun dari banyak IP.
    foreach (range(1, 12) as $i) {
        $staf = User::factory()->create(['email' => "staf-{$i}@example.test"]);
        $staf->assignRole('admin');
        banjirDariIp('203.0.113.9');
        event(new Lockout(Request::create('/login', 'POST', ['email' => $staf->email])));
    }

    expect(Activity::where('event', 'login_terkunci')->count())->toBe(10) // staff_per_ip_per_menit
        ->and(banjirTotalTerhitung() - Activity::where('event', 'login_gagal')->count())->toBe(2);

    Activity::query()->delete();
    Cache::flush();

    foreach (range(1, 100) as $i) {
        banjirDariIp('10.6.0.'.$i);
        event(new Lockout(Request::create('/login', 'POST', ['email' => $this->admin->email])));
    }

    expect(Activity::where('event', 'login_terkunci')->count())->toBe(40) // staff_global_per_jam
        ->and(Activity::where('event', 'login_gagal_ditekan')->count())->toBe(1);
});

test('batas bawaan yang dikirim ke produksi wajar', function () {
    $bawaan = require base_path('config/audit.php');
    $batas = $bawaan['login_gagal'];

    expect($batas['per_ip_per_menit'])->toBeGreaterThanOrEqual(3)->toBeLessThanOrEqual(30)
        ->and($batas['global_per_jam'])->toBeGreaterThanOrEqual(100)->toBeLessThanOrEqual(5000)
        ->and($batas['staff_per_ip_per_menit'])->toBeGreaterThanOrEqual(5)
        ->and($batas['staff_global_per_jam'])->toBeGreaterThanOrEqual(100)
        ->and($batas['email_max_panjang'])->toBeLessThanOrEqual(100);
});

// ---- retensi dan halaman log ----------------------------------------------------------------------------

test('audit:prune-auth ikut memangkas baris ringkasan lama dan mempertahankan yang baru', function () {
    banjirDariIp('203.0.113.7');
    foreach (range(1, 20) as $i) {
        banjirGagal("a-{$i}@example.test");
    }
    $lama = Activity::where('event', 'login_gagal_ditekan')->firstOrFail();
    $lama->forceFill(['created_at' => now()->subDays(200)])->save();

    banjirDariIp('203.0.113.8');
    foreach (range(1, 20) as $i) {
        banjirGagal("b-{$i}@example.test");
    }

    $this->artisan('audit:prune-auth')->assertSuccessful();

    $sisa = Activity::where('event', 'login_gagal_ditekan')->get();
    expect($sisa)->toHaveCount(1)
        ->and($sisa->first()->ip_address)->toBe('203.0.113.8');
});

test('halaman log menampilkan baris ringkasan dan menawarkannya sebagai filter event', function () {
    banjirDariIp('203.0.113.7');
    foreach (range(1, 20) as $i) {
        banjirGagal("a-{$i}@example.test");
    }

    $this->actingAs($this->superAdmin)->get(route('admin.activity-log.index'))
        ->assertOk()
        ->assertSee('login_gagal_ditekan');

    $res = $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'])
        ->get(route('admin.activity-log.index').'?'.http_build_query([
            'draw' => 1, 'start' => 0, 'length' => 50, 'event' => 'login_gagal_ditekan',
            'search' => ['value' => '', 'regex' => 'false'],
            'order' => [['column' => 0, 'dir' => 'desc']],
            'columns' => [['data' => 'created_at', 'name' => 'created_at', 'searchable' => 'true', 'orderable' => 'true']],
        ]))->assertOk()->json();

    expect($res['recordsFiltered'])->toBe(1)
        ->and(json_decode($res['data'][0]['detail'], true)['properties']['jumlah'])->toBe(15)
        ->and($res['data'][0]['ip_address'])->toBe('203.0.113.7');
});

test('klaim batas penulisan log login tidak menjanjikan batas keras yang tidak bisa ditepati di bawah konkurensi', function () {
    // Penghitung di cache file (Cache::increment) adalah baca-ubah-tulis tanpa kunci, jadi permintaan yang benar-benar
    // serentak saling menimpa hitungan dan bisa melewati batas beberapa kali lipat (diukur dengan proses PHP paralel).
    // Perilaku itu tidak bisa diuji deterministik di Pest; yang dijaga di sini adalah kejujuran teksnya: komentar kode,
    // komentar config, dan checklist deploy tidak boleh kembali menyebut "batas keras" yang tidak ada.
    $docs = file_get_contents(base_path('docs/CHECKLIST-DEPLOY-ADMIN-LOG-RESET-PASSWORD.md'));
    $mulai = strpos($docs, '### A.1b');
    expect($mulai)->not->toBeFalse();
    $akhir = strpos($docs, "\n### ", $mulai + 1);

    $sumber = [
        'app/Support/AuthLogLimiter.php' => file_get_contents(base_path('app/Support/AuthLogLimiter.php')),
        'config/audit.php' => file_get_contents(base_path('config/audit.php')),
        'docs/CHECKLIST-DEPLOY (A.1b)' => substr($docs, $mulai, $akhir === false ? null : $akhir - $mulai),
    ];

    foreach ($sumber as $nama => $teks) {
        foreach (['tidak pernah melewati', 'seberapa pun besar serangannya', 'satu-dua baris', 'paling banyak batas global + 1.'] as $janji) {
            $this->assertStringNotContainsString($janji, $teks, "{$nama} masih menjanjikan batas keras: \"{$janji}\"");
        }

        $this->assertStringContainsString('konkurensi', $teks, "{$nama} harus menyebut bahwa batas ini kasar di bawah konkurensi");
    }
});
