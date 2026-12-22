<?php

use App\Mail\InvoicePesertaMail;
use App\Models\FmsOutbox;
use App\Models\FmsOutboxPercobaan;
use App\Models\PesanProgram;
use App\Services\Fms\FmsBackoff;
use App\Services\Fms\FmsPayloadHasil;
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
 * "Perbaiki email peserta" (super-admin): satu-satunya jalan mengubah email sebuah pesanan dari panel, supaya keputusan
 * "email tidak sah = perlu tindakan admin" dapat dijalankan tanpa menyentuh database. Yang dijaga: wewenang, aturan email
 * yang sama dengan payload FMS, Activity Log (email lama dan baru hanya dalam bentuk tersamar, keputusan pemilik R-3), uang
 * tidak tersentuh, dan dua alur lanjutan (Bangun ulang & kirim untuk sinkron yang macet karena email, Kirim ulang email
 * untuk email yang macet).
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

function pbSegar(FmsOutbox $baris): FmsOutbox
{
    return FmsOutbox::query()->findOrFail($baris->id);
}

function pbPerbaiki(FmsOutbox $baris, string $email, $oleh = null): PesanProgram
{
    return app(FmsPenanganan::class)->perbaikiEmail($baris, $oleh ?? test()->superAdmin, $email);
}

function pbTolak(Closure $aksi): FmsPenangananDitolak
{
    try {
        $aksi();
    } catch (FmsPenangananDitolak $e) {
        return $e;
    }

    throw new PHPUnit\Framework\AssertionFailedError('Aksi seharusnya ditolak dengan FmsPenangananDitolak.');
}

it('super-admin memperbaiki email: tersimpan ternormalisasi, Activity Log memuat email lama dan baru dalam bentuk tersamar, riwayat tercatat', function () {
    $baris = FX::outboxSiap('FULL', ['email' => 'bukan-email']);

    $pesanan = pbPerbaiki($baris, '  Peserta.Baru@Example.COM ');
    $log = Activity::query()->where('event', FmsPenanganan::EVENT_EMAIL_PESERTA_DIPERBAIKI)->get();

    expect($pesanan->email)->toBe('peserta.baru@example.com')
        ->and(PesanProgram::query()->whereKey($baris->pesan_program_id)->value('email'))->toBe('peserta.baru@example.com')
        ->and($log)->toHaveCount(1)
        ->and($log[0]->causer_id)->toBe($this->superAdmin->id)
        ->and($log[0]->subject_type)->toBe(PesanProgram::class)
        ->and($log[0]->subject_id)->toBe($baris->pesan_program_id)
        ->and($log[0]->getExtraProperty('email_lama'))->toBe('-')
        ->and($log[0]->getExtraProperty('email_baru'))->toBe('p***@example.com')
        ->and($log[0]->getExtraProperty('email_diubah'))->toBeTrue()
        ->and($log[0]->getExtraProperty('order_uuid'))->toBe($baris->order_uuid)
        ->and($log[0]->getExtraProperty('outbox_id'))->toBe($baris->id)
        ->and(FmsOutboxPercobaan::query()->where('tipe', 'ULANG')->sole()->oleh)->toBe($this->superAdmin->id);
});

it('email lama yang berbentuk alamat juga tersamar: huruf pertama, tiga bintang, domain apa adanya, dan bendera email_diubah', function () {
    $baris = FX::outboxSiap('FULL', ['email' => 'Budi.Salah@Mail.Example.com']);

    pbPerbaiki($baris, 'budi.benar@example.com');
    $log = Activity::query()->where('event', FmsPenanganan::EVENT_EMAIL_PESERTA_DIPERBAIKI)->sole();

    expect($log->getExtraProperty('email_lama'))->toBe('B***@Mail.Example.com')
        ->and($log->getExtraProperty('email_baru'))->toBe('b***@example.com')
        ->and($log->getExtraProperty('email_diubah'))->toBeTrue()
        ->and($log->properties->keys()->sort()->values()->all())->toBe(['email_baru', 'email_diubah', 'email_lama', 'order_uuid', 'outbox_id']);
});

it('dua alamat berbeda yang tersamar sama tetap terbaca sebagai berganti lewat bendera email_diubah', function () {
    $baris = FX::outboxSiap('FULL', ['email' => 'budi.salah@example.com']);

    pbPerbaiki($baris, 'budi.benar@example.com');
    $log = Activity::query()->where('event', FmsPenanganan::EVENT_EMAIL_PESERTA_DIPERBAIKI)->sole();

    expect($log->getExtraProperty('email_lama'))->toBe($log->getExtraProperty('email_baru'))
        ->and($log->getExtraProperty('email_diubah'))->toBeTrue();
});

it('alamat email utuh (lama maupun baru) tidak ada di kolom mana pun pada tabel Activity Log, termasuk log otomatis model', function () {
    $baris = FX::outboxSiap('FULL', ['email' => 'Budi.Salah@Example.com']);

    pbPerbaiki($baris, '  Budi.Benar+Promo@Example.COM ');

    $isiLog = mb_strtolower((string) json_encode(DB::table((new Activity)->getTable())->get()->all(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    expect(DB::table((new Activity)->getTable())->count())->toBeGreaterThan(0)
        ->and($isiLog)->toContain('b***@example.com')
        ->and($isiLog)->not->toContain('budi.salah')->not->toContain('budi.benar')->not->toContain('udi.salah')->not->toContain('udi.benar')
        ->and($isiLog)->not->toContain('+promo')->not->toContain('salah@')->not->toContain('benar@');
});

it('riwayat percobaan tidak memuat alamat email (Activity Log hanya menyimpan bentuk tersamar)', function () {
    $baris = FX::outboxSiap('FULL', ['email' => 'bukan-email']);

    pbPerbaiki($baris, 'peserta.baru@example.com');

    expect(json_encode(FmsOutboxPercobaan::query()->get()->toArray()))->not->toContain('peserta.baru@example.com')->not->toContain('bukan-email');
});

it('lewat rute: pesan sukses, kolom teks outbox, dan keluaran halaman Log Aktivitas tidak memuat alamat utuh', function () {
    $baris = FX::outboxSiap('FULL', ['email' => 'Budi.Salah@Example.com']);

    $this->actingAs($this->superAdmin)
        ->post(route('admin.fms.perbaiki-email', $baris), ['_baris' => $baris->id, 'kembali' => 'detail', 'email' => 'Budi.Benar@Example.com'])
        ->assertSessionHas('success');

    $kolomTeks = mb_strtolower((string) json_encode(
        DB::table('fms_outbox')->where('id', $baris->id)->first(['alasan', 'pesan_terakhir', 'email_pesan_terakhir', 'catatan_penanganan']),
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
    ));
    $respons = $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'])
        ->get(route('admin.activity-log.index', ['event' => FmsPenanganan::EVENT_EMAIL_PESERTA_DIPERBAIKI, 'draw' => 1, 'start' => 0, 'length' => 10]))
        ->assertOk();
    $keluaranLog = mb_strtolower($respons->getContent());

    expect(mb_strtolower((string) session('success')))->not->toContain('budi.benar')->not->toContain('budi.salah')
        ->and($kolomTeks)->not->toContain('budi.benar')->not->toContain('budi.salah')
        ->and($respons->json('data.0.objek'))->toBe('PesanProgram #'.$baris->pesan_program_id)
        ->and($keluaranLog)->toContain('b***@example.com')->not->toContain('budi.benar')->not->toContain('budi.salah')->not->toContain('udi.');
});

it('admin biasa dan tamu ditolak (403), email tidak berubah, tanpa log', function () {
    $baris = FX::outboxSiap('FULL', ['email' => 'bukan-email']);

    expect(pbTolak(fn () => pbPerbaiki($baris, 'baru@example.com', $this->admin))->httpStatus)->toBe(403)
        ->and(pbTolak(fn () => pbPerbaiki($baris, 'baru@example.com', App\Models\User::factory()->create()))->httpStatus)->toBe(403)
        ->and(PesanProgram::query()->whereKey($baris->pesan_program_id)->value('email'))->toBe('bukan-email')
        ->and(Activity::query()->where('event', FmsPenanganan::EVENT_EMAIL_PESERTA_DIPERBAIKI)->count())->toBe(0);
});

it('email baru harus lolos aturan FMS yang sama dengan payload', function (string $email) {
    $baris = FX::outboxSiap('FULL', ['email' => 'bukan-email']);

    $e = pbTolak(fn () => pbPerbaiki($baris, $email));

    expect($e->kolom)->toBe('email')->and($e->httpStatus)->toBe(422)
        ->and(PesanProgram::query()->whereKey($baris->pesan_program_id)->value('email'))->toBe('bukan-email');
})->with([
    'kosong' => [''],
    'tanpa at' => ['peserta.example.com'],
    'tanpa domain' => ['peserta@'],
    'spasi di tengah' => ['pes erta@example.com'],
    'dua at' => ['a@b@example.com'],
    'lebih dari 200 karakter' => [str_repeat('a', 195).'@example.com'],
]);

it('email yang sama persis dengan yang tersimpan ditolak; perbedaan huruf besar atau spasi masih boleh dirapikan', function () {
    $baris = FX::outboxSiap('FULL', ['email' => 'Budi@Example.com']);

    $sama = pbPerbaiki($baris, 'budi@example.com');
    expect($sama->email)->toBe('budi@example.com');

    expect(pbTolak(fn () => pbPerbaiki($baris, 'budi@example.com'))->kolom)->toBe('email');
});

it('pesanan yang sudah dihapus tidak dapat diperbaiki emailnya', function () {
    $baris = FX::outboxSiap('FULL', ['email' => 'bukan-email']);
    PesanProgram::query()->whereKey($baris->pesan_program_id)->delete();

    expect(pbTolak(fn () => pbPerbaiki($baris, 'baru@example.com'))->getMessage())->toContain('dihapus');
});

it('uang tidak tersentuh: kolom pembayaran pesanan dan buku pembayaran sama persis, hanya email yang berubah', function () {
    $baris = FX::outboxSiap('DP', ['email' => 'bukan-email']);
    $sebelum = (array) DB::table('pesan_programs')->where('id', $baris->pesan_program_id)->first();
    $buku = DB::table('pembayaran_pesanan')->where('id', $baris->pembayaran_pesanan_id)->first();

    pbPerbaiki($baris, 'baru@example.com');

    $sesudah = (array) DB::table('pesan_programs')->where('id', $baris->pesan_program_id)->first();
    $berubah = array_keys(array_filter($sesudah, fn ($nilai, $kolom) => $nilai !== $sebelum[$kolom], ARRAY_FILTER_USE_BOTH));

    expect(array_values(array_diff($berubah, ['updated_at'])))->toBe(['email'])
        ->and(DB::table('pembayaran_pesanan')->where('id', $baris->pembayaran_pesanan_id)->first())->toEqual($buku);
});

// ---------------------------------------------------------------------------------------------------------------------
// Alur lanjutan
// ---------------------------------------------------------------------------------------------------------------------

it('alur 1: pendaftar beremail tidak sah -> NEEDS_ADMIN tanpa payload -> perbaiki email -> Bangun ulang & kirim -> SENT dengan email baru di badan', function () {
    $baris = FX::outboxSiap('FULL', ['email' => 'bukan-email']);

    expect($baris->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN)
        ->and($baris->alasan)->toBe(FmsPayloadHasil::EMAIL_TIDAK_VALID)
        ->and($baris->payload)->toBeNull()
        ->and(FmsPenanganan::langkahSetelahPerbaikiEmail($baris))->toContain('Bangun ulang & kirim');

    pbPerbaiki($baris, 'baru@example.com');
    $hasil = app(FmsPenanganan::class)->bangunUlangDanKirim(pbSegar($baris), $this->superAdmin);

    expect($hasil->status_sinkron)->toBe(FmsOutbox::PENDING)
        ->and($hasil->payload)->toContain('"email":"baru@example.com"')
        ->and($hasil->idempotency_key)->toBe('wp:midtrans:'.$baris->order_uuid.':r2');

    $rekam = FX::palsukan([FX::sukses(201)]);
    Artisan::call('fms:kirim-outbox');

    expect($rekam)->toHaveCount(1)
        ->and($rekam[0]->body())->toContain('"email":"baru@example.com"')->not->toContain('bukan-email')
        ->and($rekam[0]->header('Idempotency-Key'))->toBe(['wp:midtrans:'.$baris->order_uuid.':r2'])
        ->and(pbSegar($baris)->status_sinkron)->toBe(FmsOutbox::SENT);
});

it('alur 2: email peserta salah ketik tetapi lolos aturan -> invoice terkirim ke alamat salah -> perbaiki -> Kirim ulang email -> sampai ke alamat baru', function () {
    $baris = FX::outboxTerkirim('DP');
    FX::palsukan([FX::pdf()]);
    Artisan::call('fms:kirim-email');
    Mail::assertSent(InvoicePesertaMail::class, fn (InvoicePesertaMail $m) => $m->hasTo('budi@example.com'));

    $pesan = FmsPenanganan::langkahSetelahPerbaikiEmail(pbSegar($baris));
    expect($pesan)->toBeNull();

    pbPerbaiki($baris, 'budi.benar@example.com');
    app(FmsPenanganan::class)->kirimUlangEmail(pbSegar($baris), $this->admin, true);
    FX::palsukan([FX::pdf()]);
    Artisan::call('fms:kirim-email');

    Mail::assertSent(InvoicePesertaMail::class, 2);
    Mail::assertSent(InvoicePesertaMail::class, fn (InvoicePesertaMail $m) => $m->hasTo('budi.benar@example.com'));
});

it('alur 3: email peserta kosong saat email akan dikirim -> NEEDS_ADMIN -> perbaiki -> Kirim ulang email -> terkirim', function () {
    $baris = FX::outboxTerkirim('FULL');
    DB::table('pesan_programs')->where('id', $baris->pesan_program_id)->update(['email' => '']);
    FX::palsukan([FX::pdf()]);
    Artisan::call('fms:kirim-email');

    $macet = pbSegar($baris);
    expect($macet->status_email)->toBe(FmsOutbox::NEEDS_ADMIN)
        ->and(FmsPenanganan::langkahSetelahPerbaikiEmail($macet))->toContain('Kirim ulang email');
    Mail::assertNothingSent();

    pbPerbaiki($macet, 'peserta@example.com');
    app(FmsPenanganan::class)->kirimUlangEmail(pbSegar($baris), $this->admin);
    FX::palsukan([FX::pdf()]);
    Artisan::call('fms:kirim-email');

    Mail::assertSent(InvoicePesertaMail::class, fn (InvoicePesertaMail $m) => $m->hasTo('peserta@example.com'));
    expect(pbSegar($baris)->status_email)->toBe(FmsOutbox::SENT);
});

it('langkah lanjutan tidak disarankan untuk baris yang sehat atau sudah ditandai selesai', function () {
    $baris = FX::outboxTerkirim('FULL');

    expect(FmsPenanganan::langkahSetelahPerbaikiEmail($baris))->toBeNull();

    DB::table('fms_outbox')->where('id', $baris->id)->update(['status_sinkron' => FmsOutbox::DISMISSED]);
    expect(FmsPenanganan::langkahSetelahPerbaikiEmail(pbSegar($baris)))->toBeNull();
});
