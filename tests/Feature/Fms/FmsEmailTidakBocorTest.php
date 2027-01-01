<?php

use App\Models\FmsOutbox;
use App\Services\Fms\FmsAlasan;
use App\Services\Fms\FmsBackoff;
use App\Services\Fms\FmsPenanganan;
use App\Services\Fms\FmsPenangananDitolak;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\TestHandler;
use Spatie\Activitylog\Models\Activity;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Exception\RfcComplianceException;
use Tests\Support\FmsFixtures as FX;
use Tests\Support\PembayaranFixtures as F;

/**
 * Tes penjaga keputusan pemilik R-3 (22 Des 2026): alamat email peserta TIDAK BOLEH tertulis utuh oleh kode FMS ke
 * activity_log (tabel Log Aktivitas; repo ini tidak punya tabel audit_logs, AuditLog::record menulis ke activity_log),
 * fms_outbox_percobaan, kolom teks fms_outbox, maupun log aplikasi (laravel.log).
 *
 * Caranya: satu alamat unik dipasang di data peserta, lalu SEMUA aksi admin FMS (kirim ulang, bangun ulang, kirim ulang
 * email, tandai ditangani manual, perbaiki email) dan SEMUA pengirim (sinkron, status, email, pencocok, pemangkas) dijalankan
 * melewati jalur sukses maupun jalur gagal yang pesan galatnya SENGAJA memuat alamat itu (balasan galat FMS, jaringan putus,
 * penolakan SMTP, pelanggaran RFC, galat program tak terduga). Sesudahnya seluruh baris di tempat-tempat di atas diserialisasi
 * dan dicari alamat utuh, versi huruf besar, versi URL-encoded, dan bagian lokalnya. Payload beku outbox sengaja tidak
 * diperiksa: ia memang memuat data peserta sampai dikosongkan fms:prune (itu urusan retensi, bukan log).
 *
 * KOLOM YANG DITIMPA: activity_log dan fms_outbox_percobaan hanya bertambah, jadi cukup dibaca di akhir. Kolom teks fms_outbox
 * (email_pesan_terakhir, pesan_terakhir, alasan, ...) ditimpa langkah berikutnya (SENT mengosongkannya, tandai ditangani manual
 * atau kirim ulang email menimpanya), sehingga kebocoran di sana hilang sebelum diperiksa bila keadaan akhir saja yang dibaca.
 * Karena itu tiap kolom teks dipotret SETELAH SETIAP langkah (bcPotret) dan semua potret ikut dicari.
 */
const BC_EMAIL = 'rahasia.unik.77@contoh-peserta.test';

const BC_EMAIL_BARU = 'pengganti.unik.88@contoh-peserta.test';

/** Penampung pesan penolakan yang sampai ke admin (juga tidak boleh memuat alamat). */
class BcCatatan
{
    /** @var list<string> */
    public static array $ditolak = [];

    /** Potret kolom teks fms_outbox sesudah tiap langkah (kolom ini ditimpa langkah berikutnya). @var list<string> */
    public static array $potret = [];
}

/** Model log yang menunjuk tabel yang tidak ada: INSERT-nya selalu gagal tanpa DDL (DDL di MySQL/MariaDB meng-commit transaksi tes). */
class BcActivityTabelHilang extends Activity
{
    protected $table = 'activity_log_hilang';
}

/** Transport yang selalu melempar galat yang diatur tes (pesannya memuat alamat, seperti server SMTP sungguhan). */
class BcTransportMelempar extends AbstractTransport
{
    public static ?Throwable $galat = null;

    protected function doSend(SentMessage $message): void
    {
        throw self::$galat ?? new TransportException('tidak diatur');
    }

    public function __toString(): string
    {
        return 'bc-melempar://uji';
    }
}

beforeEach(function () {
    F::siapkanPeran();
    Cache::flush();
    config(['midtrans.server_key' => 'SB-Mid-server-TEST']);
    app()->instance(FmsBackoff::class, new FmsBackoff(fn () => 0.5));
    $this->travelTo(Carbon::parse('2026-12-08 10:00:00', 'Asia/Jakarta'));
    $this->admin = F::admin();
    $this->superAdmin = F::superAdmin();

    BcCatatan::$ditolak = [];
    BcCatatan::$potret = [];
    $this->log = new TestHandler;
    Log::getLogger()->pushHandler($this->log);
});

function bcSegar(FmsOutbox $baris): FmsOutbox
{
    return FmsOutbox::query()->findOrFail($baris->id);
}

function bcLayanan(): FmsPenanganan
{
    return app(FmsPenanganan::class);
}

/** Jalankan aksi admin; penolakan bisnis dicatat (pesannya dilihat admin) dan tidak menghentikan skenario. */
function bcCoba(Closure $aksi): void
{
    try {
        $aksi();
    } catch (FmsPenangananDitolak $e) {
        BcCatatan::$ditolak[] = $e->getMessage();
    }

    bcPotret();
}

/**
 * Potret seluruh kolom fms_outbox kecuali payload (data peserta yang memang dibekukan) dan catatan_penanganan (alasan ketikan
 * admin; hanya Activity Log yang menyamarkannya). Dipanggil sesudah SETIAP langkah karena kolom teksnya ditimpa langkah berikutnya.
 */
function bcPotret(): void
{
    BcCatatan::$potret[] = mb_strtolower((string) json_encode(
        DB::table('fms_outbox')->get()->map(fn ($b) => collect((array) $b)->except(['payload', 'catatan_penanganan']))->all(),
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE,
    ));
}

/** Jalankan command Artisan FMS lalu potret kolom fms_outbox. */
function bcArtisan(string $command): void
{
    Artisan::call($command);
    bcPotret();
}

function bcMaju(int $menit): void
{
    test()->travelTo(now()->addMinutes($menit));
    // Sirkuit pemutus (di cache) tidak boleh menahan putaran berikutnya hanya karena satu gangguan buatan.
    Cache::flush();
}

/** Balasan galat FMS yang pesan bebasnya memuat alamat peserta. */
function bcGalatFms(int $status, string $kode, ?string $reason = null): array
{
    $galat = ['code' => $kode, 'message' => 'Pelanggan '.BC_EMAIL.' bermasalah', 'fieldErrors' => ['participant.email' => ['Email '.BC_EMAIL.' tidak sah']]];

    if ($reason !== null) {
        $galat['reason'] = $reason;
    }

    return [$status, ['error' => $galat], ['X-Request-Id' => 'req-bc-1']];
}

/** Pasang pengirim email yang selalu melempar $galat; null = kembali ke pengirim bawaan tes (array). */
function bcSmtp(?Throwable $galat): void
{
    BcTransportMelempar::$galat = $galat;
    Mail::extend('bc-melempar', fn () => new BcTransportMelempar);
    config(['mail.mailers.bc-melempar' => ['transport' => 'bc-melempar'], 'mail.default' => $galat === null ? 'array' : 'bc-melempar']);
}

function bcKirimOutbox(): void
{
    bcArtisan('fms:kirim-outbox');
}

function bcKirimEmail(): void
{
    bcArtisan('fms:kirim-email');
}

/** Semua catatan log aplikasi yang tertangkap, termasuk pesan dan jejak tumpukan dari exception yang dilaporkan. */
function bcTeksLog(TestHandler $log): string
{
    $format = new LineFormatter(null, null, true, true);
    $format->includeStacktraces(true);

    return implode("\n", array_map(fn ($catatan) => $format->format($catatan), $log->getRecords()));
}

/**
 * Seluruh tempat yang tidak boleh memuat alamat utuh, sebagai teks huruf kecil per tempat. fms_outbox tanpa payload (data
 * peserta yang dibekukan untuk dikirim) dan tanpa catatan_penanganan (alasan ketikan admin; hanya Activity Log yang menyamarkannya).
 *
 * @return array<string, string>
 */
function bcKorpus(TestHandler $log): array
{
    $teks = fn ($data): string => mb_strtolower((string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));

    return [
        'activity_log' => $teks(DB::table('activity_log')->get()->all()),
        'fms_outbox_percobaan' => $teks(DB::table('fms_outbox_percobaan')->get()->all()),
        'fms_outbox (selain payload dan catatan_penanganan)' => $teks(DB::table('fms_outbox')->get()->map(fn ($b) => collect((array) $b)->except(['payload', 'catatan_penanganan']))->all()),
        'fms_outbox (potret kolom teks sesudah tiap langkah)' => implode("\n", BcCatatan::$potret),
        'laravel.log' => mb_strtolower(bcTeksLog($log)),
        'pesan penolakan ke admin' => $teks(BcCatatan::$ditolak),
    ];
}

/**
 * Alamat utuh (huruf kecil), versi URL-encoded, dan bagian lokalnya untuk tiap alamat; huruf besar tercakup karena korpus
 * dikecilkan lebih dulu.
 *
 * @return list<string>
 */
function bcJarum(string ...$alamat): array
{
    $jarum = [];

    foreach ($alamat as $email) {
        $kecil = mb_strtolower($email);
        array_push($jarum, $kecil, rawurlencode($kecil), urlencode($kecil), explode('@', $kecil)[0]);
    }

    return array_values(array_unique($jarum));
}

/**
 * Temuan kebocoran: pasangan "tempat: jarum" yang ada. Kosong = bersih.
 *
 * @param  array<string, string>  $korpus
 * @param  list<string>  $jarum
 * @return list<string>
 */
function bcTemuan(array $korpus, array $jarum): array
{
    $temuan = [];

    foreach ($korpus as $tempat => $teks) {
        foreach ($jarum as $j) {
            if (str_contains($teks, $j)) {
                $temuan[] = $tempat.' memuat "'.$j.'"';
            }
        }
    }

    return $temuan;
}

it('alur sinkron: semua aksi admin dan pengirim, di jalur sukses dan gagal, tidak menulis alamat utuh ke log atau riwayat', function () {
    $baris = FX::outboxSiap('FULL', ['email' => BC_EMAIL]);

    // 1. FMS menolak permanen; pesan bebasnya memuat alamat.
    FX::palsukan([bcGalatFms(409, 'CONFLICT', 'BOOKS_CLOSED')]);
    bcKirimOutbox();
    expect(bcSegar($baris)->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN);

    // 2. Admin mengirim ulang; jaringan putus dan pesan galatnya memuat alamat.
    bcCoba(fn () => bcLayanan()->kirimUlang(bcSegar($baris), $this->admin));
    FX::palsukan([new ConnectionException('cURL error 28: gagal menghubungi layanan untuk '.BC_EMAIL)]);
    bcKirimOutbox();
    expect(bcSegar($baris)->status_sinkron)->toBe(FmsOutbox::FAILED_RETRYABLE);

    // 3. Galat program tak terduga yang pesannya memuat alamat (bukan galat jaringan).
    bcMaju(10);
    FX::palsukan([new RuntimeException('Kolom tak terduga berisi '.BC_EMAIL)]);
    bcKirimOutbox();
    // Sejak eskalasi galat program (R-8, F-2) galat pertama membawa penanda hitungan beruntun (GALAT_PROGRAM_1), bukan lagi GALAT_PROGRAM polos.
    expect(bcSegar($baris)->alasan)->toBe(FmsAlasan::galatProgramKe(1));

    // 4. Status: FMS menjawab galat berpesan alamat, lalu jaringan putus.
    bcMaju(10);
    FX::palsukan([bcGalatFms(409, 'CONFLICT', 'BOOKS_CLOSED')]);
    bcKirimOutbox();
    expect(bcSegar($baris)->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN);
    bcMaju(60 * 24);
    FX::palsukan([bcGalatFms(500, 'INTERNAL_ERROR')]);
    bcArtisan('fms:periksa-status');
    bcMaju(60 * 24);
    FX::palsukan([new ConnectionException('cURL error 6: tidak dapat menemukan '.BC_EMAIL)]);
    bcArtisan('fms:periksa-status');
    // Galat program tak terduga (bukan jaringan) di pemeriksa status, yang pesannya memuat alamat: hanya nama kelasnya yang boleh dilaporkan.
    bcMaju(60 * 24);
    FX::palsukan([new RuntimeException('Galat tak terduga pemeriksa status untuk '.BC_EMAIL)]);
    bcArtisan('fms:periksa-status');

    // 5. Super-admin: bangun ulang, perbaiki email (sah dan tidak sah), lalu tandai ditangani manual dengan alasan berisi alamat.
    bcMaju(10);
    bcCoba(fn () => bcLayanan()->bangunUlangDanKirim(bcSegar($baris), $this->superAdmin));
    FX::palsukan([bcGalatFms(409, 'CONFLICT', 'BOOKS_CLOSED')]);
    bcKirimOutbox();
    bcCoba(fn () => bcLayanan()->perbaikiEmail(bcSegar($baris), $this->superAdmin, 'bukan email '.BC_EMAIL));
    bcCoba(fn () => bcLayanan()->perbaikiEmail(bcSegar($baris), $this->admin, BC_EMAIL_BARU));
    bcCoba(fn () => bcLayanan()->perbaikiEmail(bcSegar($baris), $this->superAdmin, BC_EMAIL_BARU));
    bcCoba(fn () => bcLayanan()->tandaiSelesai(bcSegar($baris), $this->superAdmin, 'Finance mencatat manual atas nama '.BC_EMAIL.' (sebelumnya '.BC_EMAIL_BARU.').'));
    bcCoba(fn () => bcLayanan()->kirimUlang(bcSegar($baris), $this->admin));
    expect(bcSegar($baris)->status_sinkron)->toBe(FmsOutbox::DISMISSED);

    // 6. Pekerja lain yang menyentuh baris yang sama.
    bcArtisan('fms:cocokkan-outbox');
    bcArtisan('fms:prune');

    $korpus = bcKorpus($this->log);

    expect(bcTemuan($korpus, bcJarum(BC_EMAIL, BC_EMAIL_BARU)))->toBe([]);

    // Kontrol positif: skenarionya benar-benar menjalankan tindakan admin, menulis riwayat dan log, dan menyamarkan.
    expect(Activity::query()->whereIn('event', FmsPenanganan::EVENTS)->pluck('event')->unique()->sort()->values()->all())
        ->toContain(FmsPenanganan::EVENT_KIRIM_ULANG, FmsPenanganan::EVENT_PAYLOAD_DIBANGUN_ULANG, FmsPenanganan::EVENT_DITANDAI_SELESAI, FmsPenanganan::EVENT_EMAIL_PESERTA_DIPERBAIKI)
        ->and($korpus['activity_log'])->toContain('r***@contoh-peserta.test')->toContain('p***@contoh-peserta.test')
        ->and($korpus['fms_outbox_percobaan'])->toContain('"tipe":"post"')->toContain('"tipe":"ulang"')->toContain('"tipe":"status"')
        ->and($korpus['laravel.log'])->toContain('fms:')->toContain('runtimeexception')->toContain('galat program saat memeriksa status')
        ->and(BcCatatan::$ditolak)->not->toBeEmpty();
});

it('alur email: pengirim dan aksi email admin, termasuk penolakan SMTP, pelanggaran RFC, dan galat PDF, tidak menulis alamat utuh', function () {
    $baris = FX::outboxTerkirim('FULL', ['email' => BC_EMAIL]);
    expect($baris->status_email)->toBe(FmsOutbox::PENDING);

    // 1. SMTP menolak; pesan transport memuat alamat penerima.
    bcSmtp(new TransportException('Expected response code "250" but got code "550", with message "550 '.BC_EMAIL.' mailbox unavailable".'));
    FX::palsukan([FX::pdf()]);
    bcKirimEmail();
    expect(bcSegar($baris)->status_email)->toBe(FmsOutbox::FAILED_RETRYABLE);

    // 2. FMS membalas galat berpesan alamat saat PDF diminta.
    bcMaju(10);
    FX::palsukan([[404, ['error' => ['code' => 'NOT_FOUND', 'message' => 'Dokumen untuk '.BC_EMAIL.' belum ada']], ['X-Request-Id' => 'req-bc-2']]]);
    bcKirimEmail();

    // 3. Galat program tak terduga saat mengambil PDF.
    bcMaju(10);
    FX::palsukan([new RuntimeException('Galat tak terduga untuk '.BC_EMAIL)]);
    bcKirimEmail();

    // 4. Alamat ditolak aturan RFC pengirim email (permanen): NEEDS_ADMIN.
    bcMaju(10);
    bcSmtp(new RfcComplianceException('Email "'.BC_EMAIL.'" does not comply with addr-spec of RFC 2822.'));
    FX::palsukan([FX::pdf()]);
    bcKirimEmail();
    expect(bcSegar($baris)->status_email)->toBe(FmsOutbox::NEEDS_ADMIN);

    // 5. Admin memperbaiki email dan mengirim ulang; kali ini email terkirim lewat pengirim bawaan tes.
    bcSmtp(null);
    bcCoba(fn () => bcLayanan()->perbaikiEmail(bcSegar($baris), $this->superAdmin, BC_EMAIL_BARU));
    bcCoba(fn () => bcLayanan()->kirimUlangEmail(bcSegar($baris), $this->admin));
    FX::palsukan([FX::pdf()]);
    bcKirimEmail();
    expect(bcSegar($baris)->status_email)->toBe(FmsOutbox::SENT);

    // 6. Kirim ulang email yang sudah terkirim (tanpa lalu dengan konfirmasi), lalu macet lagi dan ditandai ditangani manual.
    bcCoba(fn () => bcLayanan()->kirimUlangEmail(bcSegar($baris), $this->admin));
    bcCoba(fn () => bcLayanan()->kirimUlangEmail(bcSegar($baris), $this->admin, true));
    bcSmtp(new RfcComplianceException('Email "'.BC_EMAIL_BARU.'" does not comply with addr-spec of RFC 2822.'));
    FX::palsukan([FX::pdf()]);
    bcKirimEmail();
    expect(bcSegar($baris)->status_email)->toBe(FmsOutbox::NEEDS_ADMIN);
    bcCoba(fn () => bcLayanan()->tandaiSelesai(bcSegar($baris), $this->superAdmin, 'Peserta minta dikirim manual ke '.BC_EMAIL_BARU));
    expect(bcSegar($baris)->status_email)->toBe(FmsOutbox::EMAIL_DILEWATI);

    $korpus = bcKorpus($this->log);

    expect(bcTemuan($korpus, bcJarum(BC_EMAIL, BC_EMAIL_BARU)))->toBe([]);

    expect(Activity::query()->whereIn('event', [FmsPenanganan::EVENT_EMAIL_DIKIRIM_ULANG, FmsPenanganan::EVENT_EMAIL_PESERTA_DIPERBAIKI, FmsPenanganan::EVENT_DITANDAI_SELESAI])->pluck('event')->unique()->count())->toBe(3)
        ->and($korpus['activity_log'])->toContain('r***@contoh-peserta.test')->toContain('p***@contoh-peserta.test')
        ->and($korpus['fms_outbox_percobaan'])->toContain('"tipe":"email"')->toContain('"tipe":"pdf"')
        ->and($korpus['laravel.log'])->toContain('transportexception')->toContain('runtimeexception');
});

it('lewat rute admin: pesan sukses, galat validasi, dan keluaran halaman Log Aktivitas tidak memuat alamat utuh', function () {
    $baris = FX::outboxSiap('FULL', ['email' => BC_EMAIL]);
    FX::palsukan([bcGalatFms(409, 'CONFLICT', 'BOOKS_CLOSED')]);
    bcKirimOutbox();

    $pesan = [];
    $kirim = function (string $aksi, array $isian, $pengguna) use ($baris, &$pesan) {
        $this->actingAs($pengguna)->post(route('admin.fms.'.$aksi, $baris), $isian + ['kembali' => 'detail', '_baris' => $baris->id]);
        // Yang dilihat admin: pesan sukses dan pesan galat (isian lama yang dikembalikan ke form bukan log dan tidak diperiksa).
        $galat = session('errors')?->getBag('default')->getMessages() ?? [];
        $pesan[] = [session('success'), $galat];
    };

    $kirim('kirim-ulang', [], $this->admin);
    FX::palsukan([bcGalatFms(409, 'CONFLICT', 'BOOKS_CLOSED')]);
    bcKirimOutbox();
    $kirim('bangun-ulang', [], $this->superAdmin);
    FX::palsukan([bcGalatFms(409, 'CONFLICT', 'BOOKS_CLOSED')]);
    bcKirimOutbox();
    $kirim('perbaiki-email', ['email' => 'bukan email '.BC_EMAIL], $this->superAdmin);
    $kirim('perbaiki-email', ['email' => BC_EMAIL_BARU], $this->superAdmin);
    $kirim('selesai', ['alasan' => 'Finance mencatat manual atas nama '.BC_EMAIL], $this->superAdmin);
    $kirim('email-ulang', ['konfirmasi' => 1], $this->admin);

    $halaman = $this->actingAs($this->superAdmin)->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'])
        ->get(route('admin.activity-log.index', ['draw' => 1, 'start' => 0, 'length' => 100]))->assertOk();

    $korpus = bcKorpus($this->log) + [
        'pesan sukses dan galat rute' => mb_strtolower((string) json_encode($pesan, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
        'halaman Log Aktivitas' => mb_strtolower($halaman->getContent()),
    ];

    expect(bcTemuan($korpus, bcJarum(BC_EMAIL, BC_EMAIL_BARU)))->toBe([])
        ->and($korpus['halaman Log Aktivitas'])->toContain('p***@contoh-peserta.test')
        ->and(Activity::query()->whereIn('event', FmsPenanganan::EVENTS)->count())->toBeGreaterThanOrEqual(4);
});

it('Activity Log gagal ditulis: laporan galatnya (SQL dan nilai bind) hanya memuat bentuk tersamar', function () {
    $baris = FX::outboxSiap('FULL', ['email' => BC_EMAIL]);
    FX::palsukan([bcGalatFms(409, 'CONFLICT', 'BOOKS_CLOSED')]);
    bcKirimOutbox();

    // Tabel log tidak ada: AuditLog::record gagal, melapor lewat report() (pesan QueryException memuat SQL beserta nilai bind), dan aksi lanjut.
    config(['activitylog.activity_model' => BcActivityTabelHilang::class]);
    bcCoba(fn () => bcLayanan()->perbaikiEmail(bcSegar($baris), $this->superAdmin, BC_EMAIL_BARU));
    bcCoba(fn () => bcLayanan()->tandaiSelesai(bcSegar($baris), $this->superAdmin, 'Dicatat manual untuk '.BC_EMAIL));
    config(['activitylog.activity_model' => Activity::class]);

    $teksLog = mb_strtolower(bcTeksLog($this->log));

    expect(DB::table('pesan_programs')->where('id', $baris->pesan_program_id)->value('email'))->toBe(BC_EMAIL_BARU)
        ->and($teksLog)->toContain('log aktivitas gagal ditulis')->toContain('activity_log_hilang')->toContain('email_baru')->toContain('p***@contoh-peserta.test')
        ->and(bcTemuan(['laravel.log' => $teksLog], bcJarum(BC_EMAIL, BC_EMAIL_BARU)))->toBe([]);
});

it('catatan_penanganan menyimpan alasan ketikan admin apa adanya, sedangkan Activity Log menyimpan versi tersamar', function () {
    $baris = FX::outboxSiap('FULL', ['email' => BC_EMAIL]);
    FX::palsukan([bcGalatFms(409, 'CONFLICT', 'BOOKS_CLOSED')]);
    bcKirimOutbox();

    bcLayanan()->tandaiSelesai(bcSegar($baris), $this->superAdmin, 'Finance mencatat manual atas nama '.BC_EMAIL.'.');
    $log = Activity::query()->where('event', FmsPenanganan::EVENT_DITANDAI_SELESAI)->sole();

    expect(bcSegar($baris)->catatan_penanganan)->toBe('Finance mencatat manual atas nama '.BC_EMAIL.'.')
        ->and($log->getExtraProperty('alasan'))->toBe('Finance mencatat manual atas nama r***@contoh-peserta.test.');
});

it('eskalasi galat program (R-8): tiga galat beruntun pada outbox dan pada email sampai NEEDS_ADMIN tanpa menulis alamat utuh', function () {
    $outbox = FX::outboxSiap('FULL', ['email' => BC_EMAIL]);

    foreach ([1, 2, 3] as $ke) {
        FX::palsukan([new RuntimeException('Kolom tak terduga berisi '.BC_EMAIL)]);
        bcKirimOutbox();
        bcMaju(10);
    }

    $akhirOutbox = bcSegar($outbox);
    expect($akhirOutbox->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN)
        ->and($akhirOutbox->alasan)->toBe(FmsAlasan::GALAT_PROGRAM);

    $email = FX::outboxTerkirim('FULL', ['email' => BC_EMAIL_BARU]);

    foreach ([1, 2, 3] as $ke) {
        FX::palsukan([new RuntimeException('Galat tak terduga untuk '.BC_EMAIL_BARU)]);
        bcKirimEmail();
        bcMaju(10);
    }

    $akhirEmail = bcSegar($email);
    expect($akhirEmail->status_email)->toBe(FmsOutbox::NEEDS_ADMIN)
        ->and($akhirEmail->email_pesan_terakhir)->toBe(FmsAlasan::PESAN_GALAT_PROGRAM_EMAIL);

    // Tindakan admin sesudah eskalasi (Kirim ulang mereset hitungan) juga tidak boleh membocorkan alamat.
    bcCoba(fn () => bcLayanan()->kirimUlang(bcSegar($outbox), $this->admin));
    bcCoba(fn () => bcLayanan()->kirimUlangEmail(bcSegar($email), $this->admin));

    $korpus = bcKorpus($this->log);

    expect(bcTemuan($korpus, bcJarum(BC_EMAIL, BC_EMAIL_BARU)))->toBe([])
        // Kontrol positif: galat programnya benar-benar tercatat di log (nama kelas saja) dan Kirim ulang tercatat di riwayat.
        ->and($korpus['laravel.log'])->toContain('galat program')->toContain('runtimeexception')
        ->and($korpus['fms_outbox_percobaan'])->toContain('"tipe":"ulang"');
});

it('isi email baru (F-3): invoice DP dengan tombol WhatsApp dan kwitansi tidak memuat alamat peserta di badan HTML, teks, maupun tautan', function () {
    config(['contact.whatsapp' => '6281200000000', 'contact.email' => 'info@example.test']);

    $dp = FX::outboxTerkirim('DP', ['email' => BC_EMAIL]);
    $lunas = FX::outboxTerkirim('FULL', ['email' => BC_EMAIL_BARU]);

    FX::palsukan([
        FX::pdf(),
        FX::pdf(['documentType' => 'KWITANSI', 'invoiceNumber' => '00458', 'paymentStatus' => 'PAID', 'filename' => 'Kwitansi_00458.pdf']),
    ]);
    bcKirimEmail();

    expect(bcSegar($dp)->status_email)->toBe(FmsOutbox::SENT)
        ->and(bcSegar($lunas)->status_email)->toBe(FmsOutbox::SENT);

    $terkirim = app('mail.manager')->mailer('array')->getSymfonyTransport()->messages();
    expect($terkirim)->toHaveCount(2);

    $badan = [];
    $adaWa = 0;

    foreach ($terkirim as $i => $kirim) {
        $pesan = $kirim->getOriginalMessage();
        $html = (string) $pesan->getHtmlBody();
        $teks = (string) $pesan->getTextBody();
        $adaWa += substr_count($html, 'wa.me') + substr_count($teks, 'wa.me');
        $badan['badan html #'.$i] = mb_strtolower($html.' '.rawurldecode($html));
        $badan['badan teks #'.$i] = mb_strtolower($teks.' '.rawurldecode($teks));
    }

    expect(bcTemuan($badan, bcJarum(BC_EMAIL, BC_EMAIL_BARU)))->toBe([])
        // Kontrol positif: tombol/tautan WhatsApp dari F-3 benar-benar ada di email yang diperiksa.
        ->and($adaWa)->toBeGreaterThan(0)
        ->and(implode(' ', $badan))->toContain('sisa pembayaran')->toContain('langkah berikutnya')
        ->and(bcTemuan(bcKorpus($this->log), bcJarum(BC_EMAIL, BC_EMAIL_BARU)))->toBe([]);
});

// ---------------------------------------------------------------------------------------------------------------------
// Penulisan database gagal pada aksi admin. QueryException (deadlock, lock wait timeout, koneksi putus) membawa SQL beserta NILAI BIND
// terisi di pesannya, dan penangan galat Laravel menulis pesan itu ke laravel.log: alamat baru, atau seluruh payload (nama, email,
// telepon) bila yang gagal penulisan payload. Aksi admin harus melempar ulang pengecualian tanpa SQL dan nilai bind.
// ---------------------------------------------------------------------------------------------------------------------

const BC_NAMA = 'Zaki Rahasia Pelanggan';

const BC_TELEPON = '081299887766';

/** Pasang kegagalan database pada pernyataan SQL yang cocok $pola, seperti deadlock sungguhan: QueryException bermuatan SQL dan nilai bind. */
function bcGagalkanSql(string $pola): void
{
    DB::beforeExecuting(function (string $sql, array $bind, $koneksi) use ($pola) {
        if (preg_match($pola, $sql) !== 1) {
            return;
        }

        $driver = new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction');
        $driver->errorInfo = ['40001', 1213, 'Deadlock found when trying to get lock; try restarting transaction'];

        throw new QueryException($koneksi->getName(), $sql, $bind, $driver);
    });
}

/** Jejak yang tidak boleh ada di laravel.log: alamat, nama, telepon, dan pesan QueryException ("(Connection: ..., SQL: update ...)" dengan nilai bind). */
function bcJejakBocorDb(string $teksLog): array
{
    return array_values(array_filter(
        [BC_EMAIL, BC_EMAIL_BARU, BC_NAMA, BC_TELEPON, 'update "', 'update `', '(connection: ', ', sql: '],
        fn (string $jarum) => str_contains($teksLog, mb_strtolower($jarum)),
    ));
}

/** Baris outbox NEEDS_ADMIN untuk pesanan peserta ber-nama dan ber-telepon unik. */
function bcBarisMacet(): FmsOutbox
{
    $baris = FX::outboxSiap('FULL', ['email' => BC_EMAIL, 'nama' => BC_NAMA, 'no_hp' => BC_TELEPON]);
    FX::palsukan([bcGalatFms(409, 'CONFLICT', 'BOOKS_CLOSED')]);
    bcKirimOutbox();
    expect(bcSegar($baris)->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN);

    return bcSegar($baris);
}

it('UPDATE pesan_programs gagal pada "Perbaiki email peserta": laravel.log tidak memuat alamat baru, SQL, atau nilai bind', function () {
    $baris = bcBarisMacet();
    bcGagalkanSql('/^update\s+[`"]pesan_programs[`"]/i');

    $this->actingAs($this->superAdmin)->post(route('admin.fms.perbaiki-email', $baris), ['email' => BC_EMAIL_BARU, 'kembali' => 'detail', '_baris' => $baris->id])
        ->assertStatus(500);

    $teksLog = mb_strtolower(bcTeksLog($this->log));

    expect(bcJejakBocorDb($teksLog))->toBe([])
        // Kontrol positif: galatnya tetap dilaporkan (jenis dan SQLSTATE saja), dan tidak ada yang tertulis setengah jalan.
        ->and($teksLog)->toContain('penulisan database gagal pada aksi admin')->toContain('sqlstate 40001')
        ->and(DB::table('pesan_programs')->where('id', $baris->pesan_program_id)->value('email'))->toBe(BC_EMAIL)
        ->and(Activity::query()->where('event', FmsPenanganan::EVENT_EMAIL_PESERTA_DIPERBAIKI)->count())->toBe(0);
});

it('UPDATE payload gagal pada "Bangun ulang & kirim": laravel.log tidak memuat payload (nama, email, telepon) maupun SQL dan nilai bind', function () {
    $baris = bcBarisMacet();
    bcGagalkanSql('/^update\s+[`"]fms_outbox[`"]\s+set\s.*[`"]payload[`"]/is');

    $this->actingAs($this->superAdmin)->post(route('admin.fms.bangun-ulang', $baris), ['kembali' => 'detail', '_baris' => $baris->id])
        ->assertStatus(500);

    $teksLog = mb_strtolower(bcTeksLog($this->log));

    expect(bcJejakBocorDb($teksLog))->toBe([])
        ->and($teksLog)->toContain('penulisan database gagal pada aksi admin')
        ->and(bcSegar($baris)->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN)
        ->and(bcSegar($baris)->resend_seq)->toBe($baris->resend_seq);
});

it('UPDATE payload gagal pada "Kirim ulang": laravel.log tidak memuat payload maupun SQL dan nilai bind', function () {
    $baris = bcBarisMacet();
    bcGagalkanSql('/^update\s+[`"]fms_outbox[`"]\s+set\s.*[`"]payload[`"]/is');

    $this->actingAs($this->admin)->post(route('admin.fms.kirim-ulang', $baris), ['kembali' => 'detail', '_baris' => $baris->id])
        ->assertStatus(500);

    $teksLog = mb_strtolower(bcTeksLog($this->log));

    expect(bcJejakBocorDb($teksLog))->toBe([])
        ->and($teksLog)->toContain('penulisan database gagal pada aksi admin');
});

it('UPDATE catatan_penanganan gagal pada "Tandai ditangani manual": laravel.log tidak memuat alasan ketikan admin yang berisi email', function () {
    $baris = bcBarisMacet();
    bcGagalkanSql('/^update\s+[`"]fms_outbox[`"]\s+set\s.*[`"]catatan_penanganan[`"]/is');

    $this->actingAs($this->superAdmin)->post(route('admin.fms.selesai', $baris), ['alasan' => 'Finance mencatat manual atas nama '.BC_EMAIL, 'kembali' => 'detail', '_baris' => $baris->id])
        ->assertStatus(500);

    $teksLog = mb_strtolower(bcTeksLog($this->log));

    expect(bcJejakBocorDb($teksLog))->toBe([])
        ->and($teksLog)->toContain('penulisan database gagal pada aksi admin')
        ->and(bcSegar($baris)->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN);
});

it('kegagalan database pada aksi admin tetap dilempar sebagai galat (bukan ditelan), tanpa pengecualian sebelumnya yang membawa SQL', function () {
    $baris = bcBarisMacet();
    bcGagalkanSql('/^update\s+[`"]pesan_programs[`"]/i');

    try {
        bcLayanan()->perbaikiEmail($baris, $this->superAdmin, BC_EMAIL_BARU);
        $dilempar = null;
    } catch (Throwable $e) {
        $dilempar = $e;
    }

    expect($dilempar)->toBeInstanceOf(RuntimeException::class)
        ->and($dilempar->getPrevious())->toBeNull()
        ->and($dilempar->getMessage())->not->toContain(BC_EMAIL_BARU)->not->toContain('update')
        // Jenisnya QueryException; DeadlockException bila transaksi bersarang (mis. tes MariaDB yang dibungkus transaksi).
        ->and($dilempar->getMessage())->toMatch('/\((QueryException|DeadlockException), SQLSTATE 40001\)/');
});
