<?php

use App\Http\Controllers\Admin\ActivityLogController;
use App\Mail\InvoicePesertaMail;
use App\Models\FmsOutbox;
use App\Models\FmsOutboxPercobaan;
use App\Models\User;
use App\Services\Fms\FmsBackoff;
use App\Services\Fms\FmsPenanganan;
use App\Services\Fms\FmsPenangananDitolak;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\FmsFixtures as FX;
use Tests\Support\PembayaranFixtures as F;

/**
 * Tindakan admin pada sinkron FMS (FmsPenanganan): Kirim ulang, Bangun ulang & kirim, Kirim ulang email, Tandai ditangani
 * manual. Yang dijaga: wewenang per peran (admin = kirim ulang dan kirim ulang email; super-admin = sisanya), aturan
 * keadaan baris, kunci idempotensi baru, penjaga email ganda, Activity Log terdaftar dan terisi, dan uang tidak tersentuh.
 * Tanpa jaringan nyata.
 */
beforeEach(function () {
    F::siapkanPeran();
    Cache::flush();
    config(['midtrans.server_key' => 'SB-Mid-server-TEST']);
    app()->instance(FmsBackoff::class, new FmsBackoff(fn () => 0.5));
    Mail::fake();
    $this->travelTo(Carbon::parse('2026-12-08 10:00:00', 'Asia/Jakarta'));
    $this->admin = F::admin();
    $this->superAdmin = F::superAdmin();
});

function panSegar(FmsOutbox $baris): FmsOutbox
{
    return FmsOutbox::query()->findOrFail($baris->id);
}

function panPenanganan(): FmsPenanganan
{
    return app(FmsPenanganan::class);
}

/** Pengguna tanpa wewenang admin (peran guest atau alumni). */
function panTamu(string $peran = 'guest'): User
{
    $user = User::factory()->create();
    $user->assignRole($peran);

    return $user;
}

/** Baris yang ditolak FMS permanen (NEEDS_ADMIN, payload beku ada). */
function panDitolak(array $atribut = []): FmsOutbox
{
    $baris = FX::outboxSiap('FULL', $atribut);
    FX::palsukan([FX::galat(409, 'CONFLICT', 'BOOKS_CLOSED')]);
    Artisan::call('fms:kirim-outbox');

    return panSegar($baris);
}

function panLog(string $event)
{
    return Activity::query()->where('event', $event)->get();
}

/** Aksi yang HARUS ditolak: kembalikan exception-nya. */
function panTolak(Closure $aksi): FmsPenangananDitolak
{
    try {
        $aksi();
    } catch (FmsPenangananDitolak $e) {
        return $e;
    }

    throw new PHPUnit\Framework\AssertionFailedError('Aksi seharusnya ditolak dengan FmsPenangananDitolak.');
}

// ---------------------------------------------------------------------------------------------------------------------
// Terdaftar
// ---------------------------------------------------------------------------------------------------------------------

it('semua event penanganan terdaftar di daftar event Activity Log dengan label Indonesia yang terbaca', function () {
    foreach (FmsPenanganan::EVENTS as $event) {
        expect(ActivityLogController::EVENTS)->toContain($event)->and(ActivityLogController::EVENT_LABEL)->toHaveKey($event);

        $label = ActivityLogController::EVENT_LABEL[$event];
        expect($label)->toBeString()->not->toContain('_')->not->toBe($event)
            ->and(mb_substr($label, 0, 1))->toBe(mb_strtoupper(mb_substr($label, 0, 1)));
    }
});

// ---------------------------------------------------------------------------------------------------------------------
// Wewenang
// ---------------------------------------------------------------------------------------------------------------------

it('wewenang per tindakan: admin dan super-admin untuk kirim ulang (dan email); super-admin saja untuk sisanya; tamu tidak ada', function () {
    $tamu = panTamu();
    $alumni = panTamu('alumni');

    expect(FmsPenanganan::bolehKirimUlang($this->admin))->toBeTrue()
        ->and(FmsPenanganan::bolehKirimUlangEmail($this->admin))->toBeTrue()
        ->and(FmsPenanganan::bolehBangunUlang($this->admin))->toBeFalse()
        ->and(FmsPenanganan::bolehTandaiSelesai($this->admin))->toBeFalse()
        ->and(FmsPenanganan::bolehPerbaikiEmail($this->admin))->toBeFalse()
        ->and(FmsPenanganan::bolehKirimUlang($this->superAdmin))->toBeTrue()
        ->and(FmsPenanganan::bolehBangunUlang($this->superAdmin))->toBeTrue()
        ->and(FmsPenanganan::bolehTandaiSelesai($this->superAdmin))->toBeTrue()
        ->and(FmsPenanganan::bolehPerbaikiEmail($this->superAdmin))->toBeTrue()
        ->and(FmsPenanganan::bolehKirimUlang($tamu))->toBeFalse()
        ->and(FmsPenanganan::bolehKirimUlangEmail($alumni))->toBeFalse()
        ->and(FmsPenanganan::bolehKirimUlang(null))->toBeFalse();
});

it('layanan memeriksa wewenang sendiri (403) dan tidak mengubah apa pun untuk peran yang tidak berhak', function () {
    $baris = panDitolak();
    $sebelum = DB::table('fms_outbox')->where('id', $baris->id)->first();

    $kasus = [
        'tamu: kirim ulang' => fn () => panPenanganan()->kirimUlang($baris, panTamu()),
        'tanpa pengguna: kirim ulang' => fn () => panPenanganan()->kirimUlang($baris, null),
        'admin: bangun ulang' => fn () => panPenanganan()->bangunUlangDanKirim($baris, $this->admin),
        'admin: tandai selesai' => fn () => panPenanganan()->tandaiSelesai($baris, $this->admin, 'Sudah dicatat manual oleh Finance'),
        'admin: perbaiki email' => fn () => panPenanganan()->perbaikiEmail($baris, $this->admin, 'baru@example.com'),
        'alumni: kirim ulang email' => fn () => panPenanganan()->kirimUlangEmail($baris, panTamu('alumni')),
    ];

    foreach ($kasus as $nama => $aksi) {
        expect(panTolak($aksi)->httpStatus)->toBe(403, $nama);
    }

    expect(DB::table('fms_outbox')->where('id', $baris->id)->first())->toEqual($sebelum);
    foreach (FmsPenanganan::EVENTS as $event) {
        expect(panLog($event))->toHaveCount(0);
    }
});

// ---------------------------------------------------------------------------------------------------------------------
// Kirim ulang / Bangun ulang
// ---------------------------------------------------------------------------------------------------------------------

it('kirim ulang oleh admin: kunci :r2, PENDING, badan beku sama; tercatat di Activity Log dan riwayat', function () {
    $baris = panDitolak();

    $hasil = panPenanganan()->kirimUlang($baris, $this->admin);
    $log = panLog(FmsPenanganan::EVENT_KIRIM_ULANG);

    expect($hasil->status_sinkron)->toBe(FmsOutbox::PENDING)
        ->and($hasil->idempotency_key)->toBe('wp:midtrans:'.$baris->order_uuid.':r2')
        ->and($hasil->payload)->toBe($baris->payload)
        ->and($log)->toHaveCount(1)
        ->and($log[0]->causer_id)->toBe($this->admin->id)
        ->and($log[0]->subject_id)->toBe($baris->id)
        ->and($log[0]->getExtraProperty('resend_seq'))->toBe(2)
        ->and($log[0]->getExtraProperty('alasan_sebelumnya'))->toBe('BOOKS_CLOSED')
        ->and($log[0]->getExtraProperty('dibangun_ulang'))->toBeFalse()
        ->and(FmsOutboxPercobaan::query()->where('tipe', 'ULANG')->sole()->oleh)->toBe($this->admin->id);
});

it('kirim ulang pada baris tanpa payload ditolak dengan petunjuk ke super-admin (admin tidak boleh membangun ulang lewat jalan belakang)', function () {
    $baris = FX::outboxSiap('FULL', ['email' => 'bukan-email']);

    expect($baris->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN)->and($baris->payload)->toBeNull();

    $e = panTolak(fn () => panPenanganan()->kirimUlang($baris, $this->admin));

    expect($e->getMessage())->toContain('Bangun ulang & kirim')
        ->and(panSegar($baris)->resend_seq)->toBe(1)
        ->and(panLog(FmsPenanganan::EVENT_KIRIM_ULANG))->toHaveCount(0);
});

it('kirim ulang pada status yang tidak mengizinkan (SENT, PENDING, DISMISSED) ditolak tanpa menaikkan kunci', function (string $status) {
    $baris = FX::outboxSiap('FULL');
    DB::table('fms_outbox')->where('id', $baris->id)->update(['status_sinkron' => $status]);

    $e = panTolak(fn () => panPenanganan()->kirimUlang(panSegar($baris), $this->admin));

    expect($e->httpStatus)->toBe(422)->and(panSegar($baris)->resend_seq)->toBe(1);
})->with([FmsOutbox::SENT, FmsOutbox::PENDING, FmsOutbox::DISMISSED]);

it('bangun ulang & kirim oleh super-admin: payload dibangun dari data terkini dengan kunci baru; tercatat sebagai event tersendiri', function () {
    $baris = panDitolak();
    DB::table('pesan_programs')->where('id', $baris->pesan_program_id)->update(['instansi' => 'PT Baru Sentosa']);

    $hasil = panPenanganan()->bangunUlangDanKirim($baris, $this->superAdmin);
    $log = panLog(FmsPenanganan::EVENT_PAYLOAD_DIBANGUN_ULANG);

    expect($hasil->status_sinkron)->toBe(FmsOutbox::PENDING)
        ->and($hasil->payload)->toContain('PT Baru Sentosa')->not->toBe($baris->payload)
        ->and($hasil->idempotency_key)->toBe('wp:midtrans:'.$baris->order_uuid.':r2')
        ->and($log)->toHaveCount(1)
        ->and($log[0]->getExtraProperty('dibangun_ulang'))->toBeTrue()
        ->and(panLog(FmsPenanganan::EVENT_KIRIM_ULANG))->toHaveCount(0);
});

it('bangun ulang yang datanya masih tidak sah: ditolak dengan alasan terbaru, kunci tidak terbuang, tanpa Activity Log', function () {
    $baris = panDitolak();
    DB::table('pesan_programs')->where('id', $baris->pesan_program_id)->update(['email' => 'masih-salah']);

    $e = panTolak(fn () => panPenanganan()->bangunUlangDanKirim($baris, $this->superAdmin));
    $segar = panSegar($baris);

    expect($e->getMessage())->toContain('Perbaiki')
        ->and($segar->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN)
        ->and($segar->alasan)->toBe('EMAIL_TIDAK_VALID')
        ->and($segar->resend_seq)->toBe(1)
        ->and(panLog(FmsPenanganan::EVENT_PAYLOAD_DIBANGUN_ULANG))->toHaveCount(0);
});

it('klik ganda kirim ulang: klik kedua ditolak dan kunci tidak naik dua kali', function () {
    $baris = panDitolak();

    panPenanganan()->kirimUlang($baris, $this->admin);
    $e = panTolak(fn () => panPenanganan()->kirimUlang($baris, $this->admin));

    expect($e->httpStatus)->toBe(422)->and(panSegar($baris)->resend_seq)->toBe(2)->and(panLog(FmsPenanganan::EVENT_KIRIM_ULANG))->toHaveCount(1);
});

// ---------------------------------------------------------------------------------------------------------------------
// Kirim ulang email
// ---------------------------------------------------------------------------------------------------------------------

it('kirim ulang email pada email yang macet: PENDING, percobaan dari nol, lalu dikirim fms:kirim-email; tercatat di Activity Log', function () {
    $baris = FX::outboxTerkirim('DP');
    DB::table('fms_outbox')->where('id', $baris->id)->update(['status_email' => FmsOutbox::NEEDS_ADMIN, 'email_percobaan' => 8, 'email_pesan_terakhir' => 'gagal']);

    $hasil = panPenanganan()->kirimUlangEmail(panSegar($baris), $this->admin);
    $log = panLog(FmsPenanganan::EVENT_EMAIL_DIKIRIM_ULANG);

    expect($hasil->status_email)->toBe(FmsOutbox::PENDING)
        ->and($hasil->email_percobaan)->toBe(0)
        ->and($hasil->email_pesan_terakhir)->toBeNull()
        ->and($hasil->status_sinkron)->toBe(FmsOutbox::SENT)
        ->and($log)->toHaveCount(1)
        ->and($log[0]->causer_id)->toBe($this->admin->id)
        ->and($log[0]->getExtraProperty('status_email_sebelumnya'))->toBe(FmsOutbox::NEEDS_ADMIN);

    FX::palsukan([FX::pdf()]);
    Artisan::call('fms:kirim-email');

    Mail::assertSent(InvoicePesertaMail::class, 1);
    expect(panSegar($baris)->status_email)->toBe(FmsOutbox::SENT);
});

it('email sudah pernah terkirim: kirim ulang butuh konfirmasi; dengan konfirmasi email_sent_at dihapus dan waktu lamanya tercatat di log', function () {
    $baris = FX::outboxTerkirim('FULL');
    FX::palsukan([FX::pdf()]);
    Artisan::call('fms:kirim-email');
    Mail::assertSent(InvoicePesertaMail::class, 1);
    $terkirimPada = panSegar($baris)->email_sent_at;
    expect($terkirimPada)->not->toBeNull();

    $tanpa = panTolak(fn () => panPenanganan()->kirimUlangEmail(panSegar($baris), $this->admin));
    expect($tanpa->kolom)->toBe('konfirmasi')->and($tanpa->getMessage())->toContain('sudah pernah terkirim')
        ->and(panSegar($baris)->email_sent_at)->not->toBeNull()->and(panSegar($baris)->status_email)->toBe(FmsOutbox::SENT);

    $this->travelTo(now()->addHour());
    $hasil = panPenanganan()->kirimUlangEmail(panSegar($baris), $this->admin, true);

    expect($hasil->status_email)->toBe(FmsOutbox::PENDING)->and($hasil->email_sent_at)->toBeNull()
        ->and(panLog(FmsPenanganan::EVENT_EMAIL_DIKIRIM_ULANG)->first()->getExtraProperty('email_pernah_terkirim_pada'))->toBe($terkirimPada->toIso8601String());

    FX::palsukan([FX::pdf()]);
    Artisan::call('fms:kirim-email');
    Mail::assertSent(InvoicePesertaMail::class, 2);
});

it('kirim ulang email ditolak: sakelar email mati, sinkron belum SENT, email sedang diproses, atau pembayaran di-void', function () {
    $baris = FX::outboxTerkirim('FULL');

    // sedang diproses
    DB::table('fms_outbox')->where('id', $baris->id)->update(['status_email' => FmsOutbox::SENDING, 'email_locked_until' => now()->addMinutes(3)]);
    expect(panTolak(fn () => panPenanganan()->kirimUlangEmail(panSegar($baris), $this->admin))->getMessage())->toContain('sedang dalam proses');

    // sinkron belum SENT
    DB::table('fms_outbox')->where('id', $baris->id)->update(['status_email' => FmsOutbox::NEEDS_ADMIN, 'status_sinkron' => FmsOutbox::NEEDS_ADMIN]);
    expect(panTolak(fn () => panPenanganan()->kirimUlangEmail(panSegar($baris), $this->admin))->getMessage())->toContain('tercatat di FMS');

    // pembayaran di-void
    DB::table('fms_outbox')->where('id', $baris->id)->update(['status_sinkron' => FmsOutbox::SENT]);
    F::layanan()->batalkan($baris->pembayaran()->first(), 'Salah catat', $this->superAdmin);
    expect(panTolak(fn () => panPenanganan()->kirimUlangEmail(panSegar($baris), $this->admin))->getMessage())->toContain('Email tidak dapat dikirim ulang');

    // sakelar email mati
    config(['fms.email_enabled' => false]);
    expect(panTolak(fn () => panPenanganan()->kirimUlangEmail(panSegar($baris), $this->admin))->getMessage())->toContain('FMS_EMAIL_ENABLED');

    expect(panLog(FmsPenanganan::EVENT_EMAIL_DIKIRIM_ULANG))->toHaveCount(0);
});

// ---------------------------------------------------------------------------------------------------------------------
// Tandai ditangani manual
// ---------------------------------------------------------------------------------------------------------------------

it('tandai ditangani manual: alasan wajib dan masuk akal panjangnya, baris menjadi DISMISSED, siapa dan kapan tercatat', function () {
    $baris = panDitolak();

    foreach (['', '   ', 'abc', str_repeat('x', 501)] as $alasan) {
        $e = panTolak(fn () => panPenanganan()->tandaiSelesai($baris, $this->superAdmin, $alasan));
        expect($e->kolom)->toBe('alasan');
    }

    expect(panSegar($baris)->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN);

    $hasil = panPenanganan()->tandaiSelesai($baris, $this->superAdmin, "  Finance sudah mencatat\nmanual di FMS  ");
    $log = panLog(FmsPenanganan::EVENT_DITANDAI_SELESAI);

    expect($hasil->status_sinkron)->toBe(FmsOutbox::DISMISSED)
        ->and($hasil->diselesaikan_oleh)->toBe($this->superAdmin->id)
        ->and($hasil->diselesaikan_at->equalTo(now()))->toBeTrue()
        ->and($hasil->catatan_penanganan)->toBe('Finance sudah mencatat manual di FMS')
        ->and($hasil->next_attempt_at)->toBeNull()
        ->and($log)->toHaveCount(1)
        ->and($log[0]->causer_id)->toBe($this->superAdmin->id)
        ->and($log[0]->getExtraProperty('alasan'))->toBe('Finance sudah mencatat manual di FMS')
        ->and($log[0]->getExtraProperty('tahap'))->toBe('sinkron')
        ->and($log[0]->getExtraProperty('alasan_sistem'))->toBe('BOOKS_CLOSED');
});

it('tandai ditangani manual juga untuk email yang macet: status_email DILEWATI, status sinkron tetap SENT', function () {
    $baris = FX::outboxTerkirim('FULL');
    DB::table('fms_outbox')->where('id', $baris->id)->update(['status_email' => FmsOutbox::NEEDS_ADMIN]);

    $hasil = panPenanganan()->tandaiSelesai(panSegar($baris), $this->superAdmin, 'Peserta menerima invoice lewat WhatsApp');

    expect($hasil->status_email)->toBe(FmsOutbox::EMAIL_DILEWATI)
        ->and($hasil->status_sinkron)->toBe(FmsOutbox::SENT)
        ->and($hasil->diselesaikan_oleh)->toBe($this->superAdmin->id)
        ->and(panLog(FmsPenanganan::EVENT_DITANDAI_SELESAI)->first()->getExtraProperty('tahap'))->toBe('email');
});

it('tandai ditangani manual pada baris yang tidak macet (PENDING, SENT sehat, IGNORED) ditolak', function (string $status) {
    $baris = FX::outboxSiap('FULL');
    DB::table('fms_outbox')->where('id', $baris->id)->update(['status_sinkron' => $status, 'status_email' => null]);

    $e = panTolak(fn () => panPenanganan()->tandaiSelesai(panSegar($baris), $this->superAdmin, 'Alasan yang cukup panjang'));

    expect($e->httpStatus)->toBe(422)->and(panSegar($baris)->status_sinkron)->toBe($status)->and(panLog(FmsPenanganan::EVENT_DITANDAI_SELESAI))->toHaveCount(0);
})->with([FmsOutbox::PENDING, FmsOutbox::SENT, FmsOutbox::IGNORED]);

it('tandai ditangani manual pada baris yang sedang mencoba lagi (FAILED_RETRYABLE) menghentikan percobaan otomatis', function () {
    $baris = FX::outboxSiap('FULL');
    DB::table('fms_outbox')->where('id', $baris->id)->update(['status_sinkron' => FmsOutbox::FAILED_RETRYABLE, 'next_attempt_at' => now()->subMinute()]);
    $rekam = FX::palsukan([FX::sukses()]);

    panPenanganan()->tandaiSelesai(panSegar($baris), $this->superAdmin, 'Dicatat langsung oleh Finance');
    Artisan::call('fms:kirim-outbox');

    expect($rekam)->toHaveCount(0)->and(panSegar($baris)->status_sinkron)->toBe(FmsOutbox::DISMISSED);
});

it('tindakan penanganan tidak menyentuh uang: pesanan dan buku pembayaran tidak berubah', function () {
    $baris = panDitolak();
    $sebelum = [DB::table('pesan_programs')->where('id', $baris->pesan_program_id)->first(), DB::table('pembayaran_pesanan')->where('id', $baris->pembayaran_pesanan_id)->first()];

    panPenanganan()->kirimUlang($baris, $this->admin);
    DB::table('fms_outbox')->where('id', $baris->id)->update(['status_sinkron' => FmsOutbox::NEEDS_ADMIN]);
    panPenanganan()->tandaiSelesai(panSegar($baris), $this->superAdmin, 'Selesai ditangani manual');

    $sesudah = [DB::table('pesan_programs')->where('id', $baris->pesan_program_id)->first(), DB::table('pembayaran_pesanan')->where('id', $baris->pembayaran_pesanan_id)->first()];
    expect($sesudah)->toEqual($sebelum);
});
