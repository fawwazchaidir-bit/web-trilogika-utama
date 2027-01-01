<?php

use App\Models\Setting;
use App\Models\User;
use App\Support\FiturModul;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Database\Query\Grammars\MySqlGrammar;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\ModulFixtures as F;

/**
 * Inti tombol ON/OFF modul: App\Support\FiturModul. Bawaan aktif, atur() langsung terbaca, cache menyimpan nilai false
 * dengan benar, modul tak dikenal melempar exception tanpa pernah membentuk kunci cache dari masukan pengguna.
 * (Dokumen TUGAS-DEVELOPER-TOGGLE-FITUR-SURAT.md bagian 3 butir 1, 8, 11; keputusan K7.)
 */
beforeEach(function () {
    $this->superAdmin = F::superAdmin();
});

/** Hitung kueri ke tabel settings selama $kerjakan berjalan. */
function fmKueriSettings(Closure $kerjakan): int
{
    $jumlah = 0;
    DB::listen(function ($kueri) use (&$jumlah) {
        if (preg_match('/[`"\[]settings[`"\]]/', $kueri->sql) === 1) {
            $jumlah++;
        }
    });

    $kerjakan();

    return $jumlah;
}

test('butir 1: tanpa pengaturan tersimpan modul aktif dan tidak ada baris yang ditulis', function () {
    expect(Setting::count())->toBe(0)
        ->and(FiturModul::aktif(FiturModul::SURAT))->toBeTrue()
        ->and(Setting::count())->toBe(0);
});

test('butir 8: atur() langsung terbaca aktif() tanpa menunggu, bolak-balik', function () {
    expect(FiturModul::aktif('surat'))->toBeTrue(); // mengisi cache dengan true

    expect(FiturModul::atur('surat', false, $this->superAdmin, 'Pindah ke Portal'))->toBeTrue();
    expect(FiturModul::aktif('surat'))->toBeFalse();

    expect(FiturModul::atur('surat', true, $this->superAdmin))->toBeTrue();
    expect(FiturModul::aktif('surat'))->toBeTrue();
});

test('K7: nilai false (nonaktif) tersimpan di cache sebagai false dan terbaca tanpa kueri, bukan dianggap miss', function () {
    FiturModul::atur('surat', false, $this->superAdmin, 'Uji');

    expect(FiturModul::aktif('surat'))->toBeFalse(); // pengisian cache
    expect(Cache::has(FiturModul::kunciCache('surat')))->toBeTrue()
        ->and(Cache::get(FiturModul::kunciCache('surat')))->toBeFalse();

    $kueri = fmKueriSettings(function () {
        expect(FiturModul::aktif('surat'))->toBeFalse()
            ->and(FiturModul::aktif('surat'))->toBeFalse();
    });
    expect($kueri)->toBe(0);
});

test('K7: nilai true juga dibaca dari cache pada panggilan kedua (nol kueri settings)', function () {
    expect(FiturModul::aktif('surat'))->toBeTrue();

    expect(fmKueriSettings(fn () => FiturModul::aktif('surat')))->toBe(0);
});

test('atur() menyimpan kunci fitur_{modul}_aktif (boolean 1/0), diubah_oleh, dan diubah_at', function () {
    FiturModul::atur('surat', false, $this->superAdmin, 'Uji');

    $aktif = Setting::where('key', 'fitur_surat_aktif')->firstOrFail();
    expect($aktif->value)->toBe('0')->and($aktif->type)->toBe('boolean');

    expect(Setting::getValue('fitur_surat_diubah_oleh'))->toBe((string) $this->superAdmin->id)
        ->and(Carbon\Carbon::parse(Setting::getValue('fitur_surat_diubah_at')))->toBeInstanceOf(Carbon\Carbon::class);

    FiturModul::atur('surat', true, $this->superAdmin);
    expect(Setting::getValue('fitur_surat_aktif'))->toBe('1');
});

test('info(): aktif, tanggal berbahasa Indonesia, dan nama pelaku', function () {
    Illuminate\Support\Carbon::setTestNow(Illuminate\Support\Carbon::parse('2026-12-14 09:30:00', 'Asia/Jakarta'));

    $sebelum = FiturModul::info('surat');
    expect($sebelum)->toMatchArray(['aktif' => true, 'diubah_at' => null, 'diubah_at_teks' => null, 'diubah_oleh' => null]);

    FiturModul::atur('surat', false, $this->superAdmin, 'Uji');
    $info = FiturModul::info('surat');

    expect($info['aktif'])->toBeFalse()
        ->and($info['diubah_at_teks'])->toBe('14 Desember 2026')
        ->and($info['diubah_oleh'])->toBe(F::NAMA_SUPER_ADMIN)
        ->and($info['diubah_at']->toDateString())->toBe('2026-12-14');

    Illuminate\Support\Carbon::setTestNow();
});

test('info(): nama pelaku null bila akunnya sudah dihapus (banner memakai "super-admin")', function () {
    FiturModul::atur('surat', false, $this->superAdmin, 'Uji');
    // Hapus langsung agar urutan FK tidak jadi soal: yang diuji hanya pembacaan nama.
    DB::table('users')->where('id', $this->superAdmin->id)->delete();

    expect(FiturModul::info('surat'))->toMatchArray(['aktif' => false, 'diubah_oleh' => null]);
});

test('atur() idempoten: keadaan yang sama tidak menggeser "sejak", tidak menulis ulang, tidak mencatat log', function () {
    expect(FiturModul::atur('surat', true, $this->superAdmin))->toBeFalse() // sudah aktif (bawaan)
        ->and(Setting::count())->toBe(0);

    FiturModul::atur('surat', false, $this->superAdmin, 'Pertama');
    $at = Setting::getValue('fitur_surat_diubah_at');
    $log = Activity::where('event', 'fitur_modul_diubah')->count();

    $lain = F::superAdmin();
    $this->travel(2)->hours();
    expect(FiturModul::atur('surat', false, $lain, 'Kedua'))->toBeFalse();

    expect(Setting::getValue('fitur_surat_diubah_at'))->toBe($at)
        ->and(Setting::getValue('fitur_surat_diubah_oleh'))->toBe((string) $this->superAdmin->id)
        ->and(Activity::where('event', 'fitur_modul_diubah')->count())->toBe($log);
});

test('butir 11: modul tak dikenal melempar InvalidArgumentException di semua pintu, tanpa membentuk kunci cache', function (string $modul) {
    $pintu = [
        'aktif' => fn () => FiturModul::aktif($modul),
        'atur' => fn () => FiturModul::atur($modul, false, $this->superAdmin),
        'info' => fn () => FiturModul::info($modul),
        'label' => fn () => FiturModul::label($modul),
        'kunciSetting' => fn () => FiturModul::kunciSetting($modul),
        'kunciCache' => fn () => FiturModul::kunciCache($modul),
    ];

    foreach ($pintu as $nama => $panggil) {
        expect($panggil)->toThrow(InvalidArgumentException::class, 'Modul fitur tidak dikenal');
    }

    expect(FiturModul::dikenal($modul))->toBeFalse()
        ->and(Cache::has("fitur_modul:{$modul}"))->toBeFalse()
        ->and(Setting::count())->toBe(0);
})->with(['tidak-ada', 'SURAT', 'surat ', '', 'surat:../../x']);

test('DAFTAR: setiap modul punya label dan deskripsi (bentuk kunci => [label, deskripsi, keterangan opsional])', function () {
    expect(FiturModul::DAFTAR)->toHaveKey('surat');

    foreach (FiturModul::DAFTAR as $kunci => $entri) {
        expect($entri[0])->toBeString()->not->toBe('')
            ->and($entri[1])->toBeString()->not->toBe('')
            ->and(count($entri))->toBeLessThanOrEqual(3)
            ->and(FiturModul::label($kunci))->toBe($entri[0])
            ->and(FiturModul::deskripsi($kunci))->toBe($entri[1]);
    }

    expect(FiturModul::DAFTAR['surat'][0])->toBe('Surat Digital');
});

test('K6: pesan penolakan dibuat generik dari label, dengan keterangan tambahan hanya untuk halaman', function () {
    expect(FiturModul::pesanNonaktif('surat'))->toBe(F::PESAN_JSON)
        ->and(FiturModul::pesanNonaktifHalaman('surat'))->toBe(F::PESAN_HALAMAN);
});

test('nilai tersimpan yang tak jelas bermakna aktif (bawaan); hanya nilai yang jelas "mati" menonaktifkan', function (?string $nilai, bool $diharapkan) {
    Setting::updateOrCreate(['key' => 'fitur_surat_aktif'], ['value' => $nilai, 'type' => 'boolean']);
    Cache::forget('fitur_modul:surat');

    expect(FiturModul::aktif('surat'))->toBe($diharapkan)
        ->and(FiturModul::info('surat')['aktif'])->toBe($diharapkan);
})->with([
    '1' => ['1', true],
    '0' => ['0', false],
    'false' => ['false', false],
    'off' => ['off', false],
    'null' => [null, true],
    'kosong' => ['', true],
    'sampah' => ['abc', true],
]);

test('hanya super-admin yang bisa mengubah lewat halaman, tetapi atur() sendiri menerima User mana pun (pagar ada di route)', function () {
    // Penegasan batas tanggung jawab: FiturModul tidak memeriksa peran; route admin.modul.* yang menjaganya.
    $admin = F::admin();

    expect(FiturModul::atur('surat', false, $admin, 'Uji'))->toBeTrue()
        ->and(Setting::getValue('fitur_surat_diubah_oleh'))->toBe((string) $admin->id)
        ->and($admin)->toBeInstanceOf(User::class);
});

/**
 * Pembaca yang cache-miss membaca database, lalu menulis cache. Bila atur() commit di antara kedua langkah itu, tulisan
 * lama menimpa cache yang baru dilupakan: cache usang selamanya (rememberForever tanpa TTL). Di sini balapan dibuat
 * deterministik: atur() dijalankan tepat sesudah SELECT pembaca selesai dan sebelum pembaca menulis cache.
 */
function fmBalapanPembacaDenganAtur(User $pelaku, bool $aktifBaru): void
{
    $sudah = false;

    DB::listen(function ($kueri) use (&$sudah, $pelaku, $aktifBaru) {
        if (! $sudah && preg_match('/[`"\[]settings[`"\]]/', $kueri->sql) === 1) {
            $sudah = true;
            FiturModul::atur('surat', $aktifBaru, $pelaku, 'Balapan');
        }
    });

    FiturModul::aktif('surat');
}

test('AKS-1: pembaca yang membaca database sebelum atur() commit tidak meninggalkan cache usang (mati)', function () {
    fmBalapanPembacaDenganAtur($this->superAdmin, false);

    expect(Setting::getValue('fitur_surat_aktif'))->toBe('0')
        ->and(Cache::get(FiturModul::kunciCache('surat')))->not->toBeTrue()
        ->and(FiturModul::aktif('surat'))->toBeFalse()
        ->and(FiturModul::info('surat')['aktif'])->toBeFalse();
});

test('AKS-1: pembaca yang kalah balapan dengan atur() menyalakan kembali juga tidak meninggalkan cache usang (nyala)', function () {
    FiturModul::atur('surat', false, $this->superAdmin, 'Awal');
    Cache::forget(FiturModul::kunciCache('surat'));

    fmBalapanPembacaDenganAtur($this->superAdmin, true);

    expect(Setting::getValue('fitur_surat_aktif'))->toBe('1')
        ->and(Cache::get(FiturModul::kunciCache('surat')))->not->toBeFalse()
        ->and(FiturModul::aktif('surat'))->toBeTrue();
});

test('AKS-1: tanpa balapan, satu pengisian cache cukup dan nilai false/true terbaca dari cache sesudahnya', function (bool $aktif) {
    if (! $aktif) {
        FiturModul::atur('surat', false, $this->superAdmin, 'Uji');
    }
    Cache::forget(FiturModul::kunciCache('surat'));

    expect(FiturModul::aktif('surat'))->toBe($aktif)
        ->and(Cache::get(FiturModul::kunciCache('surat')))->toBe($aktif)
        ->and(fmKueriSettings(fn () => FiturModul::aktif('surat')))->toBe(0);
})->with([true, false]);

test('R-DOK-3: atur() yang tidak mengubah apa pun tetap memulihkan cache usang (Cache::forget eksplisit, bukan hanya event Setting)', function () {
    FiturModul::atur('surat', false, $this->superAdmin, 'Uji');

    // Cache usang: database berkata nonaktif, cache berkata aktif (mis. sisa balapan atau tulisan cache di luar aplikasi).
    Cache::forever(FiturModul::kunciCache('surat'), true);
    expect(FiturModul::aktif('surat'))->toBeTrue();

    // Status sudah sama: tidak ada baris Setting yang ditulis, jadi event model tidak ikut melupakan cache.
    expect(FiturModul::atur('surat', false, $this->superAdmin, 'Ulang'))->toBeFalse();

    expect(Cache::has(FiturModul::kunciCache('surat')))->toBeFalse()
        ->and(FiturModul::aktif('surat'))->toBeFalse();
});

/**
 * Menirukan atur() yang kalah balapan INSERT baris pertama: INSERT-nya ditolak batas unik pada kunci dan, seperti di
 * MariaDB dengan REPEATABLE READ, pembacaan ulang tidak melihat baris pemenang, jadi UniqueConstraintViolationException
 * lolos dari updateOrCreate. $kalahBerapaKali = berapa kali INSERT pertama atur() ditolak. $nilaiPemenang bukan null =
 * baris pemenang (nilai itu) muncul sesudah transaksi yang kalah dibatalkan, jadi hanya terlihat oleh transaksi ulang.
 */
function fmKalahBalapanInsert(int $kalahBerapaKali, ?string $nilaiPemenang = null): void
{
    $kalah = 0;

    Setting::creating(function (Setting $baris) use (&$kalah, $kalahBerapaKali) {
        if ($baris->key === 'fitur_surat_aktif' && $kalah < $kalahBerapaKali) {
            $kalah++;

            throw new UniqueConstraintViolationException(DB::getDefaultConnection(), 'insert into "settings"', [], new PDOException('UNIQUE constraint failed: settings.key'));
        }
    });

    if ($nilaiPemenang !== null) {
        $sudah = false;
        $dasar = DB::transactionLevel();

        // Hanya saat transaksi atur() itu sendiri batal (level kembali ke dasar), bukan savepoint create() di dalamnya.
        Event::listen(TransactionRolledBack::class, function () use (&$sudah, $dasar, $nilaiPemenang) {
            if ($sudah || DB::transactionLevel() !== $dasar) {
                return;
            }
            $sudah = true;

            $waktu = now()->toDateTimeString();
            foreach (['fitur_surat_aktif' => [$nilaiPemenang, 'boolean'], 'fitur_surat_diubah_oleh' => ['1', 'integer'], 'fitur_surat_diubah_at' => [now()->toIso8601String(), 'text']] as $kunci => [$nilai, $tipe]) {
                DB::table('settings')->insert(['key' => $kunci, 'value' => $nilai, 'type' => $tipe, 'created_at' => $waktu, 'updated_at' => $waktu]);
            }
        });
    }
}

test('AKS-2: atur() yang kalah balapan INSERT baris pertama mengulang transaksinya sekali, bukan 500', function () {
    fmKalahBalapanInsert(1);

    expect(FiturModul::atur('surat', false, $this->superAdmin, 'Kalah balapan'))->toBeTrue()
        ->and(Setting::getValue('fitur_surat_aktif'))->toBe('0')
        ->and(Setting::where('key', 'fitur_surat_aktif')->count())->toBe(1)
        ->and(Activity::where('event', 'fitur_modul_diubah')->count())->toBe(1)
        ->and(FiturModul::aktif('surat'))->toBeFalse();
});

test('AKS-2: bila pemenang sudah mematikan, atur() yang kalah melihatnya pada ulangan, tidak mengubah dan tidak mencatat log kedua', function () {
    fmKalahBalapanInsert(1, '0');

    expect(FiturModul::atur('surat', false, $this->superAdmin, 'Kalah balapan'))->toBeFalse()
        ->and(Setting::getValue('fitur_surat_aktif'))->toBe('0')
        ->and(Setting::where('key', 'fitur_surat_aktif')->count())->toBe(1)
        ->and(Activity::where('event', 'fitur_modul_diubah')->count())->toBe(0)
        ->and(FiturModul::aktif('surat'))->toBeFalse();
});

test('AKS-2: kalah balapan dua kali berturut-turut adalah galat sungguhan, tidak diulang tanpa batas', function () {
    fmKalahBalapanInsert(2);

    expect(fn () => FiturModul::atur('surat', false, $this->superAdmin, 'Kalah terus'))->toThrow(UniqueConstraintViolationException::class);

    expect(Setting::where('key', 'like', 'fitur_%')->count())->toBe(0)
        ->and(FiturModul::aktif('surat'))->toBeTrue();
});

test('AKS-2: galat lain saat menulis tidak ikut ditelan oleh ulangan balapan', function () {
    // Hanya sekali: ulangan yang menelan galat apa pun akan lolos pada percobaan kedua dan tes ini merah.
    $sudah = false;
    Setting::creating(function () use (&$sudah) {
        if (! $sudah) {
            $sudah = true;

            throw new RuntimeException('disk penuh');
        }
    });

    expect(fn () => FiturModul::atur('surat', false, $this->superAdmin, 'Uji'))->toThrow(RuntimeException::class, 'disk penuh');

    expect(Setting::where('key', 'like', 'fitur_%')->count())->toBe(0)
        ->and(Activity::where('event', 'fitur_modul_diubah')->count())->toBe(0);
});

test('AKS-2: pembacaan status di dalam atur() terkunci (FOR UPDATE) supaya atur() serentak bergiliran; aktif() tidak mengunci', function () {
    // SQLite mengabaikan FOR UPDATE, jadi SQL diperiksa dengan tata bahasa MySQL/MariaDB (produksi) lewat pretend: tidak dieksekusi.
    DB::connection()->setQueryGrammar((new MySqlGrammar)->setConnection(DB::connection()));

    $atur = collect(DB::pretend(fn () => FiturModul::atur('surat', false, $this->superAdmin, 'Uji')))->pluck('query');
    expect($atur->first())->toBe("select `value` from `settings` where `key` = 'fitur_surat_aktif' limit 1 for update");

    $aktif = collect(DB::pretend(fn () => FiturModul::aktif('surat')))->pluck('query');
    expect($aktif)->not->toBeEmpty()
        ->and($aktif->filter(fn ($sql) => str_contains($sql, 'for update')))->toBeEmpty();
});

test('R-DOK-4: atur() memangkas spasi di alasan sendiri (jalur tinker/command tanpa TrimStrings); alasan kosong atau spasi saja = null', function () {
    FiturModul::atur('surat', false, $this->superAdmin, "  Pindah ke Portal \n");
    FiturModul::atur('surat', true, $this->superAdmin, " \t ");

    $log = Activity::where('event', 'fitur_modul_diubah')->orderBy('id')->get();

    expect($log)->toHaveCount(2)
        ->and($log[0]->properties['alasan'])->toBe('Pindah ke Portal')
        ->and($log[1]->properties['alasan'])->toBeNull();
});

test('R-DOK-4: pelaku eksplisit tercatat sebagai causer, bukan user yang kebetulan login dan bukan kosong (tinker/command)', function () {
    // Tanpa siapa pun login (tinker, command): causer tetap pelaku yang diberikan.
    expect(auth()->check())->toBeFalse();
    FiturModul::atur('surat', false, $this->superAdmin, 'Dari tinker');

    $tanpaLogin = Activity::where('event', 'fitur_modul_diubah')->latest('id')->firstOrFail();
    expect($tanpaLogin->causer_id)->toBe($this->superAdmin->id)
        ->and($tanpaLogin->causer_type)->toBe(User::class);

    // Ada yang login (admin lain): causer tetap pelaku yang diberikan, bukan yang login.
    $lain = F::admin();
    $this->actingAs($lain);
    FiturModul::atur('surat', true, $this->superAdmin, 'Dari kode lain');

    $denganLogin = Activity::where('event', 'fitur_modul_diubah')->latest('id')->firstOrFail();
    expect($denganLogin->causer_id)->toBe($this->superAdmin->id)->not->toBe($lain->id);
});
