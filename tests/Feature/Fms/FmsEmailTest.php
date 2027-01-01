<?php

use App\Mail\InvoicePesertaMail;
use App\Models\FmsOutbox;
use App\Models\FmsOutboxPercobaan;
use App\Models\PesanProgram;
use App\Models\ProgramSchedule;
use App\Services\Fms\FmsBackoff;
use App\Services\Fms\FmsOutboxPenulis;
use App\Services\Fms\FmsPengirimEmail;
use App\Services\Fms\FmsRingkasan;
use App\Services\Fms\FmsSirkuit;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Monolog\Handler\TestHandler;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Tests\Support\FmsFixtures as FX;
use Tests\Support\PembayaranFixtures as F;

/**
 * Email invoice/kwitansi ke peserta (fms:kirim-email) dengan Mail::fake dan Http::fake. Yang dijaga: sakelar mati = tidak
 * ada apa pun yang jalan, email hanya untuk baris yang sudah tercatat di FMS, PDF diambil ulang dari FMS dan dilampirkan dari
 * memori, tidak pernah ganda (klaim atomik + email_sent_at), kegagalan SMTP/PDF memakai backoff sendiri tanpa menyentuh
 * status_sinkron, alamat tidak sah tidak dikirimi, templat mengikuti documentType, dan tidak ada data pribadi di log/riwayat.
 * Tidak ada jaringan nyata.
 */
beforeEach(function () {
    F::siapkanPeran();
    Cache::flush();
    config(['midtrans.server_key' => 'SB-Mid-server-TEST']);
    // Jitter nol (nilai acak 0,5 = faktor 1,0) supaya jadwal backoff dapat diperiksa persis.
    app()->instance(FmsBackoff::class, new FmsBackoff(fn () => 0.5));
    Mail::fake();
    $this->travelTo(Carbon::parse('2026-12-08 10:00:00', 'Asia/Jakarta'));
});

/** Transport yang selalu gagal; pesan galatnya SENGAJA memuat alamat penerima (seperti pesan server SMTP sungguhan). */
class EmTransportGagal extends AbstractTransport
{
    protected function doSend(SentMessage $message): void
    {
        throw new TransportException('Expected response code "250" but got code "550", with message "550 budi@example.com mailbox unavailable".');
    }

    public function __toString(): string
    {
        return 'gagal://uji';
    }
}

function emKirim(array $opsi = []): int
{
    return Artisan::call('fms:kirim-email', $opsi);
}

/** Lampiran PDF yang diharapkan (dari memori, bertipe application/pdf). */
function emLampiran(string $isi, string $nama): Attachment
{
    return Attachment::fromData(fn () => $isi, $nama)->withMime('application/pdf');
}

/** Satu putaran lewat layanan (bukan $this->artisan, yang membuat ulang aplikasi); hasilnya ringkasan putaran. */
function emPutaran(int $limit = 10, int $detik = 40): FmsRingkasan
{
    return app(FmsPengirimEmail::class)->jalankan($limit, $detik);
}

function emSegar(FmsOutbox $baris): FmsOutbox
{
    return FmsOutbox::query()->findOrFail($baris->id);
}

/** Pulihkan pengirim email sungguhan (MailFake dilepas) agar jalur Symfony/transport ikut diuji. */
function emMailAsli(): void
{
    app()->forgetInstance('mail.manager');
    app()->forgetInstance('mailer');
    Illuminate\Support\Facades\Facade::clearResolvedInstance('mail.manager');
    Illuminate\Support\Facades\Facade::clearResolvedInstance('mailer');
}

function emSmtpGagal(): void
{
    emMailAsli();
    Mail::extend('gagal', fn () => new EmTransportGagal);
    config(['mail.mailers.gagal' => ['transport' => 'gagal'], 'mail.default' => 'gagal']);
}

function emLogUji(): TestHandler
{
    $handler = new TestHandler;
    Log::getLogger()->pushHandler($handler);

    return $handler;
}

// ---------------------------------------------------------------------------------------------------------------------
// Sakelar
// ---------------------------------------------------------------------------------------------------------------------

it('sakelar email mati (bawaan): tidak ada HTTP, tidak ada email, baris tidak tersentuh', function () {
    expect(config('fms.email_enabled'))->toBeFalse();

    $baris = FX::outboxTerkirim('DP');
    // Seolah sakelar pernah menyala lalu dimatikan: baris PENDING masih ada.
    config(['fms.email_enabled' => false]);
    DB::table('fms_outbox')->where('id', $baris->id)->update(['status_email' => FmsOutbox::PENDING]);
    $rekam = FX::palsukan([FX::pdf()]);

    $ringkasan = emPutaran();

    expect($ringkasan->berhenti)->toBe(FmsRingkasan::BERHENTI_EMAIL_MATI)
        ->and($ringkasan->teks('FMS kirim-email'))->toContain('berhenti: email_mati')
        ->and($rekam)->toHaveCount(0)
        ->and(emSegar($baris)->status_email)->toBe(FmsOutbox::PENDING)
        ->and(emSegar($baris)->email_percobaan)->toBe(0);
    Mail::assertNothingSent();
});

it('fitur FMS mati: command berakhir seketika tanpa HTTP dan tanpa email', function () {
    $baris = FX::outboxTerkirim('DP');
    config(['fms.enabled' => false]);
    $rekam = FX::palsukan([FX::pdf()]);

    $ringkasan = emPutaran();

    expect($ringkasan->berhenti)->toBe(FmsRingkasan::BERHENTI_NONAKTIF)->and($rekam)->toHaveCount(0)->and(emSegar($baris)->status_email)->toBe(FmsOutbox::PENDING);
    Mail::assertNothingSent();
});

it('sinkron SENT saat sakelar email mati: status_email kosong, dan menyalakan sakelar kelak tidak membanjiri peserta dengan email lama', function () {
    $baris = FX::outboxTerkirim('DP', emailAktif: false);

    expect($baris->status_sinkron)->toBe(FmsOutbox::SENT)->and($baris->status_email)->toBeNull();

    config(['fms.email_enabled' => true]);
    $rekam = FX::palsukan([FX::pdf()]);
    emKirim();

    expect($rekam)->toHaveCount(0)->and(emSegar($baris)->status_email)->toBeNull();
    Mail::assertNothingSent();
});

// ---------------------------------------------------------------------------------------------------------------------
// Pengiriman
// ---------------------------------------------------------------------------------------------------------------------

it('email terkirim tepat sekali ke email peserta dengan PDF terlampir; status sinkron FMS tidak berubah', function () {
    $baris = FX::outboxTerkirim('DP');
    expect($baris->status_email)->toBe(FmsOutbox::PENDING);
    $sebelum = emSegar($baris)->only(['status_sinkron', 'fms_invoice_number', 'fms_document_type', 'sent_at', 'percobaan', 'idempotency_key']);
    $rekam = FX::palsukan([FX::pdf()]);

    $ringkasan = emPutaran();

    expect($ringkasan->teks('FMS kirim-email'))->toContain('terkirim=1');
    Mail::assertSent(InvoicePesertaMail::class, 1);
    Mail::assertSent(InvoicePesertaMail::class, fn (InvoicePesertaMail $m) => $m->hasTo('budi@example.com')
        && $m->hasReplyTo(config('contact.email'))
        && $m->hasSubject('Pendaftaran terkonfirmasi – Program Uji Pembayaran (Invoice 00457)')
        && $m->hasAttachment(emLampiran(FX::pdfIsi(), 'Invoice_00457_Budi_Santoso.pdf'))
        && $m->bcc === []);

    $segar = emSegar($baris);
    $r = $rekam[0];

    expect($segar->status_email)->toBe(FmsOutbox::SENT)
        ->and($segar->email_sent_at)->not->toBeNull()
        ->and($segar->email_dokumen)->toBe('INVOICE')
        ->and($segar->email_percobaan)->toBe(1)
        ->and($segar->email_locked_until)->toBeNull()
        ->and($segar->email_pesan_terakhir)->toBeNull()
        ->and($segar->only(array_keys($sebelum)))->toEqual($sebelum)
        ->and($rekam)->toHaveCount(1)
        ->and($r->method())->toBe('GET')
        ->and($r->url())->toBe('https://keuangan.example.id/api/integration/v1/participant-payments/'.$baris->order_uuid.'/pdf');
});

it('riwayat mencatat PDF dan email dengan nomor dokumen, ukuran, dan sha256; tanpa alamat email maupun isi PDF', function () {
    $baris = FX::outboxTerkirim('DP');
    FX::palsukan([FX::pdf()]);

    emKirim();

    $email = FmsOutboxPercobaan::query()->where('fms_outbox_id', $baris->id)->where('tipe', FmsOutboxPercobaan::TIPE_EMAIL)->sole();
    $pdf = FmsOutboxPercobaan::query()->where('fms_outbox_id', $baris->id)->where('tipe', FmsOutboxPercobaan::TIPE_PDF)->sole();
    $semua = json_encode(FmsOutboxPercobaan::query()->get()->toArray());

    expect($email->ringkasan)->toContain('INVOICE')->toContain('00457')->toContain((string) strlen(FX::pdfIsi()))->toContain(hash('sha256', FX::pdfIsi()))
        ->and($pdf->http_status)->toBe(200)
        ->and($pdf->fms_request_id)->toBe('req-pdf-1')
        ->and($semua)->not->toContain('budi@example.com')->not->toContain('%PDF')->not->toContain(base64_encode(FX::pdfIsi()));
});

it('PDF TIDAK disimpan: tidak ada kolom, riwayat, atau berkas yang memuat isinya', function () {
    $baris = FX::outboxTerkirim('DP');
    FX::palsukan([FX::pdf()]);

    emKirim();

    $kolom = json_encode(DB::table('fms_outbox')->where('id', $baris->id)->first());

    expect($kolom)->not->toContain('%PDF')->not->toContain(base64_encode(FX::pdfIsi()));
});

it('dijalankan ulang tidak mengirim ganda dan tidak memanggil FMS lagi', function () {
    $baris = FX::outboxTerkirim('FULL');
    $rekam = FX::palsukan([FX::pdf()]);

    emKirim();
    emKirim();
    $this->travelTo(now()->addHour());
    emKirim();

    Mail::assertSent(InvoicePesertaMail::class, 1);
    expect($rekam)->toHaveCount(1)->and(emSegar($baris)->email_percobaan)->toBe(1);
});

it('klaim atomik: dua proses berpapasan, hanya satu yang menang', function () {
    $baris = FX::outboxTerkirim('FULL');
    $penulis = app(FmsOutboxPenulis::class);

    expect($penulis->klaimEmail($baris->id, now(), 5))->toBeTrue()
        ->and($penulis->klaimEmail($baris->id, now(), 5))->toBeFalse()
        ->and(emSegar($baris)->status_email)->toBe(FmsOutbox::SENDING)
        ->and(emSegar($baris)->email_percobaan)->toBe(1)
        ->and(emSegar($baris)->email_locked_until->equalTo(now()->addMinutes(5)))->toBeTrue();
});

it('email_sent_at terisi: baris tidak pernah diklaim lagi walau statusnya kembali PENDING (penjaga email ganda)', function () {
    $baris = FX::outboxTerkirim('FULL');
    DB::table('fms_outbox')->where('id', $baris->id)->update(['email_sent_at' => now()->subHour(), 'status_email' => FmsOutbox::PENDING]);
    $rekam = FX::palsukan([FX::pdf()]);

    emKirim();

    expect($rekam)->toHaveCount(0)->and(emSegar($baris)->status_email)->toBe(FmsOutbox::PENDING);
    Mail::assertNothingSent();
});

it('lease SENDING yang masih hidup tidak diambil; yang sudah habis dipulihkan dan dikirim', function () {
    $baris = FX::outboxTerkirim('FULL');
    DB::table('fms_outbox')->where('id', $baris->id)->update(['status_email' => FmsOutbox::SENDING, 'email_locked_until' => now()->addMinutes(3), 'email_percobaan' => 1]);
    $rekam = FX::palsukan([FX::pdf()]);

    emKirim();
    expect($rekam)->toHaveCount(0)->and(emSegar($baris)->status_email)->toBe(FmsOutbox::SENDING);

    $this->travelTo(now()->addMinutes(4));
    emKirim();

    Mail::assertSent(InvoicePesertaMail::class, 1);
    expect(emSegar($baris)->status_email)->toBe(FmsOutbox::SENT)->and(emSegar($baris)->email_percobaan)->toBe(2);
});

it('baris yang belum tercatat di FMS (bukan SENT) tidak pernah diemail', function (string $status) {
    $baris = FX::outboxSiap('FULL');
    config(['fms.email_enabled' => true]);
    DB::table('fms_outbox')->where('id', $baris->id)->update(['status_sinkron' => $status, 'status_email' => FmsOutbox::PENDING, 'email_next_attempt_at' => now()->subMinute()]);
    $rekam = FX::palsukan([FX::pdf()]);

    emKirim();

    expect($rekam)->toHaveCount(0)->and(emSegar($baris)->status_email)->toBe(FmsOutbox::PENDING);
    Mail::assertNothingSent();
})->with([FmsOutbox::PENDING, FmsOutbox::SENDING, FmsOutbox::FAILED_RETRYABLE, FmsOutbox::NEEDS_ADMIN, FmsOutbox::IGNORED, FmsOutbox::DISMISSED]);

it('status email selain jatuh tempo (DILEWATI, NEEDS_ADMIN, SENT, kosong) tidak diambil; PENDING yang belum jatuh tempo menunggu', function () {
    foreach ([FmsOutbox::EMAIL_DILEWATI, FmsOutbox::NEEDS_ADMIN, FmsOutbox::SENT, null] as $status) {
        $baris = FX::outboxTerkirim('FULL', emailAktif: false);
        DB::table('fms_outbox')->where('id', $baris->id)->update(['status_email' => $status]);
    }

    $menunggu = FX::outboxTerkirim('FULL');
    DB::table('fms_outbox')->where('id', $menunggu->id)->update(['email_next_attempt_at' => now()->addMinutes(10)]);
    $rekam = FX::palsukan([FX::pdf()]);

    emKirim();

    expect($rekam)->toHaveCount(0);
    Mail::assertNothingSent();

    $this->travelTo(now()->addMinutes(11));
    emKirim();

    Mail::assertSent(InvoicePesertaMail::class, 1);
});

it('baris susulan hasil pencocokan celah (DILEWATI) tidak diemail otomatis', function () {
    $baris = FX::outboxTerkirim('FULL');
    DB::table('fms_outbox')->where('id', $baris->id)->update(['status_email' => FmsOutbox::EMAIL_DILEWATI]);
    FX::palsukan([FX::pdf()]);

    emKirim();

    Mail::assertNothingSent();
    expect(emSegar($baris)->status_email)->toBe(FmsOutbox::EMAIL_DILEWATI);
});

it('batas --limit: hanya sebanyak itu per putaran, sisanya putaran berikutnya', function () {
    FX::outboxTerkirim('FULL');
    FX::outboxTerkirim('FULL');
    FX::outboxTerkirim('FULL');
    FX::palsukan([FX::pdf()]);

    emKirim(['--limit' => 2]);
    Mail::assertSent(InvoicePesertaMail::class, 2);

    emKirim(['--limit' => 2]);
    Mail::assertSent(InvoicePesertaMail::class, 3);
});

it('CONTACT_EMAIL yang salah tulis tidak menggagalkan email peserta: terkirim tanpa Reply-To, bukan dikira alamat peserta yang ditolak', function () {
    $baris = FX::outboxTerkirim('FULL');
    emMailAsli();
    config(['mail.default' => 'array', 'contact.email' => 'bukan-alamat-email']);
    FX::palsukan([FX::pdf()]);

    emKirim();

    $pesan = app('mail.manager')->mailer('array')->getSymfonyTransport()->messages();
    expect($pesan)->toHaveCount(1)
        ->and($pesan[0]->getOriginalMessage()->getReplyTo())->toBe([])
        ->and($pesan[0]->getOriginalMessage()->getTo()[0]->getAddress())->toBe('budi@example.com')
        ->and(emSegar($baris)->status_email)->toBe(FmsOutbox::SENT);
});

it('alamat tujuan = email pesanan SAAT INI (yang sudah diperbaiki admin), bukan email pada payload beku', function () {
    $baris = FX::outboxTerkirim('FULL');
    DB::table('pesan_programs')->where('id', $baris->pesan_program_id)->update(['email' => '  Peserta.Baru@Example.com ']);
    FX::palsukan([FX::pdf()]);

    emKirim();

    Mail::assertSent(InvoicePesertaMail::class, fn (InvoicePesertaMail $m) => $m->hasTo('peserta.baru@example.com'));
});

// ---------------------------------------------------------------------------------------------------------------------
// Templat mengikuti documentType
// ---------------------------------------------------------------------------------------------------------------------

it('templat dan subjek mengikuti documentType pada PDF FMS, bukan jenis pembayaran di web', function (string $jenis, string $dokumen, string $nama, string $viewHarapan, string $pembuka, string $status) {
    $baris = FX::outboxTerkirim($jenis);
    FX::palsukan([FX::pdf(['documentType' => $dokumen, 'invoiceNumber' => '00999', 'filename' => $dokumen.'_00999.pdf'])]);

    emKirim();

    Mail::assertSent(InvoicePesertaMail::class, function (InvoicePesertaMail $m) use ($dokumen, $nama, $viewHarapan, $pembuka, $status) {
        $html = $m->render();
        $teks = view(InvoicePesertaMail::VIEW_TEKS, ['isi' => $m->isi])->render();

        // Judul sama untuk keduanya ("Pendaftaran Anda terkonfirmasi"); yang membedakan: templat, subjek, nomor dokumen, kalimat
        // pembuka, lampiran, dan nilai "Status kepesertaan", semuanya mengikuti dokumen dari FMS (bukan jenis pembayaran di web).
        return $m->isi->jenisDokumen === $dokumen
            && $m->content()->view === $viewHarapan
            && $m->hasSubject('Pendaftaran terkonfirmasi – Program Uji Pembayaran ('.$nama.' 00999)')
            && str_contains($html, 'Pendaftaran Anda terkonfirmasi')
            && str_contains($html, 'Nomor '.strtolower($nama))
            && str_contains($html, $nama.' terlampir pada email ini')
            && str_contains($html, $pembuka)
            && preg_match('#Status kepesertaan</td>\s*<td[^>]*><span[^>]*>'.preg_quote($status, '#').'</span>#u', $html) === 1
            && str_contains($teks, "Status kepesertaan : {$status}\n")
            && str_contains($teks, $pembuka)
            && $m->hasAttachment(emLampiran(FX::pdfIsi(), $dokumen.'_00999.pdf'));
    });
    expect(emSegar($baris)->email_dokumen)->toBe($dokumen);
})->with([
    // Pembuka diawali "Terima kasih. " supaya tidak cocok dengan teks pratinjau (preheader) yang memuat kalimat serupa.
    'DP dengan invoice' => ['DP', 'INVOICE', 'Invoice', InvoicePesertaMail::VIEW_INVOICE, 'Terima kasih. Pembayaran DP Anda sudah kami terima', 'Terdaftar – menunggu pelunasan'],
    'penuh dengan kwitansi' => ['FULL', 'KWITANSI', 'Kwitansi', InvoicePesertaMail::VIEW_KWITANSI, 'Terima kasih. Pembayaran Anda sudah lunas dan kepesertaan Anda di program', 'Terkonfirmasi – lunas'],
    'DP namun FMS sudah menerbitkan kwitansi' => ['DP', 'KWITANSI', 'Kwitansi', InvoicePesertaMail::VIEW_KWITANSI, 'Terima kasih. Pembayaran Anda sudah lunas dan kepesertaan Anda di program', 'Terkonfirmasi – lunas'],
    // Pembayaran penuh tidak boleh disebut "DP", dan tanpa sisa tagihan status tidak boleh berbunyi "menunggu pelunasan".
    'penuh namun FMS masih invoice' => ['FULL', 'INVOICE', 'Invoice', InvoicePesertaMail::VIEW_INVOICE, 'Terima kasih. Pembayaran Anda sudah kami terima', 'Terdaftar'],
]);

it('isi email: program, jadwal, nomor, nominal, biaya layanan, total, dan tanggal bayar; teks biasa ikut tersedia', function () {
    $program = F::program();
    $jadwal = ProgramSchedule::create(['program_id' => $program->id, 'start_time' => '2026-12-10 09:00:00', 'end_time' => '2026-12-12 17:00:00', 'status' => 'open']);
    FX::outboxTerkirim('DP', ['program_schedule_id' => $jadwal->id]);
    FX::palsukan([FX::pdf()]);

    emKirim();

    Mail::assertSent(InvoicePesertaMail::class, function (InvoicePesertaMail $m) {
        $html = $m->render();
        $teks = view(InvoicePesertaMail::VIEW_TEKS, ['isi' => $m->isi])->render();

        foreach (['Yth. Budi Santoso', 'Program Uji Pembayaran', '10 Desember 2026 sampai 12 Desember 2026', 'Nomor invoice', '00457', 'Pembayaran DP', 'Rp 500.000', 'Biaya layanan', 'Rp 4.440', 'Total dibayar', 'Rp 504.440', '08 Desember 2026'] as $potongan) {
            expect($html)->toContain($potongan);
        }

        expect($teks)->toContain('PENDAFTARAN ANDA TERKONFIRMASI')->toContain('Nominal pembayaran : Rp 500.000')->toContain('Total dibayar      : Rp 504.440')
            ->and($html)->toContain(config('contact.email'))->toContain('https://wa.me/'.wa_number());

        return true;
    });
});

it('jadwal belajar mandiri (self-paced) tidak ditampilkan di email', function () {
    $program = F::program();
    $jadwal = ProgramSchedule::create(['program_id' => $program->id, 'start_time' => '2026-12-20 00:00:00', 'end_time' => '2036-12-20 00:00:00', 'status' => 'open', 'notes' => ProgramSchedule::CATATAN_SELF_PACED]);
    FX::outboxTerkirim('FULL', ['program_schedule_id' => $jadwal->id]);
    FX::palsukan([FX::pdf()]);

    emKirim();

    Mail::assertSent(InvoicePesertaMail::class, function (InvoicePesertaMail $m) {
        expect($m->isi->jadwal)->toBeNull()->and($m->render())->not->toContain('Jadwal')->not->toContain('2036');

        return true;
    });
});

it('nama dan judul dari pengguna di-escape dan tidak diurai sebagai Markdown (tidak ada tautan palsu di email resmi)', function () {
    FX::outboxTerkirim('FULL', ['nama' => '[Klik di sini](https://jahat.example/login) <script>alert(1)</script> **tebal**']);
    FX::palsukan([FX::pdf()]);

    emKirim();

    Mail::assertSent(InvoicePesertaMail::class, function (InvoicePesertaMail $m) {
        $html = $m->render();

        expect($html)->not->toContain('href="https://jahat.example')
            ->and($html)->not->toContain('<script>')->not->toContain('<strong>tebal</strong>')
            ->and($html)->toContain('[Klik di sini](https://jahat.example/login)')->toContain('&lt;script&gt;');

        return true;
    });
});

// ---------------------------------------------------------------------------------------------------------------------
// Alamat email tidak sah
// ---------------------------------------------------------------------------------------------------------------------

it('tanpa email valid: tidak dikirim dan tanpa HTTP ke FMS; status_email NEEDS_ADMIN dengan petunjuk; status sinkron tetap SENT', function (string $email) {
    $baris = FX::outboxTerkirim('FULL');
    DB::table('pesan_programs')->where('id', $baris->pesan_program_id)->update(['email' => $email]);
    $rekam = FX::palsukan([FX::pdf()]);

    emKirim();

    $segar = emSegar($baris);

    expect($rekam)->toHaveCount(0)
        ->and($segar->status_email)->toBe(FmsOutbox::NEEDS_ADMIN)
        ->and($segar->email_pesan_terakhir)->toContain('Perbaiki email peserta')->not->toContain($email === '' ? 'tidak-mungkin-ada' : $email)
        ->and($segar->status_sinkron)->toBe(FmsOutbox::SENT)
        ->and($segar->email_sent_at)->toBeNull();
    Mail::assertNothingSent();
})->with(['kosong' => [''], 'bukan alamat' => ['bukan-email'], 'tanpa domain' => ['budi@'], 'berspasi di tengah' => ['bu di@example.com'], 'lebih dari 200 karakter' => [str_repeat('a', 195).'@example.com']]);

// ---------------------------------------------------------------------------------------------------------------------
// Kegagalan: backoff sendiri, status sinkron tidak tersentuh
// ---------------------------------------------------------------------------------------------------------------------

it('SMTP gagal: FAILED_RETRYABLE dengan backoff 1m, 5m, 15m, dan status sinkron FMS tidak berubah', function () {
    $baris = FX::outboxTerkirim('FULL');
    $sebelum = emSegar($baris)->only(['status_sinkron', 'fms_invoice_number', 'sent_at', 'percobaan', 'last_http_status', 'fms_request_id']);
    emSmtpGagal();
    FX::palsukan([FX::pdf()]);

    foreach ([1 => 60, 2 => 300, 3 => 900] as $percobaan => $jeda) {
        emKirim();

        $segar = emSegar($baris);
        expect($segar->status_email)->toBe(FmsOutbox::FAILED_RETRYABLE)
            ->and($segar->email_percobaan)->toBe($percobaan)
            ->and($segar->email_next_attempt_at->equalTo(now()->addSeconds($jeda)))->toBeTrue()
            ->and($segar->email_pesan_terakhir)->toContain('TransportException')->not->toContain('budi@example.com')->not->toContain('550')
            ->and($segar->email_sent_at)->toBeNull()
            ->and($segar->only(array_keys($sebelum)))->toEqual($sebelum);

        $this->travelTo(now()->addSeconds($jeda + 1));
    }
});

it('SMTP gagal terus: setelah 8 percobaan status_email NEEDS_ADMIN dan berhenti; status sinkron tetap SENT', function () {
    $baris = FX::outboxTerkirim('FULL');
    emSmtpGagal();
    FX::palsukan([FX::pdf()]);

    for ($i = 1; $i <= 8; $i++) {
        emKirim();
        $this->travelTo(now()->addDay());
    }

    $segar = emSegar($baris);
    expect($segar->status_email)->toBe(FmsOutbox::NEEDS_ADMIN)
        ->and($segar->email_percobaan)->toBe(8)
        ->and($segar->email_pesan_terakhir)->toContain('8 percobaan')
        ->and($segar->status_sinkron)->toBe(FmsOutbox::SENT);

    $rekam = FX::palsukan([FX::pdf()]);
    emKirim();
    expect($rekam)->toHaveCount(0)->and(emSegar($baris)->email_percobaan)->toBe(8);
});

it('SMTP pulih setelah gagal: email terkirim dan tercatat sekali', function () {
    $baris = FX::outboxTerkirim('FULL');
    emSmtpGagal();
    FX::palsukan([FX::pdf()]);
    emKirim();
    expect(emSegar($baris)->status_email)->toBe(FmsOutbox::FAILED_RETRYABLE);

    emMailAsli();
    Mail::fake();
    config(['mail.default' => 'array']);
    $this->travelTo(now()->addMinutes(2));
    emKirim();

    Mail::assertSent(InvoicePesertaMail::class, 1);
    expect(emSegar($baris)->status_email)->toBe(FmsOutbox::SENT)->and(emSegar($baris)->email_percobaan)->toBe(2);
});

it('PDF tidak dapat diambil atau rusak: tidak ada email, FAILED_RETRYABLE dengan backoff, status sinkron tetap SENT', function (array|Throwable $balasan, string $petunjuk) {
    $baris = FX::outboxTerkirim('FULL');
    $sebelum = emSegar($baris)->only(['status_sinkron', 'fms_invoice_number', 'sent_at']);
    FX::palsukan([$balasan]);

    emKirim();

    $segar = emSegar($baris);
    expect($segar->status_email)->toBe(FmsOutbox::FAILED_RETRYABLE)
        ->and($segar->email_percobaan)->toBe(1)
        ->and($segar->email_next_attempt_at->equalTo(now()->addSeconds(60)))->toBeTrue()
        ->and($segar->email_pesan_terakhir)->toContain($petunjuk)
        ->and($segar->only(array_keys($sebelum)))->toEqual($sebelum);
    Mail::assertNothingSent();
})->with([
    'FMS belum punya dokumen (404)' => [fn () => FX::galat(404, 'INVOICE_NOT_FOUND'), 'belum tersedia'],
    'FMS gangguan (500)' => [fn () => FX::galat(500, 'INTERNAL'), 'HTTP 500'],
    'tidak ada jawaban (timeout)' => [new ConnectionException('cURL error 28'), 'tidak ada jawaban'],
    'sha256 tidak cocok' => [fn () => FX::pdf(['sha256' => str_repeat('a', 64)]), 'tidak lolos verifikasi'],
    'base64 rusak' => [fn () => FX::pdf(['contentBase64' => '***bukan-base64***']), 'tidak lolos verifikasi'],
    'bukan PDF' => [fn () => FX::pdf(['contentBase64' => base64_encode('bukan pdf'), 'sha256' => hash('sha256', 'bukan pdf')]), 'tidak lolos verifikasi'],
    'jenis dokumen tidak dikenal' => [fn () => FX::pdf(['documentType' => 'LAINNYA']), 'tidak lolos verifikasi'],
]);

it('respons tingkat sistem (403) membuka sirkuit: batch berhenti, baris ditunda tanpa menghabiskan percobaan', function () {
    $satu = FX::outboxTerkirim('FULL');
    $dua = FX::outboxTerkirim('FULL');
    $rekam = FX::palsukan([FX::galat(403, 'FORBIDDEN', 'FORBIDDEN_IP'), FX::pdf()]);

    $ringkasan = emPutaran();

    $sirkuit = app(FmsSirkuit::class);
    expect($ringkasan->berhenti)->toBe(FmsRingkasan::BERHENTI_SIRKUIT)
        ->and($rekam)->toHaveCount(1)
        ->and($sirkuit->terbuka())->toBeTrue()
        ->and(emSegar($satu)->status_email)->toBe(FmsOutbox::FAILED_RETRYABLE)
        ->and(emSegar($satu)->email_percobaan)->toBe(0)
        ->and(emSegar($satu)->email_next_attempt_at->greaterThanOrEqualTo(now()->addMinutes(15)))->toBeTrue()
        ->and(emSegar($dua)->status_email)->toBe(FmsOutbox::PENDING)
        ->and(emSegar($dua)->email_percobaan)->toBe(0)
        ->and(emSegar($satu)->status_sinkron)->toBe(FmsOutbox::SENT);
    Mail::assertNothingSent();

    // Selama sirkuit terbuka putaran berikutnya tidak memanggil FMS sama sekali.
    emKirim();
    expect($rekam)->toHaveCount(1);

    $this->travelTo(now()->addMinutes(16));
    FX::palsukan([FX::pdf()]);
    emKirim();

    Mail::assertSent(InvoicePesertaMail::class, 2);
});

it('pembayaran sumber di-void sebelum email terkirim: email DILEWATI (tidak ada email "pembayaran diterima" untuk uang yang tidak ada)', function () {
    $baris = FX::outboxTerkirim('FULL');
    F::layanan()->batalkan($baris->pembayaran()->first(), 'Salah catat', F::superAdmin());
    $rekam = FX::palsukan([FX::pdf()]);

    emKirim();

    $segar = emSegar($baris);
    expect($rekam)->toHaveCount(0)
        ->and($segar->status_email)->toBe(FmsOutbox::EMAIL_DILEWATI)
        ->and($segar->email_pesan_terakhir)->toContain('Email tidak dikirim')
        ->and($segar->status_sinkron)->toBe(FmsOutbox::SENT);
    Mail::assertNothingSent();
});

// ---------------------------------------------------------------------------------------------------------------------
// Jalur nyata dan privasi
// ---------------------------------------------------------------------------------------------------------------------

it('lewat pengirim sungguhan (transport array): pesan MIME memuat penerima, reply-to, bagian teks dan HTML, dan lampiran PDF', function () {
    $baris = FX::outboxTerkirim('DP');
    emMailAsli();
    config(['mail.default' => 'array', 'mail.from.address' => 'noreply@trilogika.example', 'mail.from.name' => 'Trilogika Edutama']);
    FX::palsukan([FX::pdf()]);

    emKirim();

    $pesan = app('mail.manager')->mailer('array')->getSymfonyTransport()->messages();
    expect($pesan)->toHaveCount(1);

    $mentah = $pesan[0]->toString();
    $email = $pesan[0]->getOriginalMessage();

    expect($email->getTo()[0]->getAddress())->toBe('budi@example.com')
        ->and($email->getFrom()[0]->getAddress())->toBe('noreply@trilogika.example')
        ->and($email->getReplyTo()[0]->getAddress())->toBe(config('contact.email'))
        ->and($email->getBcc())->toBe([])
        ->and($email->getSubject())->toBe('Pendaftaran terkonfirmasi – Program Uji Pembayaran (Invoice 00457)')
        ->and($email->getTextBody())->toContain('PENDAFTARAN ANDA TERKONFIRMASI')
        ->and($email->getHtmlBody())->toContain('Pendaftaran Anda terkonfirmasi')
        ->and($email->getAttachments())->toHaveCount(1)
        ->and($email->getAttachments()[0]->getFilename())->toBe('Invoice_00457_Budi_Santoso.pdf')
        ->and($email->getAttachments()[0]->getMediaType().'/'.$email->getAttachments()[0]->getMediaSubtype())->toBe('application/pdf')
        ->and($email->getAttachments()[0]->getBody())->toBe(FX::pdfIsi())
        ->and($mentah)->toContain('Content-Type: application/pdf');
    expect(emSegar($baris)->status_email)->toBe(FmsOutbox::SENT);
});

it('log dan riwayat tidak memuat alamat email, nama, isi PDF, kunci, maupun pesan galat SMTP', function () {
    $berhasil = FX::outboxTerkirim('FULL');
    $gagal = FX::outboxTerkirim('FULL');
    DB::table('fms_outbox')->where('id', $gagal->id)->update(['email_next_attempt_at' => now()->addYear()]);
    $log = emLogUji();

    FX::palsukan([FX::pdf()]);
    emKirim();
    DB::table('fms_outbox')->where('id', $gagal->id)->update(['email_next_attempt_at' => now()->subMinute()]);
    emSmtpGagal();
    FX::palsukan([FX::pdf()]);
    emKirim();

    $teks = (json_encode(array_map(fn ($r) => [$r->message, $r->context], $log->getRecords())) ?: '')
        .json_encode(FmsOutboxPercobaan::query()->get()->toArray())
        .json_encode(DB::table('fms_outbox')->get()->map(fn ($b) => collect((array) $b)->except('payload'))->toArray());

    expect($teks)->not->toContain('budi@example.com')->not->toContain('Budi Santoso')->not->toContain('081234567890')
        ->and($teks)->not->toContain('%PDF')->not->toContain(base64_encode(FX::pdfIsi()))
        ->and($teks)->not->toContain(FX::RAHASIA)->not->toContain(FX::KEY_ID)->not->toContain('mailbox unavailable')
        ->and($teks)->toContain($berhasil->order_uuid)->toContain($gagal->order_uuid);
});

it('uang tidak tersentuh: pengiriman email tidak mengubah pesanan maupun buku pembayaran', function () {
    $baris = FX::outboxTerkirim('DP');
    $sebelum = [DB::table('pesan_programs')->where('id', $baris->pesan_program_id)->first(), DB::table('pembayaran_pesanan')->where('id', $baris->pembayaran_pesanan_id)->first()];
    FX::palsukan([FX::pdf()]);

    emKirim();

    $sesudah = [DB::table('pesan_programs')->where('id', $baris->pesan_program_id)->first(), DB::table('pembayaran_pesanan')->where('id', $baris->pembayaran_pesanan_id)->first()];
    expect($sesudah)->toEqual($sebelum);
});

it('pesanan yang sudah dihapus lunak tetap dikirimi email (uangnya tetap ada)', function () {
    $baris = FX::outboxTerkirim('FULL');
    PesanProgram::query()->whereKey($baris->pesan_program_id)->delete();
    FX::palsukan([FX::pdf()]);

    emKirim();

    Mail::assertSent(InvoicePesertaMail::class, 1);
});
