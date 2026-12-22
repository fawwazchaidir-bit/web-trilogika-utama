<?php

use App\Models\FmsOutbox;
use App\Models\FmsOutboxPercobaan;
use App\Models\PesanProgram;
use App\Models\User;
use App\Services\Fms\FmsBackoff;
use App\Services\Fms\FmsPenanganan;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\FmsFixtures as FX;
use Tests\Support\PembayaranFixtures as F;

/**
 * Tampilan dan tombol admin sinkron FMS: lencana dan filter di daftar pendaftar, panel di detail pesanan, halaman "Sinkron
 * FMS: perlu tindakan", badge sidebar, hak akses per peran (403/200), jumlah query tanpa N+1, escape XSS, dan Activity Log.
 * Dengan bawaan (FMS mati) tampilan tidak berubah sama sekali. Tanpa jaringan nyata.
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

// ---------------------------------------------------------------------------------------------------------------------
// Bantu
// ---------------------------------------------------------------------------------------------------------------------

function adTamu(string $peran = 'guest'): User
{
    $user = User::factory()->create();
    $user->assignRole($peran);

    return $user;
}

function adSegar(FmsOutbox $baris): FmsOutbox
{
    return FmsOutbox::query()->findOrFail($baris->id);
}

/** Baris yang ditolak FMS permanen lewat jalur nyata (NEEDS_ADMIN, X-Request-Id req-galat-1, riwayat POST). */
function adDitolak(array $atribut = [], string $reason = 'BOOKS_CLOSED'): FmsOutbox
{
    $baris = FX::outboxSiap('FULL', $atribut);
    FX::palsukan([FX::galat(409, 'CONFLICT', $reason)]);
    Artisan::call('fms:kirim-outbox');

    return adSegar($baris);
}

/** Parameter DataTables seperti kolom di resources/views/pesan_program/index.blade.php (dengan kolom FMS). */
function adParam(array $tambahan = []): array
{
    $kolom = [
        ['data' => 'DT_RowIndex', 'orderable' => false, 'searchable' => false],
        ['data' => 'nama'],
        ['data' => 'created_at'],
        ['data' => 'program.title'],
        ['data' => 'pembayaran', 'orderable' => false, 'searchable' => false],
        ['data' => 'status'],
        ['data' => 'fms', 'orderable' => false, 'searchable' => false],
        ['data' => 'action', 'orderable' => false, 'searchable' => false],
    ];

    return array_merge([
        'draw' => 1,
        'start' => 0,
        'length' => 100,
        'search' => ['value' => '', 'regex' => 'false'],
        'columns' => array_map(fn ($k) => [
            'data' => $k['data'], 'name' => '',
            'searchable' => ($k['searchable'] ?? true) ? 'true' : 'false',
            'orderable' => ($k['orderable'] ?? true) ? 'true' : 'false',
            'search' => ['value' => '', 'regex' => 'false'],
        ], $kolom),
        'order' => [['column' => 2, 'dir' => 'desc']],
    ], $tambahan);
}

/** Ambil respons DataTable; kembalikan [respons, jumlah query total, jumlah query ke fms_outbox]. */
function adDaftar($uji, array $tambahan = [], string $rute = 'admin.pesan-program.index'): array
{
    app()->forgetInstance('datatables.request');
    app()->forgetInstance('datatables');

    DB::flushQueryLog();
    DB::enableQueryLog();
    $respons = $uji->actingAs($uji->admin)
        ->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'])
        ->get(route($rute).'?'.http_build_query(adParam($tambahan)));
    $log = DB::getQueryLog();
    DB::disableQueryLog();
    // Header ajax tidak boleh menular ke permintaan halaman berikutnya di tes yang sama.
    $uji->flushHeaders();

    return [$respons, count($log), count(array_filter($log, fn ($q) => str_contains($q['query'], 'fms_outbox')))];
}

function adBaris($respons, string $nama): array
{
    $baris = collect($respons->json('data'))->firstWhere('nama', $nama);
    expect($baris)->not->toBeNull("Baris '{$nama}' tidak ada di respons");

    return $baris;
}

function adNama($respons): array
{
    return collect($respons->json('data'))->pluck('nama')->sort()->values()->all();
}

function adHtmlKolom(array $baris): string
{
    return trim(preg_replace('/\s+/', ' ', strip_tags((string) $baris['fms'])));
}

/** Pesanan beremail unik dengan satu baris outbox pada status tertentu (status_email opsional). */
function adBarisStatus(string $nama, string $status, ?string $statusEmail = null, ?string $alasan = null): FmsOutbox
{
    static $urut = 0;
    $urut++;
    $baris = FX::outboxSiap('FULL', ['nama' => $nama, 'email' => "peserta{$urut}@example.com"], ['transaction_id' => 'trx-ad-'.$urut]);
    DB::table('fms_outbox')->where('id', $baris->id)->update(['status_sinkron' => $status, 'status_email' => $statusEmail, 'alasan' => $alasan, 'next_attempt_at' => null]);

    return adSegar($baris);
}

// ---------------------------------------------------------------------------------------------------------------------
// Bawaan (FMS mati): tampilan tidak berubah
// ---------------------------------------------------------------------------------------------------------------------

it('bawaan (FMS mati): tidak ada kolom, filter, menu sidebar, maupun query ke fms_outbox di daftar pendaftar', function () {
    expect(config('fms.enabled'))->toBeFalse();
    F::pesanan('FULL', ['nama' => 'Peserta Biasa']);

    [$respons, , $queryFms] = adDaftar($this);
    $baris = adBaris($respons->assertOk(), 'Peserta Biasa');
    $halaman = $this->actingAs($this->admin)->get(route('admin.pesan-program.index'))->assertOk();

    expect($queryFms)->toBe(0)
        ->and($baris['fms'])->toBe('')
        ->and($halaman->getContent())->not->toContain('Status FMS')->not->toContain('filter-fms')->not->toContain("data: 'fms'")->not->toContain('<th>FMS</th>');
    $this->actingAs($this->admin)->get(route('admin.pesan-webinar.index'))->assertOk()->assertDontSee('filter-fms', false);
});

it('bawaan (FMS mati): sidebar admin dan super-admin tanpa menu Sinkron FMS, detail pesanan tanpa panel FMS', function () {
    $pesanan = F::pesanan();

    foreach ([$this->admin, $this->superAdmin] as $pengguna) {
        $this->actingAs($pengguna)->get(route('admin.pesan-program.index'))->assertOk()
            ->assertDontSee('Sinkron FMS')->assertDontSee('data-badge-fms', false);
    }

    $this->actingAs($this->superAdmin)->get(route('admin.pesan-program.show', $pesanan))->assertOk()
        ->assertDontSee('panel-fms', false)->assertDontSee('Sinkron FMS');
});

// ---------------------------------------------------------------------------------------------------------------------
// Lencana dan filter di daftar pendaftar
// ---------------------------------------------------------------------------------------------------------------------

it('kolom FMS: lencana menurut status sinkron; pesanan tanpa baris outbox "-"; email macet pada sinkron terbit = perlu tindakan', function () {
    FX::aktifkan();
    F::pesanan('FULL', ['nama' => 'Tanpa Outbox']);
    adBarisStatus('Baris Menunggu', FmsOutbox::PENDING);
    adBarisStatus('Baris Terbit', FmsOutbox::SENT);
    adBarisStatus('Baris Mencoba', FmsOutbox::FAILED_RETRYABLE, null, 'JARINGAN');
    adBarisStatus('Baris Perlu', FmsOutbox::NEEDS_ADMIN, null, 'BOOKS_CLOSED');
    adBarisStatus('Baris Diabaikan', FmsOutbox::IGNORED, null, 'BEFORE_GO_LIVE');
    adBarisStatus('Baris Manual', FmsOutbox::DISMISSED);
    adBarisStatus('Baris Email Macet', FmsOutbox::SENT, FmsOutbox::NEEDS_ADMIN);

    [$respons] = adDaftar($this);
    $respons->assertOk();

    expect(adHtmlKolom(adBaris($respons, 'Tanpa Outbox')))->toBe('-')
        ->and(adHtmlKolom(adBaris($respons, 'Baris Menunggu')))->toBe('Menunggu kirim')
        ->and(adHtmlKolom(adBaris($respons, 'Baris Terbit')))->toBe('Invoice terbit')
        ->and(adHtmlKolom(adBaris($respons, 'Baris Mencoba')))->toBe('Mencoba lagi')
        ->and(adHtmlKolom(adBaris($respons, 'Baris Perlu')))->toBe('Perlu tindakan')
        ->and(adHtmlKolom(adBaris($respons, 'Baris Diabaikan')))->toBe('Diabaikan')
        ->and(adHtmlKolom(adBaris($respons, 'Baris Manual')))->toBe('Ditangani manual')
        ->and(adHtmlKolom(adBaris($respons, 'Baris Email Macet')))->toBe('Perlu tindakan');
});

it('lencana menaut ke panel FMS pesanan dan menjelaskan alasan lewat title; semua teks di-escape', function () {
    FX::aktifkan();
    $baris = adBarisStatus('Baris Perlu', FmsOutbox::NEEDS_ADMIN, null, 'BOOKS_CLOSED');
    [$respons] = adDaftar($this);

    $html = adBaris($respons, 'Baris Perlu')['fms'];

    expect($html)->toContain('href="'.e(route('admin.pesan-program.show', $baris->pesan_program_id)).'#panel-fms"')
        ->and($html)->toContain('title="')->toContain('periode buku FMS')
        ->and($html)->not->toContain('<script');
});

it('halaman daftar memuat kolom dan filter FMS (PBK dan webinar) bila FMS menyala', function (string $rute) {
    FX::aktifkan();

    $html = $this->actingAs($this->admin)->get(route($rute))->assertOk()->getContent();

    expect($html)->toContain('<th>FMS</th>')->toContain('id="filter-fms"')->toContain("data: 'fms'")->toContain('d.fms = $(\'#filter-fms\').val()')
        ->toContain("#filter-belum-bayar, #filter-fms')");
    foreach (['perlu_tindakan' => 'Perlu tindakan', 'mencoba_lagi' => 'Mencoba lagi', 'menunggu' => 'Menunggu kirim', 'terkirim' => 'Invoice terbit'] as $nilai => $label) {
        expect($html)->toContain('<option value="'.$nilai.'"')->toContain($label);
    }
})->with(['admin.pesan-program.index', 'admin.pesan-webinar.index']);

it('filter ?fms= memilah baris; nilai asing diabaikan; ?fms=perlu_tindakan dipilih dari tautan terpilih di halaman', function () {
    FX::aktifkan();
    adBarisStatus('Baris Menunggu', FmsOutbox::PENDING);
    adBarisStatus('Baris Terbit', FmsOutbox::SENT);
    adBarisStatus('Baris Mencoba', FmsOutbox::FAILED_RETRYABLE);
    adBarisStatus('Baris Perlu', FmsOutbox::NEEDS_ADMIN);
    adBarisStatus('Baris Email Macet', FmsOutbox::SENT, FmsOutbox::NEEDS_ADMIN);
    adBarisStatus('Baris Diabaikan', FmsOutbox::IGNORED);
    F::pesanan('FULL', ['nama' => 'Tanpa Outbox']);

    $hasil = fn (string $nilai) => adNama(adDaftar($this, ['fms' => $nilai])[0]->assertOk());

    expect($hasil('perlu_tindakan'))->toBe(['Baris Email Macet', 'Baris Perlu'])
        ->and($hasil('mencoba_lagi'))->toBe(['Baris Mencoba'])
        ->and($hasil('menunggu'))->toBe(['Baris Menunggu'])
        ->and($hasil('terkirim'))->toBe(['Baris Email Macet', 'Baris Terbit'])
        ->and($hasil(''))->toHaveCount(7)
        ->and($hasil('bukan-filter-sah'))->toHaveCount(7);

    // Halaman memilih opsi sesuai ?fms= (tautan langsung ke daftar perlu tindakan)
    $this->actingAs($this->admin)->get(route('admin.pesan-program.index', ['fms' => 'perlu_tindakan']))->assertOk()
        ->assertSee('<option value="perlu_tindakan" selected>', false);
});

it('filter ?fms= diabaikan bila FMS mati (tidak menyentuh tabel outbox)', function () {
    FX::aktifkan();
    adBarisStatus('Baris Perlu', FmsOutbox::NEEDS_ADMIN);
    F::pesanan('FULL', ['nama' => 'Tanpa Outbox']);
    config(['fms.enabled' => false]);

    [$respons, , $queryFms] = adDaftar($this, ['fms' => 'perlu_tindakan']);

    expect(adNama($respons->assertOk()))->toBe(['Baris Perlu', 'Tanpa Outbox'])->and($queryFms)->toBe(0);
});

it('daftar pendaftar tanpa N+1 untuk FMS: satu query outbox berapa pun jumlah baris, dan jumlah query total tidak bertambah', function () {
    FX::aktifkan();
    adBarisStatus('Baris A', FmsOutbox::SENT);
    adBarisStatus('Baris B', FmsOutbox::NEEDS_ADMIN, null, 'BOOKS_CLOSED');

    adDaftar($this); // pemanasan: cache peran dan pemeriksaan tabel hanya terjadi pada permintaan pertama
    [$respons, $totalSedikit, $fmsSedikit] = adDaftar($this);
    $respons->assertOk();

    foreach (range(1, 8) as $i) {
        adBarisStatus("Baris Tambahan {$i}", [FmsOutbox::SENT, FmsOutbox::NEEDS_ADMIN, FmsOutbox::FAILED_RETRYABLE, FmsOutbox::PENDING][$i % 4], null, 'JARINGAN');
    }

    [$respons, $totalBanyak, $fmsBanyak] = adDaftar($this);
    expect($respons->assertOk()->json('recordsTotal'))->toBe(10)
        ->and($fmsSedikit)->toBe(1)
        ->and($fmsBanyak)->toBe(1)
        ->and($totalBanyak)->toBe($totalSedikit);
});

it('kolom FMS tidak memuat payload maupun data pribadi (hanya lencana)', function () {
    FX::aktifkan();
    adBarisStatus('Baris Perlu', FmsOutbox::NEEDS_ADMIN, null, 'BOOKS_CLOSED');
    [$respons] = adDaftar($this);

    $isi = json_encode($respons->json('data'));

    expect($isi)->not->toContain('registration')->not->toContain('participant')->not->toContain(FX::RAHASIA)->not->toContain('wp:midtrans');
});

// ---------------------------------------------------------------------------------------------------------------------
// Panel di detail pesanan
// ---------------------------------------------------------------------------------------------------------------------

it('panel menampilkan status, nomor invoice, alasan dengan penjelasan Indonesia, X-Request-Id, dan riwayat percobaan', function () {
    $baris = adDitolak();

    $html = $this->actingAs($this->superAdmin)->get(route('admin.pesan-program.show', $baris->pesan_program_id))->assertOk()->getContent();

    expect($html)->toContain('id="panel-fms"')
        ->toContain('data-fms-baris="'.$baris->id.'"')
        ->toContain('Perlu tindakan')
        ->toContain('<code>BOOKS_CLOSED</code>')
        ->toContain('periode buku FMS yang sudah ditutup')
        ->toContain('Finance atau Administrator di FMS')
        ->toContain('req-galat-1')
        ->toContain('data-fms-riwayat')
        ->toContain('HTTP 409 BOOKS_CLOSED')
        ->toContain($baris->idempotency_key);
});

it('panel sesudah terbit: nomor invoice, jenis dokumen, dan status email', function () {
    $baris = FX::outboxTerkirim('DP', [], ['number' => '00457', 'documentType' => 'INVOICE']);
    DB::table('fms_outbox')->where('id', $baris->id)->update(['status_email' => FmsOutbox::SENT, 'email_sent_at' => now()]);

    $html = $this->actingAs($this->admin)->get(route('admin.pesan-program.show', $baris->pesan_program_id))->assertOk()->getContent();

    expect($html)->toContain('Invoice terbit')->toContain('00457')->toContain('(INVOICE)')->toContain('Email terkirim');
});

it('panel tampil tanpa baris bila FMS menyala (penjelasan), dan tampil walau FMS dimatikan bila pesanan punya baris', function () {
    $pesanan = F::pesanan('FULL', ['nama' => 'Tanpa Outbox']);
    FX::aktifkan();

    $this->actingAs($this->admin)->get(route('admin.pesan-program.show', $pesanan))->assertOk()
        ->assertSee('data-fms-kosong', false)->assertSee('Belum ada pembayaran Midtrans pesanan ini yang dilaporkan ke FMS');

    $baris = adDitolak();
    config(['fms.enabled' => false]);

    $html = $this->actingAs($this->admin)->get(route('admin.pesan-program.show', $baris->pesan_program_id))->assertOk()->getContent();

    expect($html)->toContain('data-fms-nonaktif')->toContain('sedang dimatikan')->toContain('BOOKS_CLOSED')
        ->and($html)->not->toContain('data-aksi-fms="kirim-ulang"');
});

it('konfigurasi belum lengkap: panel menyebut NAMA kunci yang kurang, tidak pernah nilainya', function () {
    $baris = adDitolak();
    config(['fms.key_id' => '', 'fms.secret' => '']);

    $html = $this->actingAs($this->superAdmin)->get(route('admin.pesan-program.show', $baris->pesan_program_id))->assertOk()->getContent();

    expect($html)->toContain('data-fms-konfigurasi')->toContain('FMS_KEY_ID, FMS_SECRET')
        ->not->toContain(FX::RAHASIA)->not->toContain(FX::KEY_ID);
});

it('tombol per peran di panel: admin = kirim ulang dan email ulang; super-admin = semua; tamu tidak bisa membuka halaman', function () {
    $baris = adDitolak();

    $admin = $this->actingAs($this->admin)->get(route('admin.pesan-program.show', $baris->pesan_program_id))->assertOk()->getContent();
    $super = $this->actingAs($this->superAdmin)->get(route('admin.pesan-program.show', $baris->pesan_program_id))->assertOk()->getContent();

    expect($admin)->toContain('data-aksi-fms="kirim-ulang"')
        ->not->toContain('data-aksi-fms="bangun-ulang"')->not->toContain('data-aksi-fms="tandai-selesai"')->not->toContain('data-aksi-fms="perbaiki-email"')
        ->and($super)->toContain('data-aksi-fms="kirim-ulang"')->toContain('data-aksi-fms="bangun-ulang"')
        ->toContain('data-aksi-fms="tandai-selesai"')->toContain('data-aksi-fms="perbaiki-email"');

    // Setelah invoice terbit dan email menyala: kirim ulang email muncul, kirim ulang sinkron tidak.
    $terbit = FX::outboxTerkirim('FULL');
    $adminTerbit = $this->actingAs($this->admin)->get(route('admin.pesan-program.show', $terbit->pesan_program_id))->assertOk()->getContent();

    expect($adminTerbit)->toContain('data-aksi-fms="email-ulang"')->not->toContain('data-aksi-fms="kirim-ulang"');

    $this->app['auth']->forgetGuards();
    $this->get(route('admin.pesan-program.show', $baris->pesan_program_id))->assertRedirect(route('login'));
    $this->actingAs(adTamu())->get(route('admin.pesan-program.show', $baris->pesan_program_id))->assertForbidden();
});

it('baris tanpa data pengiriman (email tidak sah): hanya "Bangun ulang & kirim" yang ditawarkan untuk kirim ulang, dan hanya ke super-admin', function () {
    $baris = FX::outboxSiap('FULL', ['email' => 'bukan-email']);

    $admin = $this->actingAs($this->admin)->get(route('admin.pesan-program.show', $baris->pesan_program_id))->assertOk()->getContent();
    $super = $this->actingAs($this->superAdmin)->get(route('admin.pesan-program.show', $baris->pesan_program_id))->assertOk()->getContent();

    expect($admin)->toContain('EMAIL_TIDAK_VALID')->not->toContain('data-aksi-fms="kirim-ulang"')->not->toContain('data-aksi-fms="bangun-ulang"')
        ->and($super)->not->toContain('data-aksi-fms="kirim-ulang"')->toContain('data-aksi-fms="bangun-ulang"')->toContain('data-aksi-fms="perbaiki-email"');
});

it('peringatan baca-saja: pembayaran sumber di-void, refund, pelunasan manual, atau tagihan berubah sesudah terbit', function () {
    // void
    $void = FX::outboxTerkirim('FULL');
    F::layanan()->batalkan($void->pembayaran()->first(), 'Salah catat', $this->superAdmin);

    $html = $this->actingAs($this->admin)->get(route('admin.pesan-program.show', $void->pesan_program_id))->assertOk()->getContent();
    expect($html)->toContain('data-fms-peringatan')->toContain('sudah dibatalkan (void)')->toContain('FMS belum diberi tahu');

    // refund parsial
    $refund = FX::outboxTerkirim('FULL');
    F::layanan()->catatRefund(PesanProgram::query()->findOrFail($refund->pesan_program_id), 100000, 'Kelebihan transfer', $this->superAdmin);

    $html = $this->actingAs($this->admin)->get(route('admin.pesan-program.show', $refund->pesan_program_id))->assertOk()->getContent();
    expect($html)->toContain('Ada refund');

    // pelunasan manual sesudah DP Midtrans, dan tagihan berubah karena "anggap lunas"
    $dp = FX::outboxTerkirim('DP');
    $this->travelTo(now()->addHour());
    F::layanan()->catat(PesanProgram::query()->findOrFail($dp->pesan_program_id), F::data(['jenis' => 'pelunasan', 'nominal' => 500000, 'dibayar_at' => now()->toDateTimeString()]), $this->admin);

    $html = $this->actingAs($this->admin)->get(route('admin.pesan-program.show', $dp->pesan_program_id))->assertOk()->getContent();
    expect($html)->toContain('pembayaran manual atau pelunasan')->toContain('catat pembayaran itu di FMS secara manual');

    F::layanan()->anggapLunas(PesanProgram::query()->findOrFail($dp->pesan_program_id), 'Keringanan', $this->superAdmin);

    $html = $this->actingAs($this->admin)->get(route('admin.pesan-program.show', $dp->pesan_program_id))->assertOk()->getContent();
    expect($html)->toContain('Total tagihan pesanan berubah dari Rp 1.500.000');
});

it('tidak ada peringatan untuk pesanan yang ledgernya tidak berubah, dan peringatan tidak mengubah pembayaran (baca-saja)', function () {
    $baris = FX::outboxTerkirim('FULL');
    $sebelum = [DB::table('pesan_programs')->where('id', $baris->pesan_program_id)->first(), DB::table('pembayaran_pesanan')->where('pesan_program_id', $baris->pesan_program_id)->get()];

    $this->actingAs($this->admin)->get(route('admin.pesan-program.show', $baris->pesan_program_id))->assertOk()->assertDontSee('data-fms-peringatan', false);

    expect([DB::table('pesan_programs')->where('id', $baris->pesan_program_id)->first(), DB::table('pembayaran_pesanan')->where('pesan_program_id', $baris->pesan_program_id)->get()])->toEqual($sebelum);
});

it('detail pesanan tanpa N+1 untuk panel FMS: jumlah query tidak bertambah dengan jumlah riwayat percobaan', function () {
    $baris = adDitolak();
    $hitung = function () use ($baris) {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($this->superAdmin)->get(route('admin.pesan-program.show', $baris->pesan_program_id))->assertOk();
        $jumlah = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $jumlah;
    };

    // Satu riwayat bertanda pelaku (nama pelaku dibaca dengan satu query), lalu pemanasan cache peran.
    (new FmsOutboxPercobaan)->forceFill(['fms_outbox_id' => $baris->id, 'tipe' => 'ULANG', 'ringkasan' => 'Kirim ulang', 'oleh' => $this->admin->id])->save();
    $hitung();
    $sedikit = $hitung();

    foreach (range(1, 30) as $i) {
        (new FmsOutboxPercobaan)->forceFill(['fms_outbox_id' => $baris->id, 'tipe' => 'POST', 'http_status' => 500, 'kode' => 'INTERNAL', 'ringkasan' => 'HTTP 500', 'oleh' => $i % 2 ? $this->admin->id : null])->save();
    }

    expect($hitung())->toBe($sedikit);
});

it('riwayat percobaan menampilkan nama pelaku tombol dan membatasi jumlah baris', function () {
    $baris = adDitolak();
    app(FmsPenanganan::class)->kirimUlang($baris, $this->admin);

    foreach (range(1, 25) as $i) {
        (new FmsOutboxPercobaan)->forceFill(['fms_outbox_id' => $baris->id, 'tipe' => 'POST', 'http_status' => 500, 'kode' => 'INTERNAL', 'ringkasan' => 'percobaan lama '.$i])->save();
    }

    $html = $this->actingAs($this->superAdmin)->get(route('admin.pesan-program.show', $baris->pesan_program_id))->assertOk()->getContent();

    expect(substr_count($html, 'percobaan lama '))->toBe(15)
        ->and($html)->toContain('percobaan lama 25')->not->toContain('percobaan lama 1<');

    // Hanya 15 terbaru; pelaku tombol (admin) muncul bila masih di antara 15 terbaru: sisipkan satu yang baru.
    app(FmsPenanganan::class)->kirimUlangEmail(FX::outboxTerkirim('FULL'), $this->admin);
    $lain = FmsOutbox::query()->latest('id')->first();
    $html = $this->actingAs($this->superAdmin)->get(route('admin.pesan-program.show', $lain->pesan_program_id))->assertOk()->getContent();
    expect($html)->toContain(e(F::NAMA_ADMIN));
});

it('semua isian di panel di-escape: catatan penanganan, pesan, kunci, request id, dan nama peserta', function () {
    $racun = '<script>alert("xss")</script><img src=x onerror=alert(1)>';
    $baris = adDitolak(['nama' => F::NAMA_ADMIN.' '.$racun]);
    DB::table('fms_outbox')->where('id', $baris->id)->update([
        'catatan_penanganan' => $racun, 'pesan_terakhir' => $racun, 'email_pesan_terakhir' => $racun,
        'fms_request_id' => $racun, 'fms_invoice_number' => $racun, 'status_email' => FmsOutbox::NEEDS_ADMIN, 'status_sinkron' => FmsOutbox::DISMISSED,
    ]);

    $html = $this->actingAs($this->superAdmin)->get(route('admin.pesan-program.show', $baris->pesan_program_id))->assertOk()->getContent();
    $panel = substr($html, (int) strpos($html, 'id="panel-fms"'));

    expect($panel)->not->toContain('<script>alert')->not->toContain('<img src=x')
        ->and($panel)->toContain('&lt;script&gt;alert(&quot;xss&quot;)&lt;/script&gt;');
});

it('jendela sebelum migrate (tabel outbox belum ada): detail, daftar, DataTable, dan sidebar tetap 200 tanpa elemen FMS', function () {
    $pesanan = F::pesanan('FULL', ['nama' => 'Sebelum Migrate']);
    FX::aktifkan();
    Schema::dropIfExists('fms_outbox_percobaan');
    Schema::dropIfExists('fms_outbox');

    $this->actingAs($this->superAdmin)->get(route('admin.pesan-program.show', $pesanan))->assertOk()->assertSee('data-fms-kosong', false);
    $this->actingAs($this->superAdmin)->get(route('admin.pesan-program.index'))->assertOk()->assertDontSee('<th>FMS</th>', false)->assertDontSee('Sinkron FMS');
    [$respons] = adDaftar($this);
    expect(adNama($respons->assertOk()))->toBe(['Sebelum Migrate']);
});

// ---------------------------------------------------------------------------------------------------------------------
// Halaman daftar "Sinkron FMS: perlu tindakan"
// ---------------------------------------------------------------------------------------------------------------------

it('halaman Sinkron FMS: admin dan super-admin 200, alumni dan tamu 403, belum login diarahkan ke login', function () {
    foreach ([$this->admin, $this->superAdmin] as $pengguna) {
        $this->actingAs($pengguna)->get(route('admin.fms.index'))->assertOk()->assertSee('Sinkron FMS: perlu tindakan');
    }

    $this->actingAs(adTamu('alumni'))->get(route('admin.fms.index'))->assertForbidden();
    $this->actingAs(adTamu())->get(route('admin.fms.index'))->assertForbidden();

    $this->app['auth']->forgetGuards();
    $this->get(route('admin.fms.index'))->assertRedirect(route('login'));
});

it('halaman Sinkron FMS hanya memuat baris yang menunggu tindakan admin, dengan alasan, penjelasan, dan X-Request-Id', function () {
    FX::aktifkan();
    $perlu = adDitolak(['nama' => 'Peserta Perlu']);
    adBarisStatus('Peserta Menunggu', FmsOutbox::PENDING);
    adBarisStatus('Peserta Terbit', FmsOutbox::SENT);
    adBarisStatus('Peserta Mencoba', FmsOutbox::FAILED_RETRYABLE);
    adBarisStatus('Peserta Diabaikan', FmsOutbox::IGNORED);
    adBarisStatus('Peserta Manual', FmsOutbox::DISMISSED);
    $email = adBarisStatus('Peserta Email Macet', FmsOutbox::SENT, FmsOutbox::NEEDS_ADMIN);
    DB::table('fms_outbox')->where('id', $email->id)->update(['email_pesan_terakhir' => 'Email peserta kosong atau tidak sah']);

    $html = $this->actingAs($this->admin)->get(route('admin.fms.index'))->assertOk()->getContent();

    expect($html)->toContain('Peserta Perlu')->toContain('Peserta Email Macet')
        ->not->toContain('Peserta Menunggu')->not->toContain('Peserta Terbit')->not->toContain('Peserta Mencoba')->not->toContain('Peserta Diabaikan')->not->toContain('Peserta Manual')
        ->and($html)->toContain('data-total-fms="2"')
        ->toContain('<code>BOOKS_CLOSED</code>')->toContain('periode buku FMS yang sudah ditutup')->toContain('req-galat-1')
        ->toContain('Email peserta kosong atau tidak sah')->toContain('Email perlu tindakan')
        ->toContain(route('admin.pesan-program.show', $perlu->pesan_program_id).'#panel-fms');
});

it('halaman Sinkron FMS kosong: pesan sukses; FMS mati: catatan, tombol kirim ulang tidak ada', function () {
    $this->actingAs($this->admin)->get(route('admin.fms.index'))->assertOk()->assertSee('data-fms-kosong', false)->assertSee('data-fms-nonaktif', false);

    FX::aktifkan();
    $baris = adDitolak();
    config(['fms.enabled' => false]);

    $html = $this->actingAs($this->admin)->get(route('admin.fms.index'))->assertOk()->getContent();
    expect($html)->toContain('data-fms-nonaktif')->not->toContain('data-aksi-fms="kirim-ulang"')->toContain('data-fms-id="'.$baris->id.'"');
});

it('halaman Sinkron FMS: tombol per peran dan tanpa N+1', function () {
    FX::aktifkan();
    adDitolak(['nama' => 'Peserta A']);
    adDitolak(['nama' => 'Peserta B']);

    $hitung = function ($pengguna) {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $html = $this->actingAs($pengguna)->get(route('admin.fms.index'))->assertOk()->getContent();
        $jumlah = count(DB::getQueryLog());
        DB::disableQueryLog();

        return [$html, $jumlah];
    };

    $hitung($this->admin); // pemanasan
    [$admin, $sedikit] = $hitung($this->admin);
    [$super] = $hitung($this->superAdmin);

    expect($admin)->toContain('data-aksi-fms="kirim-ulang"')->not->toContain('data-aksi-fms="bangun-ulang"')->not->toContain('data-aksi-fms="tandai-selesai"')
        ->and($super)->toContain('data-aksi-fms="bangun-ulang"')->toContain('data-aksi-fms="tandai-selesai"')->toContain('data-aksi-fms="perbaiki-email"');

    foreach (range(1, 10) as $i) {
        adDitolak(['nama' => "Peserta Tambahan {$i}", 'email' => "tambahan{$i}@example.com"]);
    }

    [, $banyak] = $hitung($this->admin);
    expect($banyak)->toBe($sedikit);
});

// ---------------------------------------------------------------------------------------------------------------------
// K-W4: peringatan "tidak bisa dibatalkan" di form Tandai ditangani manual (partial dipakai panel detail DAN halaman daftar)
// ---------------------------------------------------------------------------------------------------------------------

/** Kalimat yang diputuskan pemilik (K-W4). Hanya klaim yang benar di tahap sinkron (DISMISSED) maupun email (DILEWATI). */
function adKalimatPeringatanSelesai(): string
{
    return 'Tindakan ini tidak bisa dibatalkan: pengiriman otomatis untuk baris ini dihentikan dan penandaan ini tidak bisa dicabut.';
}

/** Semua formulir "Tandai ditangani manual" yang dirender di halaman (satu per baris yang boleh ditandai). */
function adFormTandaiSelesai(string $html): array
{
    preg_match_all('#<form\b[^>]*data-form-fms="tandai-selesai".*?</form>#s', $html, $cocok);

    return $cocok[0];
}

/** Teks (tanpa tag, spasi dirapatkan) tiap paragraf peringatan K-W4 yang dirender, apa adanya dari HTML. */
function adTeksPeringatanSelesai(string $html): array
{
    preg_match_all('#<p\b[^>]*data-fms-selesai-peringatan[^>]*>(.*?)</p>#s', $html, $cocok);

    return array_map(fn (string $isi) => trim(preg_replace('/\s+/', ' ', strip_tags($isi))), $cocok[1]);
}

it('K-W4: panel detail, super-admin: form Tandai ditangani manual memuat satu kalimat "tidak bisa dibatalkan" di dalam formnya, di dekat tombol bahaya', function () {
    $baris = adDitolak();

    $html = $this->actingAs($this->superAdmin)->get(route('admin.pesan-program.show', $baris->pesan_program_id))->assertOk()->getContent();
    $form = adFormTandaiSelesai($html);
    $teks = adTeksPeringatanSelesai($html);

    expect($html)->toContain('data-fms-baris="'.$baris->id.'"')
        ->and($form)->toHaveCount(1)
        ->and($teks)->toBe([adKalimatPeringatanSelesai()])
        // Satu kalimat: tepat satu tanda akhir kalimat, di ujung.
        ->and(preg_match_all('/[.!?](?:\s|$)/u', $teks[0]))->toBe(1)
        // Di dalam form yang sama dengan tombol bahaya, bukan di tempat lain di halaman.
        ->and($form[0])->toContain('data-fms-selesai-peringatan')->toContain('btn btn-danger btn-sm');
});

it('K-W4: halaman daftar Sinkron FMS: setiap form Tandai ditangani manual memuat kalimat peringatan yang sama; tata letak form tidak berubah', function () {
    FX::aktifkan();
    adDitolak(['nama' => 'Peserta A']);
    adDitolak(['nama' => 'Peserta B']);

    $html = $this->actingAs($this->superAdmin)->get(route('admin.fms.index'))->assertOk()->getContent();
    $form = adFormTandaiSelesai($html);

    expect($form)->toHaveCount(2)
        ->and(adTeksPeringatanSelesai($html))->toBe([adKalimatPeringatanSelesai(), adKalimatPeringatanSelesai()]);

    foreach ($form as $isi) {
        // Kalimat ada di antara paragraf penjelasan dan kolom alasan; kolom alasan dan tombol tetap ada.
        expect($isi)->toContain('data-fms-selesai-peringatan')->toContain('name="alasan"')->toContain('data-cegah-ganda')
            ->and(strpos($isi, 'data-fms-selesai-peringatan'))->toBeLessThan(strpos($isi, 'name="alasan"'));
    }
});

it('K-W4: peran yang tidak berhak (admin) tidak melihat form maupun kalimatnya, di panel detail maupun halaman daftar', function () {
    FX::aktifkan();
    $baris = adDitolak();

    $detail = $this->actingAs($this->admin)->get(route('admin.pesan-program.show', $baris->pesan_program_id))->assertOk()->getContent();
    $daftar = $this->actingAs($this->admin)->get(route('admin.fms.index'))->assertOk()->getContent();

    // Pembanding: halaman memang memuat baris dan tombol lain milik admin, hanya bagian super-admin yang tidak ada.
    expect($detail)->toContain('data-fms-baris="'.$baris->id.'"')->toContain('data-aksi-fms="kirim-ulang"')
        ->and($daftar)->toContain('data-fms-id="'.$baris->id.'"')->toContain('data-aksi-fms="kirim-ulang"');

    foreach ([$detail, $daftar] as $html) {
        expect(adFormTandaiSelesai($html))->toBe([])
            ->and(adTeksPeringatanSelesai($html))->toBe([])
            ->and($html)->not->toContain('data-fms-selesai-peringatan')->not->toContain('tidak bisa dibatalkan')
            ->not->toContain('data-aksi-fms="tandai-selesai"');
    }
});

it('K-W4: baris yang tidak boleh ditandai (terbit, diabaikan, ditandai, menunggu) tidak punya form maupun kalimat walau dilihat super-admin', function () {
    FX::aktifkan();

    foreach ([FmsOutbox::SENT, FmsOutbox::IGNORED, FmsOutbox::DISMISSED, FmsOutbox::PENDING] as $status) {
        $baris = adBarisStatus('Peserta '.$status, $status);

        $html = $this->actingAs($this->superAdmin)->get(route('admin.pesan-program.show', $baris->pesan_program_id))->assertOk()->getContent();

        expect($html)->toContain('data-fms-baris="'.$baris->id.'"')
            ->and(adFormTandaiSelesai($html))->toBe([])
            ->and($html)->not->toContain('data-fms-selesai-peringatan')->not->toContain('data-aksi-fms="tandai-selesai"');
    }
});

it('K-W4: tahap email (invoice terbit, email macet): kalimat yang sama tampil di panel detail dan halaman daftar', function () {
    FX::aktifkan();
    $baris = adBarisStatus('Peserta Email Macet', FmsOutbox::SENT, FmsOutbox::NEEDS_ADMIN);

    $detail = $this->actingAs($this->superAdmin)->get(route('admin.pesan-program.show', $baris->pesan_program_id))->assertOk()->getContent();
    $daftar = $this->actingAs($this->superAdmin)->get(route('admin.fms.index'))->assertOk()->getContent();

    expect(adTeksPeringatanSelesai($detail))->toBe([adKalimatPeringatanSelesai()])
        ->and(adTeksPeringatanSelesai($daftar))->toBe([adKalimatPeringatanSelesai()])
        ->and(adFormTandaiSelesai($detail))->toHaveCount(1)->and(adFormTandaiSelesai($daftar))->toHaveCount(1);
});

it('K-W4: tidak ada aksi "Buka kembali": tidak ada tombol, tidak ada rute, dan baris yang sudah ditandai tidak punya aksi pembuka', function () {
    FX::aktifkan();
    $baris = adDitolak();
    $url = route('admin.pesan-program.show', $baris->pesan_program_id);

    $sebelum = $this->actingAs($this->superAdmin)->get($url)->assertOk()->getContent();
    $daftar = $this->get(route('admin.fms.index'))->assertOk()->getContent();

    // Keputusan pemilik: tanda ini final. Tidak ada rute admin.fms.* yang membuka kembali, apa pun namanya.
    $namaRute = collect(Route::getRoutes()->getRoutesByName())->keys()->filter(fn (string $nama) => str_starts_with($nama, 'admin.fms.'))->values()->all();
    expect($namaRute)->not->toBeEmpty()
        ->and(collect($namaRute)->filter(fn (string $nama) => preg_match('/buka|kembali|reopen|pulih|batal/i', $nama) === 1)->all())->toBe([]);

    foreach ([$sebelum, $daftar] as $html) {
        expect($html)->not->toMatch('/<(button|a)\b[^>]*>\s*(Buka|Membuka)\s+kembali/iu')->not->toMatch('/data-aksi-fms="[^"]*(buka|kembali)[^"]*"/i');
    }

    $this->post(route('admin.fms.selesai', $baris), ['kembali' => 'detail', '_baris' => $baris->id, 'alasan' => 'Finance sudah mencatat manual di FMS'])->assertSessionHas('success');
    $sesudah = $this->get($url)->assertOk()->getContent();

    expect(adSegar($baris)->status_sinkron)->toBe(FmsOutbox::DISMISSED)
        ->and($sesudah)->toContain('data-fms-status="DISMISSED"')
        ->not->toContain('data-aksi-fms="kirim-ulang"')->not->toContain('data-aksi-fms="bangun-ulang"')->not->toContain('data-aksi-fms="tandai-selesai"')
        ->not->toContain('data-fms-selesai-peringatan')
        ->and($sesudah)->not->toMatch('/Buka\s+kembali/iu');

    // Jalur lain pun tertutup: kirim ulang dan bangun ulang pada baris yang sudah ditandai ditolak, status tetap DISMISSED.
    $resend = adSegar($baris)->resend_seq;

    foreach (['admin.fms.kirim-ulang', 'admin.fms.bangun-ulang'] as $rute) {
        $this->post(route($rute, $baris), ['kembali' => 'detail', '_baris' => $baris->id])->assertSessionHasErrors('fms');
        expect(adSegar($baris)->status_sinkron)->toBe(FmsOutbox::DISMISSED)->and(adSegar($baris)->resend_seq)->toBe($resend);
    }
});

it('halaman Sinkron FMS: nama peserta dan semua isian di-escape; payload tidak dimuat', function () {
    FX::aktifkan();
    $racun = '<script>alert("xss")</script>';
    $baris = adDitolak(['nama' => F::NAMA_ADMIN.' '.$racun]);
    DB::table('fms_outbox')->where('id', $baris->id)->update(['fms_request_id' => $racun, 'fms_invoice_number' => $racun, 'pesan_terakhir' => $racun]);

    $html = $this->actingAs($this->admin)->get(route('admin.fms.index'))->assertOk()->getContent();

    expect($html)->not->toContain('<script>alert("xss")')->toContain('&lt;script&gt;alert(&quot;xss&quot;)&lt;/script&gt;')
        ->toContain(e(F::NAMA_ADMIN))
        ->and($html)->not->toContain('registration')->not->toContain('participant');
});

it('halaman Sinkron FMS: halaman terakhir yang kosong diarahkan ke halaman terakhir yang berisi', function () {
    FX::aktifkan();
    adDitolak();

    $this->actingAs($this->admin)->get(route('admin.fms.index', ['page' => 9]))->assertRedirect(route('admin.fms.index', ['page' => 1]));
});

// ---------------------------------------------------------------------------------------------------------------------
// Rute dan hak akses tombol (HTTP)
// ---------------------------------------------------------------------------------------------------------------------

it('rute tombol: kirim ulang dan email ulang di grup admin + super-admin; bangun ulang, selesai, perbaiki email khusus super-admin', function () {
    foreach (['admin.fms.bangun-ulang', 'admin.fms.selesai', 'admin.fms.perbaiki-email'] as $nama) {
        $mw = Route::gatherRouteMiddleware(Route::getRoutes()->getByName($nama));
        expect(array_filter($mw, fn ($m) => is_string($m) && str_contains($m, 'RoleMiddleware:super-admin')))->not->toBeEmpty("$nama harus dibatasi role super-admin");
    }

    foreach (['admin.fms.index', 'admin.fms.kirim-ulang', 'admin.fms.email-ulang'] as $nama) {
        $mw = Route::gatherRouteMiddleware(Route::getRoutes()->getByName($nama));
        expect(array_filter($mw, fn ($m) => is_string($m) && str_contains($m, 'RoleMiddleware:admin|super-admin')))->not->toBeEmpty("$nama harus dilindungi role admin|super-admin")
            ->and(array_filter($mw, fn ($m) => is_string($m) && str_contains($m, 'RoleMiddleware:super-admin')))->toBeEmpty();
    }
});

it('POST tombol: tamu diarahkan ke login, alumni dan guest 403, admin 403 untuk tindakan super-admin; tidak ada yang berubah', function () {
    $baris = adDitolak();
    $sebelum = DB::table('fms_outbox')->where('id', $baris->id)->first();
    $isian = ['alasan' => 'Sudah dicatat manual oleh Finance', 'email' => 'baru@example.com', 'konfirmasi' => 1];

    $semua = ['kirim-ulang', 'email-ulang', 'bangun-ulang', 'selesai', 'perbaiki-email'];
    $this->app['auth']->forgetGuards();
    foreach ($semua as $aksi) {
        $this->post(route('admin.fms.'.$aksi, $baris), $isian)->assertRedirect(route('login'));
    }

    foreach ([adTamu('alumni'), adTamu()] as $pengguna) {
        foreach ($semua as $aksi) {
            $this->actingAs($pengguna)->post(route('admin.fms.'.$aksi, $baris), $isian)->assertForbidden();
        }
    }

    foreach (['bangun-ulang', 'selesai', 'perbaiki-email'] as $aksi) {
        $this->actingAs($this->admin)->post(route('admin.fms.'.$aksi, $baris), $isian)->assertForbidden();
    }

    expect(DB::table('fms_outbox')->where('id', $baris->id)->first())->toEqual($sebelum);
    foreach (FmsPenanganan::EVENTS as $event) {
        expect(Activity::query()->where('event', $event)->count())->toBe(0);
    }
});

it('POST kirim ulang oleh admin dari detail: PENDING, kunci :r2, kembali ke panel dengan pesan sukses, Activity Log tercatat', function () {
    $baris = adDitolak();

    $respons = $this->actingAs($this->admin)->post(route('admin.fms.kirim-ulang', $baris), ['kembali' => 'detail', '_baris' => $baris->id]);

    $respons->assertRedirect(route('admin.pesan-program.show', $baris->pesan_program_id).'#panel-fms')->assertSessionHas('success');
    expect(adSegar($baris)->status_sinkron)->toBe(FmsOutbox::PENDING)
        ->and(adSegar($baris)->idempotency_key)->toBe('wp:midtrans:'.$baris->order_uuid.':r2')
        ->and(Activity::query()->where('event', FmsPenanganan::EVENT_KIRIM_ULANG)->count())->toBe(1);
});

it('POST kirim ulang dari halaman daftar: kembali ke daftar, dan barisnya hilang dari daftar kerja', function () {
    $baris = adDitolak();

    $this->actingAs($this->admin)->post(route('admin.fms.kirim-ulang', $baris), ['kembali' => 'daftar'])->assertRedirect(route('admin.fms.index'))->assertSessionHas('success');

    $this->actingAs($this->admin)->get(route('admin.fms.index'))->assertOk()->assertSee('data-fms-kosong', false);
});

it('POST kirim ulang pada baris yang tidak boleh: kembali dengan pesan galat di panel, tanpa mengubah baris', function () {
    $baris = FX::outboxTerkirim('FULL');

    $this->actingAs($this->admin)->post(route('admin.fms.kirim-ulang', $baris), ['_baris' => $baris->id])
        ->assertRedirect(route('admin.pesan-program.show', $baris->pesan_program_id).'#panel-fms')->assertSessionHasErrors('fms');
    expect(adSegar($baris)->status_sinkron)->toBe(FmsOutbox::SENT)->and(adSegar($baris)->resend_seq)->toBe(1);
});

it('POST bangun ulang oleh super-admin; admin 403', function () {
    $baris = adDitolak();
    DB::table('pesan_programs')->where('id', $baris->pesan_program_id)->update(['instansi' => 'PT Baru']);

    $this->actingAs($this->admin)->post(route('admin.fms.bangun-ulang', $baris))->assertForbidden();
    $this->actingAs($this->superAdmin)->post(route('admin.fms.bangun-ulang', $baris), ['kembali' => 'detail'])->assertSessionHas('success');

    expect(adSegar($baris)->payload)->toContain('PT Baru')->and(Activity::query()->where('event', FmsPenanganan::EVENT_PAYLOAD_DIBANGUN_ULANG)->count())->toBe(1);
});

it('POST tandai ditangani manual: alasan wajib (kembali dengan galat dan form terbuka), lalu berhasil dan barisnya keluar dari daftar', function () {
    $baris = adDitolak();

    $this->actingAs($this->superAdmin)->post(route('admin.fms.selesai', $baris), ['kembali' => 'daftar', '_baris' => $baris->id, 'alasan' => ''])
        ->assertRedirect(route('admin.fms.index'))->assertSessionHasErrors('alasan');
    $this->get(route('admin.fms.index'))->assertOk()->assertSee('Alasan wajib diisi.')->assertSee('id="fms-'.$baris->id.'-selesai"', false);
    expect(adSegar($baris)->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN);

    $this->post(route('admin.fms.selesai', $baris), ['kembali' => 'daftar', 'alasan' => 'Finance sudah mencatat manual di FMS'])->assertSessionHas('success');

    expect(adSegar($baris)->status_sinkron)->toBe(FmsOutbox::DISMISSED)
        ->and(adSegar($baris)->catatan_penanganan)->toBe('Finance sudah mencatat manual di FMS');
    $this->get(route('admin.fms.index'))->assertOk()->assertSee('data-fms-kosong', false);
});

it('POST kirim ulang email: konfirmasi wajib bila email sudah pernah terkirim', function () {
    $baris = FX::outboxTerkirim('FULL');
    FX::palsukan([FX::pdf()]);
    Artisan::call('fms:kirim-email');
    expect(adSegar($baris)->status_email)->toBe(FmsOutbox::SENT);

    $this->actingAs($this->admin)->post(route('admin.fms.email-ulang', $baris), ['_baris' => $baris->id])->assertSessionHasErrors('konfirmasi');
    expect(adSegar($baris)->status_email)->toBe(FmsOutbox::SENT)->and(adSegar($baris)->email_sent_at)->not->toBeNull();

    $this->post(route('admin.fms.email-ulang', $baris), ['konfirmasi' => 1])->assertSessionHas('success');
    expect(adSegar($baris)->status_email)->toBe(FmsOutbox::PENDING)->and(adSegar($baris)->email_sent_at)->toBeNull()
        ->and(Activity::query()->where('event', FmsPenanganan::EVENT_EMAIL_DIKIRIM_ULANG)->count())->toBe(1);
});

it('POST perbaiki email: validasi bentuk, aturan FMS, lalu berhasil dengan petunjuk langkah berikutnya dan Activity Log', function () {
    $baris = FX::outboxSiap('FULL', ['email' => 'bukan-email']);

    foreach (['', 'bukan-email-sah', str_repeat('a', 201).'@example.com'] as $email) {
        $this->actingAs($this->superAdmin)->post(route('admin.fms.perbaiki-email', $baris), ['_baris' => $baris->id, 'email' => $email])->assertSessionHasErrors('email');
    }

    expect(PesanProgram::query()->whereKey($baris->pesan_program_id)->value('email'))->toBe('bukan-email');

    $respons = $this->post(route('admin.fms.perbaiki-email', $baris), ['kembali' => 'detail', 'email' => 'Baru@Example.com']);

    $respons->assertRedirect(route('admin.pesan-program.show', $baris->pesan_program_id).'#panel-fms')->assertSessionHas('success');
    expect(session('success'))->toContain('Bangun ulang & kirim')
        ->and(PesanProgram::query()->whereKey($baris->pesan_program_id)->value('email'))->toBe('baru@example.com')
        ->and(Activity::query()->where('event', FmsPenanganan::EVENT_EMAIL_PESERTA_DIPERBAIKI)->count())->toBe(1);
    $this->actingAs($this->admin)->post(route('admin.fms.perbaiki-email', $baris), ['email' => 'x@example.com'])->assertForbidden();
});

it('baris yang tidak ada: 404 untuk semua tombol', function () {
    foreach (['kirim-ulang', 'email-ulang', 'bangun-ulang', 'selesai', 'perbaiki-email'] as $aksi) {
        $this->actingAs($this->superAdmin)->post('/admin/pembayaran/sinkron-fms/999999/'.$aksi, ['alasan' => 'Alasan cukup panjang', 'email' => 'a@example.com'])->assertNotFound();
    }
});

it('Log Aktivitas: event baru muncul di dropdown dengan label Indonesia dan kolom Event terbaca', function () {
    $html = $this->actingAs($this->superAdmin)->get(route('admin.activity-log.index'))->assertOk()->getContent();

    foreach (FmsPenanganan::EVENTS as $event) {
        expect($html)->toContain('<option value="'.$event.'">'.e(App\Http\Controllers\Admin\ActivityLogController::EVENT_LABEL[$event]).'</option>');
    }
});

it('Log Aktivitas dari tombol memuat pelaku, objek tanpa data pribadi, dan alasan; objek baris FMS hanya "FmsOutbox #id"', function () {
    $baris = adDitolak();
    $this->actingAs($this->superAdmin)->post(route('admin.fms.selesai', $baris), ['alasan' => 'Dicatat manual oleh Finance'])->assertSessionHas('success');

    $respons = $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'])
        ->get(route('admin.activity-log.index', ['event' => FmsPenanganan::EVENT_DITANDAI_SELESAI, 'draw' => 1, 'start' => 0, 'length' => 10]));

    $baris0 = $respons->assertOk()->json('data.0');
    expect($baris0['objek'])->toBe('FmsOutbox #'.$baris->id)
        ->and($baris0['pelaku'])->toContain(e(F::NAMA_SUPER_ADMIN))
        ->and($baris0['detail'])->toContain('Dicatat manual oleh Finance')->not->toContain('registration')->not->toContain('budi@example.com');
});

// ---------------------------------------------------------------------------------------------------------------------
// Badge sidebar
// ---------------------------------------------------------------------------------------------------------------------

it('sidebar: menu Sinkron FMS di grup Pembayaran untuk admin dan super-admin dengan badge jumlah perlu tindakan; tamu tidak melihatnya', function () {
    FX::aktifkan();
    $this->actingAs($this->admin)->get(route('admin.pesan-program.index'))->assertOk()
        ->assertSee(route('admin.fms.index'), false)->assertSee('Sinkron FMS')->assertDontSee('data-badge-fms', false);

    adBarisStatus('Perlu 1', FmsOutbox::NEEDS_ADMIN);
    adBarisStatus('Perlu 2', FmsOutbox::SENT, FmsOutbox::NEEDS_ADMIN);
    adBarisStatus('Tidak dihitung 1', FmsOutbox::PENDING);
    adBarisStatus('Tidak dihitung 2', FmsOutbox::FAILED_RETRYABLE);
    adBarisStatus('Tidak dihitung 3', FmsOutbox::DISMISSED);

    foreach ([$this->admin, $this->superAdmin] as $pengguna) {
        $html = $this->actingAs($pengguna)->get(route('admin.pesan-program.index'))->assertOk()->getContent();

        expect($html)->toContain('data-badge-fms="menu"')->toMatch('/data-badge-fms="menu"[^>]*>\s*2\s*</')
            ->toMatch('/data-badge-fms="grup"[^>]*>\s*2\s*</')->toContain(route('admin.fms.index'));
    }

    // Badge rekonsiliasi lama tidak tergeser oleh badge FMS
    $this->actingAs($this->admin)->get(route('admin.pesan-program.index'))->assertDontSee('data-badge-rekonsiliasi', false);
    $this->actingAs($this->superAdmin)->get(route('admin.pesan-program.index'))->assertDontSee('data-badge-rekonsiliasi', false);
});

it('sidebar: item menu aktif di halaman Sinkron FMS dan grup Pembayaran terbuka', function () {
    FX::aktifkan();

    $html = $this->actingAs($this->superAdmin)->get(route('admin.fms.index'))->assertOk()->getContent();

    expect($html)->toMatch('/<li class="submenu-item active">\s*<a href="[^"]*pembayaran\/sinkron-fms"/');
});

it('sidebar: rute Sinkron FMS berada di grup menu "pembayaran" (admin/pembayaran*)', function () {
    $komposer = new App\View\Composers\SidebarComposer(Illuminate\Http\Request::create('/admin/pembayaran/sinkron-fms'));

    expect(array_keys(array_filter($komposer->activeGroups())))->toBe(['pembayaran']);
});

it('sidebar: kegagalan membaca badge (tabel hilang) tidak merusak halaman admin dan menyembunyikan menu', function () {
    FX::aktifkan();
    Schema::dropIfExists('fms_outbox_percobaan');
    Schema::dropIfExists('fms_outbox');

    $this->actingAs($this->superAdmin)->get(route('admin.activity-log.index'))->assertOk()->assertDontSee(route('admin.fms.index'), false)->assertDontSee('data-badge-fms', false);
    $this->actingAs($this->admin)->get(route('admin.pesan-program.index'))->assertOk()->assertDontSee(route('admin.fms.index'), false);
});

it('sidebar: bawaan (FMS mati) tidak menjalankan query ke fms_outbox di halaman admin mana pun', function () {
    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->actingAs($this->admin)->get(route('admin.pesan-program.index'))->assertOk();
    $this->actingAs($this->superAdmin)->get(route('admin.activity-log.index'))->assertOk();
    $query = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'fms_outbox'))->count();
    DB::disableQueryLog();

    expect($query)->toBe(0);
});
