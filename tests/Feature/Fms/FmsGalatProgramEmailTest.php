<?php

use App\Mail\InvoicePesertaMail;
use App\Models\FmsOutbox;
use App\Models\FmsOutboxPercobaan;
use App\Models\PembayaranPesanan;
use App\Services\Fms\FmsAlasan;
use App\Services\Fms\FmsBackoff;
use App\Services\Fms\FmsPengirimEmail;
use App\Services\Fms\FmsRingkasan;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Monolog\Handler\TestHandler;
use Tests\Support\FmsFixtures as FX;
use Tests\Support\PembayaranFixtures as F;

/**
 * Galat program tak terduga pada SATU email peserta (keputusan pemilik R-8, F-2; melanjutkan temuan K-W5 untuk fms:kirim-email).
 * Sebelum perbaikan: satu baris racun menghentikan seluruh putaran (break), dicoba lagi lima menit kemudian tanpa batas, dan
 * email_percobaan dikembalikan sehingga batas delapan percobaan tidak pernah tercapai: tidak pernah masuk "Email perlu
 * tindakan". Sesudahnya: baris lain tetap diproses di putaran yang SAMA, galat ke-3 BERUNTUN pada baris yang sama menjadikan
 * status_email NEEDS_ADMIN, galat basis data tetap menghentikan putaran tanpa menghitung, dan paling banyak lima galat program
 * per putaran. Tanpa migrasi: hitungan beruntun disimpan sebagai penanda di awal email_pesan_terakhir.
 *
 * Racun dibuat dengan pendengar FmsOutboxPercobaan::creating yang melempar hanya untuk riwayat PDF satu baris (riwayat PDF
 * ditulis setelah PDF diterima dan sebelum email disusun). Jam dibekukan; HTTP dan email dipalsukan.
 */
beforeEach(function () {
    F::siapkanPeran();
    Cache::flush();
    Mail::fake();
    config(['midtrans.server_key' => 'SB-Mid-server-TEST']);
    app()->instance(FmsBackoff::class, new FmsBackoff(fn () => 0.5));
    Carbon::setTestNow(Carbon::parse('2026-12-08 10:00:00', 'Asia/Jakarta'));
    $this->admin = F::admin();
});

afterEach(function () {
    FmsOutboxPercobaan::flushEventListeners();
    FmsOutbox::flushEventListeners();
});

/** Baris yang sudah SENT di FMS dan emailnya PENDING (peserta unik). */
function gpeBaris(string $nama): FmsOutbox
{
    static $urut = 0;
    $urut++;

    return FX::outboxTerkirim('FULL', ['nama' => $nama, 'email' => "gpe{$urut}@example.com"]);
}

function gpeSegar(FmsOutbox $baris): FmsOutbox
{
    return FmsOutbox::query()->findOrFail($baris->id);
}

function gpePutar(): FmsRingkasan
{
    return app(FmsPengirimEmail::class)->jalankan(25, 40);
}

function gpeMaju(int $menit): void
{
    Carbon::setTestNow(Carbon::now()->addMinutes($menit));
}

/** Racunkan satu baris: riwayat PDF-nya melempar $galat selama sakelar hidup. Pesan galat bawaan memuat data peserta. */
function gpeRacun(FmsOutbox $baris, ?Throwable $galat = null): ArrayObject
{
    $sakelar = new ArrayObject(['hidup' => true]);
    $galat ??= new RuntimeException('galat uji untuk budi@example.com, Budi Santoso, 081234567890');

    FmsOutboxPercobaan::creating(function (FmsOutboxPercobaan $riwayat) use ($baris, $sakelar, $galat) {
        if ($sakelar['hidup'] && $riwayat->tipe === FmsOutboxPercobaan::TIPE_PDF && (int) $riwayat->fms_outbox_id === $baris->id) {
            throw $galat;
        }
    });

    return $sakelar;
}

function gpeLogUji(): TestHandler
{
    $handler = new TestHandler;
    Log::getLogger()->pushHandler($handler);

    return $handler;
}

function gpeTeksLog(TestHandler $handler): string
{
    return json_encode(array_map(fn ($r) => [$r->message, $r->context], $handler->getRecords())) ?: '';
}

/** Tiga galat program beruntun pada satu baris racun (jam maju lima menit tiap putaran). */
function gpeEskalasikan(FmsOutbox $racun): void
{
    foreach ([0, 5, 5] as $maju) {
        gpeMaju($maju);
        gpePutar();
    }

    expect(gpeSegar($racun)->status_email)->toBe(FmsOutbox::NEEDS_ADMIN);
}

// ---------------------------------------------------------------------------------------------------------------------
// Baris racun tidak menghalangi baris lain; eskalasi setelah tiga galat beruntun
// ---------------------------------------------------------------------------------------------------------------------

it('tiga baris A, B, C dengan A rusak: B dan C diemail pada putaran pertama, A dieskalasi pada putaran ketiga ("Email perlu tindakan") tanpa menyentuh status sinkron', function () {
    $a = gpeBaris('Peserta A');
    $b = gpeBaris('Peserta B');
    $c = gpeBaris('Peserta C');
    gpeRacun($a);
    $rekam = FX::palsukan([FX::pdf()]);

    $r1 = gpePutar();
    $segarA = gpeSegar($a);
    expect($segarA->status_email)->toBe(FmsOutbox::FAILED_RETRYABLE)
        ->and($segarA->email_pesan_terakhir)->toBe(FmsAlasan::pesanGalatEmailKe(1))
        ->and($segarA->email_pesan_terakhir)->toStartWith('GALAT_PROGRAM_1: ')
        ->and($segarA->email_percobaan)->toBe(0)
        ->and($segarA->email_locked_until)->toBeNull()
        ->and($segarA->email_next_attempt_at->equalTo(now()->addMinutes(5)))->toBeTrue()
        ->and($segarA->status_sinkron)->toBe(FmsOutbox::SENT)
        ->and(gpeSegar($b)->status_email)->toBe(FmsOutbox::SENT)
        ->and(gpeSegar($c)->status_email)->toBe(FmsOutbox::SENT)
        ->and($r1->dapat('galat'))->toBe(1)
        ->and($r1->dapat('terkirim'))->toBe(2)
        ->and($r1->berhenti)->toBeNull()
        ->and(count($rekam))->toBe(3)
        // galat ke-1 dan ke-2 masih dicoba otomatis: belum "perlu tindakan"
        ->and(FmsOutbox::query()->perluTindakan()->count())->toBe(0);

    Mail::assertSent(InvoicePesertaMail::class, 2);

    gpeMaju(5);
    $r2 = gpePutar();
    expect(gpeSegar($a)->status_email)->toBe(FmsOutbox::FAILED_RETRYABLE)
        ->and(gpeSegar($a)->email_pesan_terakhir)->toBe(FmsAlasan::pesanGalatEmailKe(2))
        ->and($r2->dapat('diklaim'))->toBe(1)
        ->and($r2->berhenti)->toBeNull()
        ->and(FmsOutbox::query()->perluTindakan()->count())->toBe(0);

    gpeMaju(5);
    $r3 = gpePutar();
    $akhirA = gpeSegar($a);
    expect($akhirA->status_email)->toBe(FmsOutbox::NEEDS_ADMIN)
        ->and($akhirA->email_pesan_terakhir)->toBe(FmsAlasan::PESAN_GALAT_PROGRAM_EMAIL)
        ->and($akhirA->email_pesan_terakhir)->toBe('Terjadi galat program berulang saat mengirim email. Hubungi developer; setelah diperbaiki, gunakan Kirim ulang email.')
        ->and($akhirA->email_locked_until)->toBeNull()
        ->and($akhirA->email_next_attempt_at)->toBeNull()
        ->and($akhirA->email_percobaan)->toBe(0)
        ->and($akhirA->email_sent_at)->toBeNull()
        // status sinkron ke FMS tidak ikut gagal hanya karena email bermasalah
        ->and($akhirA->status_sinkron)->toBe(FmsOutbox::SENT)
        ->and($r3->dapat('perlu_admin'))->toBe(1)
        ->and(FmsOutbox::query()->perluTindakan()->pluck('id')->all())->toBe([$a->id]);

    // Tidak pernah ada email ke A; sesudah eskalasi tidak dicoba lagi walau jam melompat jauh.
    Mail::assertSent(InvoicePesertaMail::class, 2);
    $pdfSebelum = count($rekam);

    foreach ([1, 5, 60, 60 * 24, 60 * 24 * 8] as $maju) {
        gpeMaju($maju);
        gpePutar();
    }

    expect(count($rekam))->toBe($pdfSebelum)->and(gpeSegar($a)->status_email)->toBe(FmsOutbox::NEEDS_ADMIN);
    Mail::assertSent(InvoicePesertaMail::class, 2);
});

it('galat sementara di sela (PDF belum ada di FMS) memutus rangkaian dan tidak ikut dihitung; email_percobaan hanya menghitung percobaan sungguhan', function () {
    $racun = gpeBaris('Peserta Racun');
    $sakelar = gpeRacun($racun);
    FX::palsukan([FX::pdf()]);

    gpePutar(); // galat program ke-1
    expect(gpeSegar($racun)->email_pesan_terakhir)->toBe(FmsAlasan::pesanGalatEmailKe(1))->and(gpeSegar($racun)->email_percobaan)->toBe(0);

    // Gangguan sementara: riwayat PDF dapat ditulis (bug tidak muncul di jalur ini); backoff biasa menimpa pesan.
    $sakelar['hidup'] = false;
    FX::palsukan([FX::galat(404, 'INVOICE_NOT_FOUND')]);
    gpeMaju(5);
    gpePutar();
    $setelahGangguan = gpeSegar($racun);
    expect($setelahGangguan->status_email)->toBe(FmsOutbox::FAILED_RETRYABLE)
        ->and($setelahGangguan->email_pesan_terakhir)->toContain('belum tersedia')
        ->and(FmsAlasan::hitungGalatEmail($setelahGangguan->email_pesan_terakhir))->toBe(0)
        // hanya percobaan sungguhan yang dihitung: dua galat program tidak menaikkan email_percobaan
        ->and($setelahGangguan->email_percobaan)->toBe(1);

    // Rangkaian dimulai dari awal: bila gangguan tadi ikut dihitung (atau hitungan lama bertahan), baris ini sudah
    // NEEDS_ADMIN pada galat ke-2.
    $sakelar['hidup'] = true;
    FX::palsukan([FX::pdf()]);
    gpeMaju(60);
    gpePutar();
    expect(gpeSegar($racun)->email_pesan_terakhir)->toBe(FmsAlasan::pesanGalatEmailKe(1));
    gpeMaju(5);
    gpePutar();
    expect(gpeSegar($racun)->status_email)->toBe(FmsOutbox::FAILED_RETRYABLE)->and(gpeSegar($racun)->email_pesan_terakhir)->toBe(FmsAlasan::pesanGalatEmailKe(2));
    gpeMaju(5);
    gpePutar();
    expect(gpeSegar($racun)->status_email)->toBe(FmsOutbox::NEEDS_ADMIN)->and(gpeSegar($racun)->email_percobaan)->toBe(1);
});

it('galat program SEBELUM PDF (pemuatan pesanan) juga dihitung per baris dan tidak menghalangi baris lain', function () {
    $racun = gpeBaris('Peserta Racun');
    $b = gpeBaris('Peserta B');
    FX::palsukan([FX::pdf()]);

    // Pra-cek membaca buku pembayaran: meledak hanya untuk buku milik baris racun.
    PembayaranPesanan::retrieved(function (PembayaranPesanan $buku) use ($racun) {
        if ($buku->id === $racun->pembayaran_pesanan_id) {
            throw new LogicException('galat uji sebelum PDF');
        }
    });

    $ringkasan = gpePutar();

    expect(gpeSegar($racun)->email_pesan_terakhir)->toBe(FmsAlasan::pesanGalatEmailKe(1))
        ->and(gpeSegar($b)->status_email)->toBe(FmsOutbox::SENT)
        ->and($ringkasan->dapat('galat'))->toBe(1)
        ->and($ringkasan->berhenti)->toBeNull();

    PembayaranPesanan::flushEventListeners();
});

it('hasil yang ditulis proses lain menang: galat program pada klaim yang sudah diambil alih tidak dihitung', function () {
    $racun = gpeBaris('Peserta Racun');
    $b = gpeBaris('Peserta B');
    FX::palsukan([FX::pdf()]);

    // Proses lain mengambil alih baris di tengah kirim (nilai email_percobaan berubah), lalu proses ini meledak.
    FmsOutboxPercobaan::creating(function (FmsOutboxPercobaan $riwayat) use ($racun) {
        if ((int) $riwayat->fms_outbox_id === $racun->id && $riwayat->tipe === FmsOutboxPercobaan::TIPE_PDF) {
            FmsOutbox::query()->whereKey($racun->id)->update(['email_percobaan' => 7]);

            throw new RuntimeException('galat uji');
        }
    });

    $ringkasan = gpePutar();

    $segar = gpeSegar($racun);
    expect($segar->email_percobaan)->toBe(7)
        ->and($segar->status_email)->toBe(FmsOutbox::SENDING)
        ->and($segar->email_pesan_terakhir)->toBeNull()
        ->and(gpeSegar($b)->status_email)->toBe(FmsOutbox::SENT)
        ->and($ringkasan->dapat('perlu_admin'))->toBe(0);
});

// ---------------------------------------------------------------------------------------------------------------------
// Batas lima galat per putaran
// ---------------------------------------------------------------------------------------------------------------------

it('batas lima galat program per putaran: sampai empat putaran lanjut, pada galat ke-5 putaran berhenti dan baris sisanya tidak disentuh', function (int $jumlahRacun, bool $berhentiDiharapkan) {
    $racun = collect(range(1, $jumlahRacun))->map(fn (int $i) => gpeBaris('Racun '.$i));
    $sehat1 = gpeBaris('Sehat 1');
    $sehat2 = gpeBaris('Sehat 2');
    $racun->each(fn (FmsOutbox $r) => gpeRacun($r));
    FX::palsukan([FX::pdf()]);
    $log = gpeLogUji();

    $ringkasan = gpePutar();

    expect($ringkasan->dapat('galat'))->toBe(min($jumlahRacun, 5))
        ->and($ringkasan->berhenti)->toBe($berhentiDiharapkan ? FmsRingkasan::BERHENTI_GALAT : null);

    foreach ($racun->take(5) as $r) {
        expect(gpeSegar($r)->email_pesan_terakhir)->toBe(FmsAlasan::pesanGalatEmailKe(1))->and(gpeSegar($r)->email_locked_until)->toBeNull();
    }

    if ($berhentiDiharapkan) {
        foreach ($racun->skip(5)->concat([$sehat1, $sehat2]) as $sisa) {
            expect(gpeSegar($sisa)->status_email)->toBe(FmsOutbox::PENDING)->and(gpeSegar($sisa)->email_percobaan)->toBe(0)
                ->and(gpeSegar($sisa)->email_locked_until)->toBeNull()->and(gpeSegar($sisa)->email_pesan_terakhir)->toBeNull();
        }

        expect($ringkasan->dapat('diklaim'))->toBe(5)->and($ringkasan->dapat('terkirim'))->toBe(0)
            ->and(gpeTeksLog($log))->toContain('putaran kirim-email dihentikan');
        Mail::assertNothingSent();

        // Putaran berikutnya tidak kelaparan: lima racun pertama menunggu jadwal, jadi yang tersisa dikerjakan.
        $berikut = gpePutar();
        expect($berikut->dapat('terkirim'))->toBe(2)->and($berikut->berhenti)->toBeNull()
            ->and($berikut->dapat('galat'))->toBe(max(0, $jumlahRacun - 5))
            ->and(gpeSegar($sehat1)->status_email)->toBe(FmsOutbox::SENT)->and(gpeSegar($sehat2)->status_email)->toBe(FmsOutbox::SENT);
    } else {
        expect($ringkasan->dapat('terkirim'))->toBe(2)->and(gpeSegar($sehat1)->status_email)->toBe(FmsOutbox::SENT)
            ->and(gpeSegar($sehat2)->status_email)->toBe(FmsOutbox::SENT)->and(gpeTeksLog($log))->not->toContain('putaran kirim-email dihentikan');
        Mail::assertSent(InvoicePesertaMail::class, 2);
    }
})->with([
    'empat racun (di bawah batas)' => [4, false],
    'lima racun (tepat pada batas)' => [5, true],
    'enam racun (melewati batas)' => [6, true],
]);

// ---------------------------------------------------------------------------------------------------------------------
// Galat infrastruktur: tetap berhenti, tidak menghitung
// ---------------------------------------------------------------------------------------------------------------------

it('galat basis data (QueryException koneksi putus atau deadlock) menghentikan putaran dan tidak pernah mengeskalasi baris', function (string $jenis) {
    $a = gpeBaris('Peserta A');
    $b = gpeBaris('Peserta B');
    $c = gpeBaris('Peserta C');

    $driver = new PDOException($jenis === 'deadlock' ? 'SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock' : 'SQLSTATE[HY000]: General error: 2006 MySQL server has gone away');
    $driver->errorInfo = $jenis === 'deadlock' ? ['40001', 1213, 'Deadlock found'] : ['HY000', 2006, 'MySQL server has gone away'];
    $sakelar = gpeRacun($a, new QueryException('mysql', 'insert into `fms_outbox_percobaan` (...) values (?)', ['Budi Santoso'], $driver));
    $rekam = FX::palsukan([FX::pdf()]);

    $ringkasan = gpePutar();

    $segar = gpeSegar($a);
    expect($ringkasan->berhenti)->toBe(FmsRingkasan::BERHENTI_GALAT)
        ->and($ringkasan->dapat('galat'))->toBe(1)
        ->and(gpeSegar($b)->status_email)->toBe(FmsOutbox::PENDING)
        ->and(gpeSegar($c)->status_email)->toBe(FmsOutbox::PENDING)
        ->and(count($rekam))->toBe(1)
        ->and($segar->status_email)->toBe(FmsOutbox::SENDING)
        ->and($segar->email_locked_until)->toBeNull()
        ->and($segar->email_percobaan)->toBe(0)
        ->and($segar->email_pesan_terakhir)->toBeNull();

    // Berapa pun kali database bermasalah, tidak ada eskalasi.
    foreach (range(1, 6) as $ulang) {
        gpeMaju(5);
        expect(gpePutar()->berhenti)->toBe(FmsRingkasan::BERHENTI_GALAT);
    }

    expect(gpeSegar($a)->email_pesan_terakhir)->toBeNull()->and(gpeSegar($a)->email_percobaan)->toBe(0)
        ->and(FmsOutbox::query()->perluTindakan()->count())->toBe(0);

    // Database pulih: semua baris terkirim, termasuk yang dilepas.
    $sakelar['hidup'] = false;
    gpeMaju(1);
    expect(gpePutar()->dapat('terkirim'))->toBe(3)->and(gpeSegar($a)->status_email)->toBe(FmsOutbox::SENT);
})->with(['koneksi putus' => ['putus'], 'deadlock' => ['deadlock']]);

it('galat infrastruktur di sela tidak menghabiskan jatah dan tidak memutus rangkaian galat program baris itu', function () {
    $racun = gpeBaris('Peserta Racun');
    $program = gpeRacun($racun);
    FX::palsukan([FX::pdf()]);

    gpePutar();
    expect(gpeSegar($racun)->email_pesan_terakhir)->toBe(FmsAlasan::pesanGalatEmailKe(1));

    $program['hidup'] = false;
    $infra = gpeRacun($racun, new PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away'));
    gpeMaju(5);
    expect(gpePutar()->berhenti)->toBe(FmsRingkasan::BERHENTI_GALAT)
        ->and(gpeSegar($racun)->email_pesan_terakhir)->toBe(FmsAlasan::pesanGalatEmailKe(1))
        ->and(gpeSegar($racun)->email_percobaan)->toBe(0);

    $infra['hidup'] = false;
    $program['hidup'] = true;
    gpeMaju(1);
    gpePutar();
    expect(gpeSegar($racun)->email_pesan_terakhir)->toBe(FmsAlasan::pesanGalatEmailKe(2));
    gpeMaju(5);
    gpePutar();
    expect(gpeSegar($racun)->status_email)->toBe(FmsOutbox::NEEDS_ADMIN)->and(gpeSegar($racun)->email_pesan_terakhir)->toBe(FmsAlasan::PESAN_GALAT_PROGRAM_EMAIL);
});

it('bila pencatatan galat itu sendiri gagal, database dianggap bermasalah: putaran berhenti dan baris tidak dieskalasi', function () {
    $racun = gpeBaris('Peserta Racun');
    $b = gpeBaris('Peserta B');
    FX::palsukan([FX::pdf()]);
    gpeRacun($racun);

    // Penulisan hasil galat (UPDATE ... SET status_email = FAILED_RETRYABLE, email_pesan_terakhir = ...) gagal karena database.
    // Pengutip identifier berbeda (SQLite "x", MariaDB `x`): dibuang dulu supaya pola yang sama berlaku di keduanya.
    DB::beforeExecuting(function (string $sql) {
        $polos = str_replace(['"', '`'], '', $sql);

        if (str_contains($polos, 'update fms_outbox set') && str_contains($polos, 'email_pesan_terakhir') && str_contains($polos, 'email_next_attempt_at')) {
            throw new PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away');
        }
    });

    $ringkasan = gpePutar();

    expect($ringkasan->berhenti)->toBe(FmsRingkasan::BERHENTI_GALAT)
        ->and(gpeSegar($b)->status_email)->toBe(FmsOutbox::PENDING)
        ->and(gpeSegar($racun)->status_email)->toBe(FmsOutbox::SENDING)
        ->and(gpeSegar($racun)->email_pesan_terakhir)->toBeNull();
});

// ---------------------------------------------------------------------------------------------------------------------
// Terlihat sebagai "perlu tindakan" dan jalur admin
// ---------------------------------------------------------------------------------------------------------------------

it('email yang dieskalasi muncul di "Email perlu tindakan": scope, badge sidebar, filter daftar pendaftar, dan halaman Sinkron FMS', function () {
    $racun = gpeBaris('Peserta Racun');
    gpeBaris('Peserta Lancar');
    gpeRacun($racun);
    FX::palsukan([FX::pdf()]);

    gpeEskalasikan($racun);

    expect(FmsOutbox::query()->perluTindakan()->pluck('id')->all())->toBe([$racun->id]);

    $html = $this->actingAs($this->admin)->get(route('admin.pesan-program.index'))->assertOk()->getContent();
    expect($html)->toMatch('/data-badge-fms="menu"[^>]*>\s*1\s*</');

    $halaman = $this->actingAs($this->admin)->get(route('admin.fms.index'))->assertOk();
    $halaman->assertSee('data-total-fms="1"', false)
        ->assertSee('Email perlu tindakan')
        ->assertSee('Terjadi galat program berulang saat mengirim email. Hubungi developer; setelah diperbaiki, gunakan Kirim ulang email.', false)
        ->assertSee(route('admin.fms.email-ulang', $racun), false);
});

it('Kirim ulang email mereset hitungan (pada galat ke-2 maupun setelah eskalasi): galat berikutnya mulai dari 1 lagi', function (bool $sampaiEskalasi) {
    $racun = gpeBaris('Peserta Racun');
    $sakelar = gpeRacun($racun);
    FX::palsukan([FX::pdf()]);

    if ($sampaiEskalasi) {
        gpeEskalasikan($racun);
    } else {
        gpePutar();
        gpeMaju(5);
        gpePutar();
        expect(gpeSegar($racun)->email_pesan_terakhir)->toBe(FmsAlasan::pesanGalatEmailKe(2));
    }

    $this->actingAs($this->admin)->post(route('admin.fms.email-ulang', $racun), ['kembali' => 'daftar'])->assertSessionHas('success');

    $setelahUlang = gpeSegar($racun);
    expect($setelahUlang->status_email)->toBe(FmsOutbox::PENDING)
        ->and($setelahUlang->email_pesan_terakhir)->toBeNull()
        ->and($setelahUlang->email_percobaan)->toBe(0);

    // Bug masih ada: galat ke-1 lagi, BUKAN langsung NEEDS_ADMIN.
    gpePutar();
    expect(gpeSegar($racun)->status_email)->toBe(FmsOutbox::FAILED_RETRYABLE)->and(gpeSegar($racun)->email_pesan_terakhir)->toBe(FmsAlasan::pesanGalatEmailKe(1));

    // Bug diperbaiki: email terkirim.
    $sakelar['hidup'] = false;
    gpeMaju(5);
    gpePutar();
    expect(gpeSegar($racun)->status_email)->toBe(FmsOutbox::SENT)->and(gpeSegar($racun)->email_pesan_terakhir)->toBeNull();
    Mail::assertSent(InvoicePesertaMail::class, 1);
})->with([
    'pada galat ke-2 (FAILED_RETRYABLE)' => [false],
    'setelah dieskalasi (NEEDS_ADMIN)' => [true],
]);

it('Tandai ditangani manual pada email yang macet karena galat program: DILEWATI dan tidak pernah dikerjakan pengirim lagi', function () {
    $racun = gpeBaris('Peserta Racun');
    gpeRacun($racun);
    $rekam = FX::palsukan([FX::pdf()]);
    gpeEskalasikan($racun);
    $posSebelum = count($rekam);

    $this->actingAs(F::superAdmin())->post(route('admin.fms.selesai', $racun), ['kembali' => 'daftar', 'alasan' => 'Email sudah dikirim manual oleh admin'])
        ->assertSessionHas('success');

    expect(gpeSegar($racun)->status_email)->toBe(FmsOutbox::EMAIL_DILEWATI)->and(FmsOutbox::query()->perluTindakan()->count())->toBe(0);

    foreach ([5, 60, 60 * 24] as $maju) {
        gpeMaju($maju);
        gpePutar();
    }

    expect(count($rekam))->toBe($posSebelum)->and(gpeSegar($racun)->status_email)->toBe(FmsOutbox::EMAIL_DILEWATI);
    Mail::assertNothingSent();
});

// ---------------------------------------------------------------------------------------------------------------------
// Privasi dan command
// ---------------------------------------------------------------------------------------------------------------------

it('tidak ada pesan galat mentah atau data pribadi di log, email_pesan_terakhir, maupun riwayat', function () {
    $racun = gpeBaris('Peserta Racun');
    gpeRacun($racun);
    $log = gpeLogUji();
    FX::palsukan([FX::pdf()]);

    gpeEskalasikan($racun);
    gpeMaju(5);
    gpePutar();

    $segar = gpeSegar($racun);
    $teks = gpeTeksLog($log)
        .json_encode([$segar->email_pesan_terakhir, $segar->makeVisible('payload')->only(['alasan', 'pesan_terakhir', 'email_pesan_terakhir'])])
        .json_encode(FmsOutboxPercobaan::query()->get()->toArray());

    expect($teks)->not->toContain('budi@example.com')->not->toContain('Budi Santoso')->not->toContain('081234567890')
        ->not->toContain('galat uji')->not->toContain('RuntimeException:')
        ->not->toContain(FX::RAHASIA)->not->toContain(FX::KEY_ID)->not->toContain('gpe')
        // Yang dicatat: uuid pesanan dan KELAS pengecualian saja.
        ->and($teks)->toContain($racun->order_uuid)->toContain('RuntimeException')->toContain('mencapai batas');
});

it('fms:kirim-email: galat program per baris tampil di ringkasan dengan exit code 0; eskalasi dan batas lima galat tampil sebagai perlu_admin dan berhenti', function () {
    $a = gpeBaris('Peserta A');
    gpeBaris('Peserta B');
    gpeRacun($a);
    FX::palsukan([FX::pdf()]);

    $this->artisan('fms:kirim-email')->expectsOutput('FMS kirim-email: diklaim=2, galat=1, terkirim=1')->doesntExpectOutputToContain('berhenti')->assertExitCode(0);

    gpeMaju(5);
    $this->artisan('fms:kirim-email')->expectsOutput('FMS kirim-email: diklaim=1, galat=1')->assertExitCode(0);
    gpeMaju(5);
    $this->artisan('fms:kirim-email')->expectsOutput('FMS kirim-email: diklaim=1, galat=1, perlu_admin=1')->doesntExpectOutputToContain('berhenti')->assertExitCode(0);

    expect(gpeSegar($a)->status_email)->toBe(FmsOutbox::NEEDS_ADMIN);

    foreach (range(1, 5) as $i) {
        gpeRacun(gpeBaris('Racun lain '.$i));
    }

    FX::palsukan([FX::pdf()]);
    $this->artisan('fms:kirim-email')->expectsOutput('FMS kirim-email: diklaim=5, galat=5 (berhenti: galat)')->assertExitCode(0);
});
