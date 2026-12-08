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
 * Halaman log aktivitas tidak boleh mengirim rahasia (server key, kredensial) maupun data pribadi pendaftar
 * (alamat KTP, no. HP, token pembayaran) ke browser, baik lewat relasi yang ikut diserialisasi, kolom detail,
 * pencarian, maupun baris lama yang sudah terlanjur tersimpan.
 */
beforeEach(function () {
    foreach (['super-admin', 'admin', 'alumni', 'guest'] as $role) {
        Role::findOrCreate($role);
    }

    $this->superAdmin = User::factory()->create(['name' => 'Super Satu', 'email' => 'super@example.test']);
    $this->superAdmin->assignRole('super-admin');

    // Semua nilai ini unik: bila salah satunya muncul di badan respons, berarti ada kebocoran.
    $this->rahasia = [
        'server_key' => 'SB-Mid-server-RAHASIA-AAA111',
        'sk' => 'RAHASIA-SK-BBB222',
        'lms' => 'RAHASIA-LMS-CCC333',
        'server_key_baru' => 'SB-Mid-server-RAHASIA-DDD444',
        'alamat_ktp' => 'Jl. KTP Rahasia No. 17 RT 03 Bantul',
        'alamat_domisili' => 'Jl. Domisili Rahasia No. 29 Sleman',
        'no_hp' => '081355500123',
        'email_pendaftar' => 'pendaftar-unik@example.test',
        'nama_pendaftar' => 'Nama Pendaftar Unik Sekali',
        'snap_token' => 'SNAP-TOKEN-RAHASIA-EEE555',
        'order_id' => 'ORDER-RAHASIA-FFF666',
    ];

    Activity::query()->delete();
});

/** Kunci yang boleh ada di tiap baris respons DataTables (selain itu = bocor). */
function kunciBarisBoleh(): array
{
    $kunci = ['DT_RowIndex', 'created_at', 'detail', 'event', 'ip_address', 'jenis', 'objek', 'pelaku'];
    sort($kunci);

    return $kunci;
}

function dtBocor($test, array $extra = [], ?array $kolom = null)
{
    $param = array_merge([
        'draw' => 1, 'start' => 0, 'length' => 50,
        'search' => ['value' => '', 'regex' => 'false'],
        'order' => [['column' => 0, 'dir' => 'desc']],
        'columns' => $kolom ?? [
            ['data' => 'created_at', 'name' => 'created_at', 'searchable' => 'true', 'orderable' => 'true'],
            ['data' => 'pelaku', 'searchable' => 'false', 'orderable' => 'false'],
            ['data' => 'jenis', 'name' => 'log_name', 'searchable' => 'true', 'orderable' => 'true'],
            ['data' => 'event', 'name' => 'event', 'searchable' => 'true', 'orderable' => 'true'],
            ['data' => 'objek', 'searchable' => 'false', 'orderable' => 'false'],
            ['data' => 'ip_address', 'name' => 'ip_address', 'searchable' => 'true', 'orderable' => 'true'],
            ['data' => 'detail', 'searchable' => 'false', 'orderable' => 'false'],
        ],
    ], $extra);

    // Yajra menyimpan request pertama sebagai singleton; di produksi 1 request = 1 aplikasi, di tes harus direset
    // supaya pencarian/urutan tiap pemanggilan benar-benar dievaluasi (bukan memakai parameter panggilan pertama).
    app()->forgetInstance('datatables.request');

    return $test->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'])
        ->get(route('admin.activity-log.index').'?'.http_build_query($param));
}

/** Isi database dengan rahasia + PII, lalu hasilkan baris log lewat perubahan model sungguhan dan AuditLog::record. */
function seedDataSensitif($test): PesanProgram
{
    $r = $test->rahasia;
    $test->actingAs($test->superAdmin);

    // Setting dengan nama yang jelas maupun yang tidak kentara, lalu diubah supaya ada nilai lama dan baru.
    $mid = Setting::setValue('midtrans_server_key', $r['server_key']);
    $sk = Setting::setValue('payment_gateway_sk', $r['sk']);
    $lms = Setting::setValue('lms_api_credential', $r['lms']);
    Setting::setValue('midtrans_server_key', $r['server_key_baru']);
    Setting::setValue('payment_gateway_sk', $r['sk'].'-v2');
    Setting::setValue('lms_api_credential', $r['lms'].'-v2');

    $program = Program::create(['title' => 'Program Uji Bocor', 'content' => 'c', 'status' => 'active', 'slug' => 'program-uji-bocor', 'link' => 'program-uji-bocor', 'harga' => 1000000]);
    $program->update(['harga' => 1250000]);

    $pesan = PesanProgram::create([
        'nama' => $r['nama_pendaftar'], 'email' => $r['email_pendaftar'], 'no_hp' => $r['no_hp'],
        'tempat_lahir' => 'Yogyakarta', 'tgl_lahir' => '1995-01-01', 'jenis_kelamin' => 'L', 'profesi' => 'guru',
        'instansi' => 'Sekolah Uji', 'alamat_ktp' => $r['alamat_ktp'], 'alamat_domisili' => $r['alamat_domisili'],
        'pendidikan' => 'S1', 'nama_sekolah' => 'Univ Uji', 'id_program' => $program->id, 'payment_method' => 'bank_transfer',
    ]);
    $pesan->forceFill(['snap_token' => $r['snap_token'], 'order_id' => $r['order_id']])->save();
    // Perubahan status inilah yang menghasilkan baris log (subject = PesanProgram lengkap dengan PII).
    $pesan->forceFill(['status' => 'paid_full', 'midtrans_status' => 'settlement'])->save();

    // Jalur AuditLog::record dengan subject model sensitif.
    AuditLog::record('export_data', $pesan, ['jenis' => 'uji']);
    AuditLog::record('uji_setting', $mid, ['catatan' => 'uji setting']);
    AuditLog::record('uji_setting', $sk, ['catatan' => 'uji setting 2']);
    AuditLog::record('uji_setting', $lms, ['catatan' => 'uji setting 3']);

    // Pemanggil ceroboh: properti berisi PII/rahasia mentah.
    AuditLog::record('export_data', $pesan, [
        'catatan' => 'ceroboh',
        'alamat_ktp' => $r['alamat_ktp'], 'no_hp' => $r['no_hp'], 'snap_token' => $r['snap_token'],
        'bersarang' => ['alamat_domisili' => $r['alamat_domisili'], 'aman' => 'ok'],
    ]);

    return $pesan;
}

// ---- badan respons ------------------------------------------------------------------------------------

test('respons DataTables tidak memuat rahasia maupun PII dalam variasi length, urutan, dan pencarian', function () {
    seedDataSensitif($this);
    $this->actingAs($this->superAdmin);

    $variasi = [
        [],
        ['length' => 10],
        ['length' => 100, 'start' => 2],
        ['length' => -1],
        ['order' => [['column' => 3, 'dir' => 'asc']]],
        ['order' => [['column' => 5, 'dir' => 'desc']]],
        ['search' => ['value' => 'updated', 'regex' => 'false']],
        ['search' => ['value' => 'export', 'regex' => 'false']],
        ['event' => 'export_data'],
        ['log_name' => 'data'],
    ];

    foreach ($variasi as $i => $extra) {
        $res = dtBocor($this, $extra)->assertOk();
        $body = $res->getContent();

        foreach ($this->rahasia as $nama => $nilai) {
            $this->assertStringNotContainsString($nilai, $body, "variasi #$i membocorkan: $nama");
        }
        // Hash password dan token sesi milik pelaku juga tidak boleh ikut.
        $hash = $this->superAdmin->fresh()->password;
        expect($body)->not->toContain($hash)->and($body)->not->toContain(str_replace('/', '\\/', $hash))
            ->and($body)->not->toContain($this->superAdmin->fresh()->remember_token);

        foreach ($res->json('data') as $baris) {
            $kunci = array_keys($baris);
            sort($kunci);
            expect($kunci)->toBe(kunciBarisBoleh());
        }
    }

    // Kontrol positif: tesnya tidak kosong dan fitur label/pelaku/detail masih bekerja.
    $res = dtBocor($this)->json();
    expect($res['recordsTotal'])->toBeGreaterThan(5)
        ->and(collect($res['data'])->pluck('objek')->implode('|'))->toContain('Program #')->toContain('PesanProgram #');
});

test('label objek dihitung di server tanpa membawa data pribadi pendaftar', function () {
    $pesan = seedDataSensitif($this);

    $res = dtBocor($this->actingAs($this->superAdmin), ['event' => 'updated', 'log_name' => 'data'])->assertOk()->json();
    $objek = collect($res['data'])->pluck('objek')->all();

    expect($objek)->toContain('PesanProgram #'.$pesan->id)          // hanya kelas + id
        ->and(collect($objek)->contains(fn ($o) => str_contains($o, 'Program #') && str_contains($o, 'Program Uji Bocor')))->toBeTrue()
        ->and(collect($objek)->contains(fn ($o) => str_contains($o, 'Setting #') && str_contains($o, 'midtrans_server_key')))->toBeTrue();
});

test('relasi subject dimuat minimal di server, tanpa select seluruh kolom model sensitif', function () {
    seedDataSensitif($this);
    $this->actingAs($this->superAdmin);

    DB::flushQueryLog();
    DB::enableQueryLog();
    dtBocor($this)->assertOk();
    $sql = collect(DB::getQueryLog())->pluck('query')->implode("\n");
    DB::disableQueryLog();

    // Model sensitif tidak boleh ikut ter-select penuh (pembaca log hanya butuh id + kolom label).
    expect($sql)->not->toMatch('/select \* from ["`](pesan_programs|settings|programs)["`]/i')
        ->and($sql)->toMatch('/from ["`]settings["`]/i')
        ->and($sql)->toMatch('/from ["`]pesan_programs["`]/i');
});

test('detail log memuat properties yang sudah bersih dan tetap bisa di-decode', function () {
    seedDataSensitif($this);

    $res = dtBocor($this->actingAs($this->superAdmin), ['event' => 'export_data'])->assertOk()->json();

    foreach ($res['data'] as $baris) {
        $detail = json_decode($baris['detail'], true);
        expect($detail)->toHaveKeys(['event', 'description', 'properties', 'user_agent']);
    }
});

// ---- kanal lain ---------------------------------------------------------------------------------------

test('pencarian pada kolom tersembunyi tidak berpengaruh dan tidak bisa dipakai sebagai oracle', function () {
    seedDataSensitif($this);
    // Baris lama yang terlanjur menyimpan PII di properties: kolom tersembunyi inilah yang mau diintip.
    activity('data')->event('updated')->withProperties(['alamat_ktp' => $this->rahasia['alamat_ktp']])->log('updated');
    $this->actingAs($this->superAdmin);

    $kolomTersembunyi = fn (string $nama) => [
        ['data' => $nama, 'name' => $nama, 'searchable' => 'true', 'orderable' => 'false'],
        ['data' => 'event', 'name' => 'event', 'searchable' => 'false', 'orderable' => 'false'],
    ];

    foreach (['properties', 'description', 'subject.value', 'subject.alamat_ktp', 'causer.password', 'causer.email', 'user_agent', 'subject_id'] as $nama) {
        $ada = dtBocor($this, ['search' => ['value' => 'Jl. KTP Rahasia', 'regex' => 'false']], $kolomTersembunyi($nama))->assertOk()->json();
        $tidakAda = dtBocor($this, ['search' => ['value' => 'tidak-pernah-ada-xyz', 'regex' => 'false']], $kolomTersembunyi($nama))->assertOk()->json();

        // Hasil pencarian rahasia yang ADA harus identik dengan pencarian string yang TIDAK ADA.
        $this->assertSame($tidakAda['recordsFiltered'], $ada['recordsFiltered'], "oracle lewat kolom $nama");
        $this->assertSame($ada['recordsTotal'], $ada['recordsFiltered'], "kolom $nama ikut menyaring");
    }

    // Pencarian per-kolom (columns[i][search][value]) pada kolom tersembunyi juga diabaikan.
    $kolom = [
        ['data' => 'properties', 'name' => 'properties', 'searchable' => 'true', 'orderable' => 'false', 'search' => ['value' => 'Jl. KTP Rahasia', 'regex' => 'false']],
        ['data' => 'event', 'name' => 'event', 'searchable' => 'true', 'orderable' => 'false'],
    ];
    $perKolom = dtBocor($this, [], $kolom)->assertOk()->json();
    expect($perKolom['recordsFiltered'])->toBe($perKolom['recordsTotal']);

    // Kontrol positif: pencarian di kolom yang memang tampil tetap bekerja.
    $event = dtBocor($this, ['search' => ['value' => 'uji_setting', 'regex' => 'false']])->assertOk()->json();
    expect($event['recordsFiltered'])->toBeGreaterThan(0)->and($event['recordsFiltered'])->toBeLessThan($event['recordsTotal']);
});

test('pencarian description tidak dibuka lewat kotak pencarian', function () {
    // description tidak tampil di tabel; membiarkannya bisa dicari = jalan mengintip isi yang tidak ditampilkan.
    activity('admin')->event('uji')->log('deskripsi-rahasia-ggg777');
    activity('admin')->event('uji')->log('lain');

    // Kolom 'event' sengaja tidak dicari: yang diuji hanya apakah 'description' ikut menyaring.
    $kolom = [
        ['data' => 'description', 'name' => 'description', 'searchable' => 'true', 'orderable' => 'false'],
        ['data' => 'event', 'name' => 'event', 'searchable' => 'false', 'orderable' => 'false'],
    ];
    $res = dtBocor($this->actingAs($this->superAdmin), ['search' => ['value' => 'deskripsi-rahasia-ggg777', 'regex' => 'false']], $kolom)->assertOk()->json();

    expect($res['recordsFiltered'])->toBe(2);
});

test('mode debug tidak menambah query dan input mentah ke respons', function () {
    seedDataSensitif($this);
    config(['app.debug' => true]);

    $res = dtBocor($this->actingAs($this->superAdmin), ['search' => ['value' => 'export', 'regex' => 'false']])->assertOk()->json();

    expect($res)->not->toHaveKey('queries')->and($res)->not->toHaveKey('input')
        ->and($res)->toHaveKeys(['draw', 'recordsTotal', 'recordsFiltered', 'data']);
});

test('halaman log (view) tidak membawa data log ke HTML', function () {
    seedDataSensitif($this);

    $html = $this->actingAs($this->superAdmin)->get(route('admin.activity-log.index'))->assertOk()->getContent();

    foreach ($this->rahasia as $nilai) {
        $this->assertStringNotContainsString($nilai, $html);
    }
});

// ---- baris lama ---------------------------------------------------------------------------------------

test('baris lama yang terlanjur menyimpan PII atau rahasia tersamar saat dibaca', function () {
    $r = $this->rahasia;

    $lama = activity('data')->event('updated')->withProperties([
        'old' => ['alamat_ktp' => $r['alamat_ktp'], 'status' => 'pending'],
        'attributes' => ['alamat_ktp' => 'alamat-baru-hhh888', 'no_hp' => $r['no_hp'], 'status' => 'paid_full'],
        'server_key' => $r['server_key'],
        'snap_token' => $r['snap_token'],
        'Authorization' => 'Bearer BEARER-RAHASIA-III999',
        'midtrans_response' => ['signature_key' => 'SIGNATURE-JJJ000', 'transaction_status' => 'settlement'],
        'email' => 'masih-tampil@example.test',
    ])->log('updated');

    $res = dtBocor($this->actingAs($this->superAdmin))->assertOk();
    $body = $res->getContent();

    foreach ([$r['alamat_ktp'], 'alamat-baru-hhh888', $r['no_hp'], $r['server_key'], $r['snap_token'], 'BEARER-RAHASIA-III999', 'SIGNATURE-JJJ000'] as $nilai) {
        expect($body)->not->toContain($nilai);
    }

    $detail = json_decode($res->json('data.0.detail'), true);
    $props = $detail['properties'];

    expect($props['old']['alamat_ktp'])->toBe(AuditLog::HIDDEN)
        ->and($props['old']['status'])->toBe('pending')
        ->and($props['attributes']['alamat_ktp'])->toBe(AuditLog::HIDDEN)
        ->and($props['attributes']['no_hp'])->toBe(AuditLog::HIDDEN)
        ->and($props['attributes']['status'])->toBe('paid_full')
        ->and($props['server_key'])->toBe(AuditLog::HIDDEN)
        ->and($props['snap_token'])->toBe(AuditLog::HIDDEN)
        ->and($props['Authorization'])->toBe(AuditLog::HIDDEN)
        ->and($props['midtrans_response'])->toBe(AuditLog::HIDDEN)
        ->and($props['email'])->toBe('masih-tampil@example.test');   // email tetap perlu untuk audit login
    // Barisnya sendiri di DB tidak diubah (log hanya-baca): yang disamarkan hanya tampilan.
    expect(DB::table('activity_log')->value('properties'))->toContain($r['alamat_ktp']);
});

/** Sisipkan baris log Setting langsung ke tabel, seperti baris dari versi awal fitur ini yang mencatat value polos. */
function sisipBarisSettingLama(array $properties, ?Setting $subject, string $event = 'updated'): void
{
    DB::table('activity_log')->insert([
        'log_name' => 'data',
        'description' => $event,
        'event' => $event,
        'subject_type' => Setting::class,
        'subject_id' => $subject?->id ?? 999999,
        'properties' => json_encode($properties),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

test('baris log Setting lama yang menyimpan value polos tersamar saat dibaca bila kuncinya tidak terdaftar', function () {
    $this->actingAs($this->superAdmin);
    $setting = Setting::setValue('midtrans_server_key', 'NILAI-SEKARANG-PPP111');
    Activity::query()->delete();

    // Bentuk lengkap (kunci ikut tercatat) maupun bentuk "hanya value yang berubah" (kunci tidak ada di properties).
    sisipBarisSettingLama(['attributes' => ['key' => 'midtrans_server_key', 'value' => 'LEGACY-SETTING-VALUE-SECRET'], 'old' => ['value' => 'LEGACY-OLD-SECRET']], $setting);
    sisipBarisSettingLama(['attributes' => ['value' => 'LEGACY-VALUE-TANPA-KUNCI'], 'old' => ['value' => 'LEGACY-OLD-TANPA-KUNCI']], $setting);
    // Setting-nya sudah dihapus dan kuncinya tidak ada di properties: tidak ada dasar untuk menilai, jadi disembunyikan.
    sisipBarisSettingLama(['attributes' => ['value' => 'LEGACY-VALUE-SUBJECT-HILANG'], 'old' => ['value' => 'LEGACY-OLD-SUBJECT-HILANG']], null);

    $res = dtBocor($this)->assertOk();
    $body = $res->getContent();

    foreach (['LEGACY-SETTING-VALUE-SECRET', 'LEGACY-OLD-SECRET', 'LEGACY-VALUE-TANPA-KUNCI', 'LEGACY-OLD-TANPA-KUNCI',
        'LEGACY-VALUE-SUBJECT-HILANG', 'LEGACY-OLD-SUBJECT-HILANG'] as $rahasia) {
        expect($body)->not->toContain($rahasia);
    }

    $detail = collect($res->json('data'))->map(fn ($b) => json_decode($b['detail'], true)['properties']);
    expect($detail)->toHaveCount(3);
    foreach ($detail as $properties) {
        expect($properties['attributes']['value'])->toBe(AuditLog::HIDDEN)
            ->and($properties['old']['value'])->toBe(AuditLog::HIDDEN);
    }
    // Kuncinya tetap tampil supaya auditor tahu Setting mana yang berubah.
    expect($detail->pluck('attributes.key')->filter()->values()->all())->toBe(['midtrans_server_key']);
});

test('baris log Setting lama dengan kunci terdaftar tetap tampil, kecuali kunci Setting-nya kini tidak terdaftar', function () {
    $this->actingAs($this->superAdmin);
    $terdaftar = Setting::setValue('sertifikat_pejabat_nama', 'Nama Kini');
    $diganti = Setting::setValue('catatan_server_key', 'NILAI-KINI-QQQ222');
    Activity::query()->delete();

    sisipBarisSettingLama(['attributes' => ['key' => 'sertifikat_pejabat_nama', 'value' => 'Pejabat Lama Tampil'], 'old' => ['value' => 'Pejabat Awal Tampil']], $terdaftar);
    // Bentuk "hanya value yang berubah": kunci dinilai dari Setting yang terkait.
    sisipBarisSettingLama(['attributes' => ['value' => 'Hanya Value Tampil'], 'old' => ['value' => 'Value Lama Tampil']], $terdaftar);
    // Kunci di properties terdaftar, tetapi Setting-nya kini bernama lain yang tidak terdaftar: sisi aman, disembunyikan.
    sisipBarisSettingLama(['attributes' => ['key' => 'sertifikat_pejabat_nama', 'value' => 'LEGACY-NAMA-DIGANTI-RRR333'], 'old' => ['value' => 'LEGACY-OLD-DIGANTI-SSS444']], $diganti);

    $body = dtBocor($this)->assertOk()->getContent();

    foreach (['Pejabat Lama Tampil', 'Pejabat Awal Tampil', 'Hanya Value Tampil', 'Value Lama Tampil'] as $tampil) {
        expect($body)->toContain($tampil);
    }
    expect($body)->not->toContain('LEGACY-NAMA-DIGANTI-RRR333')->and($body)->not->toContain('LEGACY-OLD-DIGANTI-SSS444');
});

test('penyamaran value Setting saat dibaca tidak menyentuh baris log model lain yang kebetulan punya kunci value', function () {
    $this->actingAs($this->superAdmin);
    activity('data')->event('updated')->on(Program::create(['title' => 'Program Value', 'content' => 'c', 'status' => 'active', 'slug' => 'program-value', 'link' => 'program-value', 'harga' => 1]))
        ->withProperties(['attributes' => ['value' => 'VALUE-MODEL-LAIN-TAMPIL']])->log('updated');

    expect(dtBocor($this)->assertOk()->getContent())->toContain('VALUE-MODEL-LAIN-TAMPIL');
});

// ---- sisi tulis ---------------------------------------------------------------------------------------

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

test('nilai Setting dengan kunci rahasia yang jelas tidak dicatat, kunci yang terdaftar tetap dicatat', function () {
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

test('nilai Setting memakai daftar putih: kunci berbahasa Indonesia atau yang belum terdaftar tidak dicatat polos', function () {
    $this->actingAs($this->superAdmin);

    // Nama-nama ini tidak memuat kata seperti key/secret/token, jadi pola kata sensitif tidak bisa menebaknya.
    // Yang dijaga: kunci yang tidak dikenal dianggap rahasia sampai didaftarkan dengan sengaja.
    foreach (['kunci_rahasia_bayar', 'sandi_smtp', 'katasandi_email', 'rahasia_webhook', 'pin_gerbang', 'catatan_umum'] as $i => $kunci) {
        Setting::setValue($kunci, "KUNCI-INDO-$i-awal");
        Setting::setValue($kunci, "KUNCI-INDO-$i-akhir");
    }
    foreach (['sertifikat_pejabat_nama' => 'Nama Pejabat Daftar Putih', 'sertifikat_pejabat_instansi' => 'Instansi Daftar Putih',
        'referral_cashback_percentage' => '7'] as $kunci => $nilai) {
        Setting::setValue($kunci, $nilai);
    }

    $tersimpan = DB::table('activity_log')->where('subject_type', Setting::class)->pluck('properties')->implode(' ');

    expect($tersimpan)->not->toContain('KUNCI-INDO')
        ->and($tersimpan)->toContain(AuditLog::HIDDEN)
        ->and($tersimpan)->toContain('Nama Pejabat Daftar Putih')
        ->and($tersimpan)->toContain('Instansi Daftar Putih')
        ->and($tersimpan)->toContain('"referral_cashback_percentage"');
});

test('kunci tetap tampil di log Setting yang nilainya disembunyikan, supaya auditor tahu mana yang berubah', function () {
    $this->actingAs($this->superAdmin);
    Setting::setValue('kunci_rahasia_bayar', 'KUNCI-INDO-TAMPAK-111');

    $tersimpan = DB::table('activity_log')->where('subject_type', Setting::class)->pluck('properties')->implode(' ');

    expect($tersimpan)->toContain('kunci_rahasia_bayar')->and($tersimpan)->not->toContain('KUNCI-INDO-TAMPAK-111');
});

test('mengganti nama kunci Setting dari yang terdaftar ke yang tidak terdaftar tidak membuka nilai lama maupun baru', function () {
    $this->actingAs($this->superAdmin);
    $setting = Setting::setValue('sertifikat_pejabat_nama', 'NILAI-AWAL-KKK111');   // kunci terdaftar: pembuatannya wajar tercatat apa adanya
    $setting->update(['key' => 'catatan_server_key', 'value' => 'NILAI-AKHIR-LLL222']);

    $perubahan = DB::table('activity_log')->where('subject_type', Setting::class)->where('event', 'updated')->pluck('properties')->implode(' ');

    expect($perubahan)->not->toBe('')
        ->and($perubahan)->not->toContain('NILAI-AWAL-KKK111')
        ->and($perubahan)->not->toContain('NILAI-AKHIR-LLL222')
        ->and($perubahan)->toContain(AuditLog::HIDDEN);
});

test('mengganti nama kunci Setting dari yang tidak terdaftar ke yang terdaftar tetap menyembunyikan nilai lama dan baru', function () {
    $this->actingAs($this->superAdmin);
    $setting = Setting::setValue('midtrans_server_key', 'NILAI-LAMA-MMM333');
    $setting->update(['key' => 'sertifikat_pejabat_nama', 'value' => 'NILAI-BARU-NNN444']);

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

    // Setting: kolom 'value' memang dicatat, tetapi hanya untuk kunci di daftar putih (diuji di atas).
    expect((new ReflectionMethod(Setting::class, 'auditAttributes'))->invoke(new Setting))->toBe(['key', 'value', 'type']);
});
