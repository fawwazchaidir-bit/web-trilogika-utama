<?php

use App\Models\FmsOutbox;
use App\Models\FmsOutboxPercobaan;
use App\Models\PembayaranPesanan;
use App\Models\ProgramSchedule;
use App\Services\Fms\FmsBackoff;
use App\Services\Fms\FmsKirimUlang;
use App\Services\Fms\FmsKirimUlangDitolak;
use App\Services\Payment\MidtransPaymentService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Mockery\MockInterface;
use Tests\Support\FmsFixtures as FX;
use Tests\Support\PembayaranFixtures as F;

/**
 * Layanan "Kirim ulang": kunci idempotensi baru wp:<externalId>:r<n> (hasil 4xx disimpan FMS 7 hari per kunci), badan
 * beku yang sama persis atau dibangun ulang dari data terkini, penolakan pada status yang salah, klik ganda, dan jalur
 * "Finance sudah Proses ulang" (200). Tombol dan otorisasinya milik tahap UI; layanan hanya menyiapkan baris, pengiriman
 * dilakukan fms:kirim-outbox. Tidak ada jaringan nyata.
 */
beforeEach(function () {
    F::siapkanPeran();
    Cache::flush();
    config(['midtrans.server_key' => 'SB-Mid-server-TEST']);
    app()->instance(FmsBackoff::class, new FmsBackoff(fn () => 0.5));
    $this->travelTo(Carbon::parse('2026-12-08 10:00:00', 'Asia/Jakarta'));
});

function ulangKirim(): void
{
    Artisan::call('fms:kirim-outbox');
}

function ulangSegar(FmsOutbox $baris): FmsOutbox
{
    return FmsOutbox::query()->findOrFail($baris->id);
}

/** Baris yang sudah dikirim dan ditolak FMS dengan alasan tertentu (NEEDS_ADMIN, payload beku ada). */
function ulangDitolak(string $status = 'CONFLICT', int $http = 409, string $reason = 'ACCOUNT_NOT_CONFIGURED', array $atribut = []): FmsOutbox
{
    $baris = FX::outboxSiap('FULL', $atribut);
    FX::palsukan([FX::galat($http, $status, $reason)]);
    ulangKirim();

    return ulangSegar($baris);
}

function ulangLayanan(): FmsKirimUlang
{
    return app(FmsKirimUlang::class);
}

it('kirim ulang: kunci :r2, status PENDING, badan beku yang sama persis, urutan backoff baru, tercatat siapa yang menekan', function () {
    $admin = F::admin();
    $baris = ulangDitolak();

    expect($baris->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN)->and($baris->percobaan)->toBe(1);

    $hasil = ulangLayanan()->kirimUlang($baris, $admin);
    $catatan = FmsOutboxPercobaan::query()->where('tipe', 'ULANG')->sole();

    expect($hasil->status_sinkron)->toBe(FmsOutbox::PENDING)
        ->and($hasil->resend_seq)->toBe(2)
        ->and($hasil->idempotency_key)->toBe('wp:midtrans:'.$baris->order_uuid.':r2')
        ->and($hasil->payload)->toBe($baris->payload)
        ->and($hasil->payload_sha256)->toBe($baris->payload_sha256)
        ->and($hasil->percobaan)->toBe(0)
        ->and($hasil->alasan)->toBeNull()
        ->and($hasil->pesan_terakhir)->toBeNull()
        ->and($hasil->next_attempt_at->equalTo(now()))->toBeTrue()
        ->and($hasil->dibuat_ulang_oleh)->toBe($admin->id)
        ->and($catatan->oleh)->toBe($admin->id)
        ->and($catatan->idempotency_key)->toBe('wp:midtrans:'.$baris->order_uuid.':r2')
        ->and($catatan->ringkasan)->toContain('data beku yang sama');
});

it('kirim ulang dikirim oleh command dengan kunci :r2 dan badan identik; ulang lagi menjadi :r3', function () {
    $baris = ulangDitolak();
    $asli = $baris->payload;

    ulangLayanan()->kirimUlang($baris, F::admin());
    $rekam = FX::palsukan([FX::galat(422, 'VALIDATION', 'PRICE_MISMATCH')]);
    ulangKirim();

    $dua = ulangSegar($baris);
    expect($rekam)->toHaveCount(1)
        ->and($rekam[0]->header('Idempotency-Key'))->toBe(['wp:midtrans:'.$baris->order_uuid.':r2'])
        ->and($rekam[0]->body())->toBe($asli)
        ->and($dua->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN)
        ->and($dua->alasan)->toBe('PRICE_MISMATCH');

    ulangLayanan()->kirimUlang($dua, F::admin());
    $rekam3 = FX::palsukan([FX::sukses(201)]);
    ulangKirim();

    expect($rekam3[0]->header('Idempotency-Key'))->toBe(['wp:midtrans:'.$baris->order_uuid.':r3'])
        ->and($rekam3[0]->body())->toBe($asli)
        ->and(ulangSegar($baris)->status_sinkron)->toBe(FmsOutbox::SENT)
        ->and(ulangSegar($baris)->resend_seq)->toBe(3);
});

it('Finance sudah "Proses ulang" di FMS: kirim ulang dengan kunci baru mendapat 200 -> SENT, lalu email PENDING bila email menyala', function () {
    config(['fms.email_enabled' => true]);
    $baris = ulangDitolak();

    ulangLayanan()->kirimUlang($baris, F::admin());
    FX::palsukan([FX::sukses(200, ['documentType' => 'KWITANSI', 'paymentStatus' => 'PAID', 'number' => '00458'])]);
    ulangKirim();

    $segar = ulangSegar($baris);
    expect($segar->status_sinkron)->toBe(FmsOutbox::SENT)
        ->and($segar->last_http_status)->toBe(200)
        ->and($segar->fms_document_type)->toBe('KWITANSI')
        ->and($segar->fms_invoice_number)->toBe('00458')
        ->and($segar->status_email)->toBe(FmsOutbox::PENDING);
});

it('hanya NEEDS_ADMIN, IGNORED, dan FAILED_RETRYABLE yang boleh dikirim ulang; status lain ditolak tanpa mengubah apa pun', function (string $status) {
    $baris = FX::outboxSiap();
    DB::table('fms_outbox')->where('id', $baris->id)->update(['status_sinkron' => $status]);

    expect(fn () => ulangLayanan()->kirimUlang(ulangSegar($baris), F::admin()))
        ->toThrow(FmsKirimUlangDitolak::class, $status);

    $segar = ulangSegar($baris);
    expect($segar->resend_seq)->toBe(1)
        ->and($segar->idempotency_key)->toBe('wp:midtrans:'.$baris->order_uuid)
        ->and(FmsOutboxPercobaan::query()->count())->toBe(0);
})->with([FmsOutbox::PENDING, FmsOutbox::SENDING, FmsOutbox::SENT, FmsOutbox::DISMISSED]);

it('IGNORED dan FAILED_RETRYABLE boleh dikirim ulang', function (string $status) {
    $baris = FX::outboxSiap();
    DB::table('fms_outbox')->where('id', $baris->id)->update(['status_sinkron' => $status, 'next_attempt_at' => now()->addDay()]);

    $hasil = ulangLayanan()->kirimUlang(ulangSegar($baris), F::admin());

    expect($hasil->status_sinkron)->toBe(FmsOutbox::PENDING)
        ->and($hasil->resend_seq)->toBe(2)
        ->and($hasil->next_attempt_at->equalTo(now()))->toBeTrue();
})->with([FmsOutbox::IGNORED, FmsOutbox::FAILED_RETRYABLE]);

it('klik ganda: klik kedua pada baris yang sudah PENDING ditolak dan tidak menaikkan kunci lagi', function () {
    $baris = ulangDitolak();

    ulangLayanan()->kirimUlang($baris, F::admin());

    expect(fn () => ulangLayanan()->kirimUlang($baris, F::admin()))->toThrow(FmsKirimUlangDitolak::class)
        ->and(ulangSegar($baris)->resend_seq)->toBe(2);
});

it('bangun ulang setelah data diperbaiki: payload baru dari data terkini, kunci :r2, dan itulah yang dikirim', function () {
    $baris = ulangDitolak(reason: 'PRICE_MISMATCH', http: 422, status: 'VALIDATION');
    DB::table('pesan_programs')->where('id', $baris->pesan_program_id)->update(['nama' => 'Budi Santoso Baru']);

    $hasil = ulangLayanan()->kirimUlang($baris, F::superAdmin(), bangunUlang: true);

    expect($hasil->payload)->not->toBe($baris->payload)
        ->and($hasil->payload)->toContain('Budi Santoso Baru')
        ->and($hasil->payload_sha256)->toBe(hash('sha256', $hasil->payload))
        ->and(FmsOutboxPercobaan::query()->where('tipe', 'ULANG')->sole()->ringkasan)->toContain('dibangun ulang');

    $rekam = FX::palsukan([FX::sukses()]);
    ulangKirim();

    expect($rekam[0]->body())->toBe($hasil->payload)
        ->and($rekam[0]->header('Idempotency-Key'))->toBe(['wp:midtrans:'.$baris->order_uuid.':r2']);
});

it('email tidak valid: kirim ulang ditolak selama data masih salah (alasan terbaru tersimpan), berhasil setelah diperbaiki', function () {
    $baris = FX::outboxSiap('FULL', ['email' => 'bukan-email']);

    expect($baris->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN)->and($baris->alasan)->toBe('EMAIL_TIDAK_VALID')->and($baris->payload)->toBeNull();

    expect(fn () => ulangLayanan()->kirimUlang($baris, F::admin()))
        ->toThrow(FmsKirimUlangDitolak::class, 'Email peserta');

    $masihSalah = ulangSegar($baris);
    expect($masihSalah->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN)
        ->and($masihSalah->resend_seq)->toBe(1)
        ->and($masihSalah->idempotency_key)->toBe('wp:midtrans:'.$baris->order_uuid);

    DB::table('pesan_programs')->where('id', $baris->pesan_program_id)->update(['email' => 'Baru@Example.com']);
    $hasil = ulangLayanan()->kirimUlang($masihSalah, F::superAdmin());

    expect($hasil->status_sinkron)->toBe(FmsOutbox::PENDING)
        ->and($hasil->resend_seq)->toBe(2)
        ->and($hasil->payload)->toContain('"email":"baru@example.com"');

    $rekam = FX::palsukan([FX::sukses()]);
    ulangKirim();

    expect($rekam[0]->body())->toContain('baru@example.com')->and(ulangSegar($baris)->status_sinkron)->toBe(FmsOutbox::SENT);
});

it('PROGRAM_PERIOD_REQUIRED: jadwal diperbaiki di web, bangun ulang membawa scheduleStart/End, dikirim dengan kunci baru', function () {
    $program = F::program();
    $jadwal = ProgramSchedule::query()->create(['program_id' => $program->id, 'start_time' => '2027-02-15 09:00:00', 'end_time' => null, 'status' => 'open']);
    $baris = ulangDitolak('VALIDATION', 422, 'PROGRAM_PERIOD_REQUIRED', ['id_program' => $program->id, 'program_schedule_id' => $jadwal->id]);

    expect(json_decode($baris->payload, true)['registration']['program'])->not->toHaveKeys(['scheduleStart', 'scheduleEnd']);

    DB::table('program_schedules')->where('id', $jadwal->id)->update(['end_time' => '2027-02-19 16:00:00']);
    $hasil = ulangLayanan()->kirimUlang($baris, F::superAdmin(), bangunUlang: true);
    $program = json_decode($hasil->payload, true)['registration']['program'];

    expect($program['scheduleStart'])->toBe('2027-02-15')
        ->and($program['scheduleEnd'])->toBe('2027-02-19')
        ->and($hasil->idempotency_key)->toBe('wp:midtrans:'.$baris->order_uuid.':r2');
});

it('bangun ulang mengambil id transaksi dari Midtrans bila buku lama tidak menyimpannya; gagal ambil = ditolak', function () {
    $baris = FX::outboxSiap();
    DB::table('pembayaran_pesanan')->where('id', $baris->pembayaran_pesanan_id)->update(['midtrans_transaction_id' => null, 'midtrans_transaction_status' => null]);
    DB::table('fms_outbox')->where('id', $baris->id)->update(['status_sinkron' => FmsOutbox::NEEDS_ADMIN, 'payload' => null, 'payload_sha256' => null, 'alasan' => 'DATA_TIDAK_LENGKAP']);

    $this->partialMock(MidtransPaymentService::class, function (MockInterface $mock) {
        $mock->shouldReceive('fetchStatus')->once()->andThrow(new RuntimeException('jaringan putus'));
    });

    expect(fn () => ulangLayanan()->kirimUlang(ulangSegar($baris), F::superAdmin()))->toThrow(FmsKirimUlangDitolak::class, 'ID transaksi');
    expect(ulangSegar($baris)->resend_seq)->toBe(1);

    $this->partialMock(MidtransPaymentService::class, function (MockInterface $mock) {
        $mock->shouldReceive('fetchStatus')->once()->andReturn((object) ['transaction_id' => 'trx-dari-midtrans-001', 'transaction_status' => 'settlement', 'payment_type' => 'qris']);
    });

    $hasil = ulangLayanan()->kirimUlang(ulangSegar($baris), F::superAdmin());

    expect(json_decode($hasil->payload, true)['payment']['midtrans']['transactionId'])->toBe('trx-dari-midtrans-001');
});

it('baris tanpa pesanan atau buku sumber tidak dapat dibangun ulang', function () {
    $baris = ulangDitolak();
    DB::table('fms_outbox')->where('id', $baris->id)->update(['payload' => null]);
    Schema::disableForeignKeyConstraints();
    DB::table('pembayaran_pesanan')->where('id', $baris->pembayaran_pesanan_id)->delete();
    Schema::enableForeignKeyConstraints();

    expect(fn () => ulangLayanan()->kirimUlang(ulangSegar($baris), F::admin()))->toThrow(FmsKirimUlangDitolak::class, 'tidak ditemukan');
});

it('kirim ulang tidak menyentuh uang: pesanan dan buku pembayaran tetap persis', function () {
    $baris = ulangDitolak();
    $sebelum = [DB::table('pesan_programs')->where('id', $baris->pesan_program_id)->first(), DB::table('pembayaran_pesanan')->get()->toArray()];

    ulangLayanan()->kirimUlang($baris, F::admin(), true);

    $sesudah = [DB::table('pesan_programs')->where('id', $baris->pesan_program_id)->first(), DB::table('pembayaran_pesanan')->get()->toArray()];
    expect($sesudah)->toEqual($sebelum)->and(PembayaranPesanan::query()->count())->toBe(1);
});

it('kirim ulang tanpa pengguna (skrip/command) tetap berjalan, kolom pelaku kosong', function () {
    $baris = ulangDitolak();

    $hasil = ulangLayanan()->kirimUlang($baris);

    expect($hasil->dibuat_ulang_oleh)->toBeNull()->and($hasil->status_sinkron)->toBe(FmsOutbox::PENDING);
});

it('kunci idempotensi hasil kirim ulang selalu memenuhi pola FMS (8-128 karakter) walau urutan sudah besar', function () {
    $baris = ulangDitolak();
    DB::table('fms_outbox')->where('id', $baris->id)->update(['resend_seq' => 99998]);

    $hasil = ulangLayanan()->kirimUlang(ulangSegar($baris), F::admin());

    expect($hasil->idempotency_key)->toMatch('/^[A-Za-z0-9_.:-]{8,128}\z/')
        ->and(strlen($hasil->idempotency_key))->toBeLessThanOrEqual(128)
        ->and($hasil->idempotency_key)->toEndWith(':r99999');
});
