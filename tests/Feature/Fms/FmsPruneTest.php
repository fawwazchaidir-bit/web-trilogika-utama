<?php

use App\Mail\InvoicePesertaMail;
use App\Models\FmsOutbox;
use App\Models\FmsOutboxPercobaan;
use App\Services\Fms\FmsPemangkas;
use App\Services\Fms\FmsPenanganan;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\Support\FmsFixtures as FX;
use Tests\Support\PembayaranFixtures as F;

/**
 * fms:prune (harian): riwayat percobaan > 90 hari dihapus; payload beku (data pribadi peserta) dikosongkan 90 hari SEJAK DIBUAT
 * (created_at; keputusan pemilik D8, 22 Des 2026, sama dengan LMS) pada baris berstatus akhir (SENT, DISMISSED, IGNORED), sidik
 * jari dan metadata tetap. Baris yang belum selesai (PENDING, SENDING, FAILED_RETRYABLE, NEEDS_ADMIN) tidak pernah dipangkas,
 * berumur berapa pun. Berjalan juga saat fitur mati.
 *
 * Jam 90 hari memakai created_at, seperti PR #66 (hanya angkanya yang turun dari 365). Penanda waktu status akhir (sent_at,
 * diselesaikan_at, updated_at) sengaja TIDAK dipakai: itu akan menahan data pribadi lebih lama dari "90 hari sejak dibuat" dan
 * belum diputuskan pemilik.
 */
beforeEach(function () {
    F::siapkanPeran();
    config([
        'midtrans.server_key' => 'SB-Mid-server-TEST',
        // Dipatok eksplisit: .env lokal tidak boleh mengubah angka yang diuji (bawaan config dan .env.example dijaga FmsKonfigurasiTest).
        'fms.payload_retensi_hari' => 90,
        'fms.percobaan_retensi_hari' => 90,
    ]);
    $this->travelTo(Carbon::parse('2026-12-08 10:00:00', 'Asia/Jakarta'));
});

dataset('status akhir yang dipangkas', [FmsOutbox::SENT, FmsOutbox::DISMISSED, FmsOutbox::IGNORED]);

dataset('status yang belum selesai', [FmsOutbox::PENDING, FmsOutbox::SENDING, FmsOutbox::FAILED_RETRYABLE, FmsOutbox::NEEDS_ADMIN]);

function pruneRiwayat(FmsOutbox $baris, int $umurHari, string $tipe = 'POST'): int
{
    return DB::table('fms_outbox_percobaan')->insertGetId([
        'fms_outbox_id' => $baris->id,
        'tipe' => $tipe,
        'idempotency_key' => $baris->idempotency_key,
        'http_status' => 201,
        'ringkasan' => 'uji',
        'created_at' => now()->subDays($umurHari),
    ]);
}

/** Kolom penanda waktu status akhir per status. Dipakai pengujian bahwa penanda itu TIDAK menentukan masa simpan. */
function pruneKolomPenanda(string $status): string
{
    return match ($status) {
        FmsOutbox::SENT => 'sent_at',
        FmsOutbox::DISMISSED => 'diselesaikan_at',
        default => 'updated_at',
    };
}

/**
 * Baris berstatus $status yang created_at-nya $umurHari hari lalu, dengan penanda waktu status akhirnya (sent_at, diselesaikan_at,
 * updated_at) bawaan sama tuanya. Ditulis langsung ke tabel supaya Eloquent tidak menimpa updated_at. $ubah menimpa kolom mana
 * pun (mis. penanda yang berbeda dari created_at, untuk membuktikan basis waktunya).
 *
 * @param  array<string, mixed>  $ubah
 */
function prunePayloadBaris(string $status, int $umurHari, array $ubah = []): FmsOutbox
{
    $baris = FX::outboxSiap();
    $penanda = now()->subDays($umurHari);

    DB::table('fms_outbox')->where('id', $baris->id)->update($ubah + [
        'status_sinkron' => $status,
        'created_at' => $penanda,
        'updated_at' => $penanda,
        'sent_at' => $status === FmsOutbox::SENT ? $penanda : null,
        'diselesaikan_at' => $status === FmsOutbox::DISMISSED ? $penanda : null,
    ]);

    return FmsOutbox::query()->findOrFail($baris->id);
}

/** Satu baris tabel apa adanya (semua kolom), untuk membandingkan sebelum dan sesudah. */
function pruneRow(FmsOutbox|int $baris): array
{
    return (array) DB::table('fms_outbox')->where('id', is_int($baris) ? $baris : $baris->id)->first();
}

function pruneSegar(FmsOutbox $baris): FmsOutbox
{
    return FmsOutbox::query()->findOrFail($baris->id);
}

/**
 * Sisipkan $jumlah baris SENT tiruan (payload terisi, dibuat 120 hari lalu) langsung ke tabel, berbentuk salinan $contoh. Kunci
 * asing dimatikan sebentar karena yang diuji hanya pemilihan dan penulisan per kelompok.
 */
function pruneSisipkanSent(FmsOutbox $contoh, int $jumlah, string $awalan = 'uji-kelompok'): void
{
    $lama = now()->subDays(120)->format('Y-m-d H:i:s');
    $dasar = collect(pruneRow($contoh))->except(['id'])->all();

    Schema::disableForeignKeyConstraints();

    foreach (array_chunk(range(1, $jumlah), 100) as $potongan) {
        DB::table('fms_outbox')->insert(array_map(fn (int $n) => array_replace($dasar, [
            'event_id' => 'wp:'.$awalan.'-'.$n,
            'order_uuid' => (string) Illuminate\Support\Str::uuid(),
            'idempotency_key' => 'wp:'.$awalan.'-'.$n,
            'pembayaran_pesanan_id' => 100000 + $n,
            'status_sinkron' => FmsOutbox::SENT,
            'sent_at' => $lama,
            'created_at' => $lama,
            'updated_at' => $lama,
        ]), $potongan));
    }

    Schema::enableForeignKeyConstraints();
}

/**
 * Jalankan $aksi sambil merekam tiap pernyataan SQL yang cocok dengan $pola; mengembalikan jumlah nilai bind per pernyataan,
 * berurutan. Dipakai membuktikan bahwa penulisan memang dipecah per kelompok id.
 *
 * @return list<int>
 */
function pruneRekamSql(string $pola, Closure $aksi): array
{
    $jumlahBind = [];

    DB::listen(function ($kueri) use ($pola, &$jumlahBind) {
        if (preg_match($pola, $kueri->sql) === 1) {
            $jumlahBind[] = count($kueri->bindings);
        }
    });

    $aksi();

    return $jumlahBind;
}

/** Maju $hari hari dari jam sekarang. */
function pruneMajuHari(int $hari): void
{
    test()->travelTo(now()->addDays($hari));
}

/**
 * Baris yang mencapai status akhir lewat jalur nyata: SENT (balasan 201), IGNORED (balasan 422 BEFORE_GO_LIVE), atau DISMISSED
 * (ditolak FMS, lalu super-admin menandai ditangani manual). Barisnya sudah berumur 60 hari (sejak dibuat) ketika mencapai status
 * akhir.
 */
function pruneJalurNyata(string $status): FmsOutbox
{
    $baris = FX::outboxSiap();
    DB::table('fms_outbox')->where('id', $baris->id)->update(['created_at' => now()->subDays(60)]);

    if ($status === FmsOutbox::SENT) {
        FX::palsukan([FX::sukses(201)]);
        Artisan::call('fms:kirim-outbox');
    } elseif ($status === FmsOutbox::IGNORED) {
        FX::palsukan([FX::galat(422, 'VALIDATION', 'BEFORE_GO_LIVE')]);
        Artisan::call('fms:kirim-outbox');
    } else {
        FX::palsukan([FX::galat(409, 'CONFLICT', 'ACCOUNT_NOT_CONFIGURED')]);
        Artisan::call('fms:kirim-outbox');
        app(FmsPenanganan::class)->tandaiSelesai(pruneSegar($baris), F::superAdmin(), 'Sudah dicatat manual oleh Finance');
    }

    $segar = pruneSegar($baris);
    expect($segar->status_sinkron)->toBe($status)->and($segar->payload)->not->toBeNull();

    return $segar;
}

it('riwayat percobaan lebih tua dari 90 hari dihapus; yang lebih muda tetap', function () {
    $baris = FX::outboxSiap();
    $lama = pruneRiwayat($baris, 91);
    $batas = pruneRiwayat($baris, 90);
    $baru = pruneRiwayat($baris, 89);

    $this->artisan('fms:prune')->expectsOutputToContain('percobaan_dihapus=1')->assertSuccessful();

    expect(DB::table('fms_outbox_percobaan')->where('id', $lama)->exists())->toBeFalse()
        ->and(DB::table('fms_outbox_percobaan')->where('id', $batas)->exists())->toBeTrue()
        ->and(DB::table('fms_outbox_percobaan')->where('id', $baru)->exists())->toBeTrue();
});

it('retensi riwayat dapat diatur lewat config', function () {
    $baris = FX::outboxSiap();
    config(['fms.percobaan_retensi_hari' => 30]);
    $lama = pruneRiwayat($baris, 31);
    $baru = pruneRiwayat($baris, 29);

    Artisan::call('fms:prune');

    expect(DB::table('fms_outbox_percobaan')->where('id', $lama)->exists())->toBeFalse()
        ->and(DB::table('fms_outbox_percobaan')->where('id', $baru)->exists())->toBeTrue();
});

it('payload dikosongkan 90 hari sejak dibuat pada baris SENT, DISMISSED, dan IGNORED; sidik jari dan metadata tetap', function (string $status) {
    $baris = prunePayloadBaris($status, 91);
    $sha = $baris->payload_sha256;
    DB::table('fms_outbox')->where('id', $baris->id)->update(['fms_invoice_number' => '00457']);
    $sebelum = pruneRow($baris);

    $this->artisan('fms:prune')->expectsOutputToContain('payload_dikosongkan=1')->assertSuccessful();

    $segar = FmsOutbox::query()->findOrFail($baris->id);
    expect($segar->payload)->toBeNull()
        ->and($segar->payload_sha256)->toBe($sha)
        ->and($segar->fms_invoice_number)->toBe('00457')
        ->and($segar->status_sinkron)->toBe($status)
        ->and($segar->event_id)->toBe($baris->event_id)
        // Hanya kolom payload yang berubah: nomor dokumen, status, seluruh waktu (termasuk updated_at) tetap.
        ->and(array_diff_key(pruneRow($baris), ['payload' => 1]))->toEqual(array_diff_key($sebelum, ['payload' => 1]));
})->with('status akhir yang dipangkas');

it('payload baris yang masih dikerjakan pengirim (PENDING, SENDING, FAILED_RETRYABLE) tidak pernah dikosongkan', function (string $status) {
    $baris = prunePayloadBaris($status, 400);

    Artisan::call('fms:prune');

    expect(FmsOutbox::query()->findOrFail($baris->id)->payload)->not->toBeNull();
})->with([FmsOutbox::PENDING, FmsOutbox::SENDING, FmsOutbox::FAILED_RETRYABLE]);

it('payload yang berumur tepat 90 hari atau kurang tidak dikosongkan', function () {
    $baris = prunePayloadBaris(FmsOutbox::SENT, 90);

    Artisan::call('fms:prune');

    expect(FmsOutbox::query()->findOrFail($baris->id)->payload)->not->toBeNull();
});

it('--dry-run hanya menghitung', function () {
    $baris = prunePayloadBaris(FmsOutbox::SENT, 400);
    pruneRiwayat($baris, 100);

    $this->artisan('fms:prune', ['--dry-run' => true])->expectsOutputToContain('percobaan_dihapus=1, payload_dikosongkan=1')->assertSuccessful();

    expect(DB::table('fms_outbox_percobaan')->count())->toBe(1)
        ->and(FmsOutbox::query()->findOrFail($baris->id)->payload)->not->toBeNull();
});

it('berjalan juga saat fitur FMS mati (data pribadi lama tetap harus dipangkas)', function () {
    $baris = prunePayloadBaris(FmsOutbox::SENT, 400);
    config(['fms.enabled' => false]);

    Artisan::call('fms:prune');

    expect(FmsOutbox::query()->findOrFail($baris->id)->payload)->toBeNull();
});

it('menghapus dalam beberapa kelompok bila jumlahnya melebihi satu kelompok', function () {
    $baris = FX::outboxSiap();
    $jumlah = \App\Services\Fms\FmsPemangkas::KELOMPOK + 5;

    foreach (array_chunk(range(1, $jumlah), 100) as $potongan) {
        DB::table('fms_outbox_percobaan')->insert(array_map(fn () => [
            'fms_outbox_id' => $baris->id, 'tipe' => 'POST', 'http_status' => 500, 'ringkasan' => 'uji', 'created_at' => now()->subDays(120),
        ], $potongan));
    }

    $this->artisan('fms:prune')->expectsOutputToContain('percobaan_dihapus='.$jumlah)->assertSuccessful();

    expect(FmsOutboxPercobaan::query()->count())->toBe(0);
});

it('prune tidak menyentuh pesanan maupun buku pembayaran', function () {
    prunePayloadBaris(FmsOutbox::SENT, 400);
    $sebelum = [DB::table('pesan_programs')->get()->toArray(), DB::table('pembayaran_pesanan')->get()->toArray()];

    Artisan::call('fms:prune');

    expect([DB::table('pesan_programs')->get()->toArray(), DB::table('pembayaran_pesanan')->get()->toArray()])->toEqual($sebelum);
});

// ---------------------------------------------------------------------------------------------------------------------
// F-5: aturan akhir (D8, 22 Des 2026). Hanya status akhir yang dipangkas, 90 hari SEJAK DIBUAT.
// ---------------------------------------------------------------------------------------------------------------------

it('batas 90 hari sejak dibuat: 89 dan 90 hari tetap, 91 hari dikosongkan', function (string $status, int $umur, bool $dikosongkan) {
    $baris = prunePayloadBaris($status, $umur);

    $this->artisan('fms:prune')->expectsOutputToContain('payload_dikosongkan='.($dikosongkan ? 1 : 0))->assertSuccessful();

    expect(pruneSegar($baris)->payload === null)->toBe($dikosongkan);
})->with('status akhir yang dipangkas')->with([[89, false], [90, false], [91, true]]);

it('baris SENT berumur 91 hari dikosongkan payload-nya; berumur 89 hari belum', function () {
    $sembilanPuluhSatu = prunePayloadBaris(FmsOutbox::SENT, 91);
    $delapanPuluhSembilan = prunePayloadBaris(FmsOutbox::SENT, 89);

    $this->artisan('fms:prune')->expectsOutputToContain('payload_dikosongkan=1')->assertSuccessful();

    expect(pruneSegar($sembilanPuluhSatu)->payload)->toBeNull()
        ->and(pruneSegar($delapanPuluhSembilan)->payload)->not->toBeNull();
});

it('baris yang belum selesai (PENDING, SENDING, FAILED_RETRYABLE, NEEDS_ADMIN) berumur 200 hari tidak dikosongkan, apa pun penanda waktunya', function (string $status) {
    $baris = prunePayloadBaris($status, 200);
    // Semua penanda waktu yang mungkin dipakai pemangkas dibuat 200 hari lalu, supaya hanya STATUS yang menahan pengosongan.
    DB::table('fms_outbox')->where('id', $baris->id)->update(['sent_at' => now()->subDays(200), 'diselesaikan_at' => now()->subDays(200)]);
    $sebelum = pruneRow($baris);

    $this->artisan('fms:prune')->expectsOutputToContain('payload_dikosongkan=0')->assertSuccessful();
    $this->artisan('fms:prune', ['--dry-run' => true])->expectsOutputToContain('payload_dikosongkan=0')->assertSuccessful();

    expect(pruneRow($baris))->toEqual($sebelum)->and(pruneSegar($baris)->payload)->not->toBeNull();
})->with('status yang belum selesai');

it('NEEDS_ADMIN tidak pernah dikosongkan, termasuk yang dieskalasi galat program (GALAT_PROGRAM) dan berumur 200 hari', function (?string $alasan) {
    $baris = prunePayloadBaris(FmsOutbox::NEEDS_ADMIN, 200, ['alasan' => $alasan, 'pesan_terakhir' => 'Perlu tindakan admin']);

    $this->artisan('fms:prune')->expectsOutputToContain('payload_dikosongkan=0')->assertSuccessful();

    $segar = pruneSegar($baris);
    expect($segar->payload)->not->toBeNull()->and($segar->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN)->and($segar->alasan)->toBe($alasan);
})->with([[null], ['GALAT_PROGRAM'], ['ACCOUNT_NOT_CONFIGURED'], ['RETRY_HABIS']]);

it('baris yang macet tidak pernah dipangkas, tetapi begitu ditangani (status akhir) ia ikut aturan sejak dibuat: payload yang sudah lewat 90 hari langsung dikosongkan', function () {
    $baris = prunePayloadBaris(FmsOutbox::NEEDS_ADMIN, 200);

    Artisan::call('fms:prune');
    expect(pruneSegar($baris)->payload)->not->toBeNull();

    // Super-admin menandai ditangani manual. Jam 90 hari TIDAK mulai dari penandaan: baris sudah dibuat 200 hari lalu, jadi data
    // pribadinya tidak ditahan 90 hari lagi sesudah selesai (aturan paling hemat data pribadi sampai pemilik memutuskan lain).
    app(FmsPenanganan::class)->tandaiSelesai(pruneSegar($baris), F::superAdmin(), 'Sudah dicatat manual oleh Finance');
    expect(pruneSegar($baris)->status_sinkron)->toBe(FmsOutbox::DISMISSED)->and(pruneSegar($baris)->payload)->not->toBeNull();

    $this->artisan('fms:prune')->expectsOutputToContain('payload_dikosongkan=1')->assertSuccessful();
    expect(pruneSegar($baris)->payload)->toBeNull();
});

it('baris macet yang masih muda tetap dikosongkan hanya 90 hari sejak dibuat, bukan sejak ditangani', function () {
    $baris = prunePayloadBaris(FmsOutbox::NEEDS_ADMIN, 30);

    app(FmsPenanganan::class)->tandaiSelesai(pruneSegar($baris), F::superAdmin(), 'Sudah dicatat manual oleh Finance');

    pruneMajuHari(59);
    Artisan::call('fms:prune');
    expect(pruneSegar($baris)->payload)->not->toBeNull();

    pruneMajuHari(2);
    $this->artisan('fms:prune')->expectsOutputToContain('payload_dikosongkan=1')->assertSuccessful();
    expect(pruneSegar($baris)->payload)->toBeNull();
});

it('basis waktunya created_at, bukan penanda status akhir: baris tua yang baru selesai langsung dikosongkan, baris muda tidak walau penandanya tua', function (string $status, int $umurDibuat, int $umurPenanda, bool $dikosongkan) {
    $baris = prunePayloadBaris($status, $umurPenanda, ['created_at' => now()->subDays($umurDibuat)]);

    Artisan::call('fms:prune');

    expect(pruneSegar($baris)->payload === null)->toBe($dikosongkan);
})->with('status akhir yang dipangkas')->with([
    'dibuat 400 hari lalu, selesai 10 hari lalu' => [400, 10, true],
    'dibuat 120 hari lalu, selesai 89 hari lalu' => [120, 89, true],
    'dibuat 120 hari lalu, selesai 91 hari lalu' => [120, 91, true],
    'dibuat 400 hari lalu, selesai 91 hari lalu' => [400, 91, true],
    'dibuat 90 hari lalu, penanda 400 hari lalu' => [90, 400, false],
    'dibuat 89 hari lalu, penanda 400 hari lalu' => [89, 400, false],
]);

it('penanda waktu status akhir yang kosong tidak mengubah apa pun: jamnya tetap created_at', function (string $status, int $umur, bool $dikosongkan) {
    $baris = prunePayloadBaris($status, 0, ['created_at' => now()->subDays($umur), pruneKolomPenanda($status) => null]);

    Artisan::call('fms:prune');

    expect(pruneSegar($baris)->payload === null)->toBe($dikosongkan);
})->with('status akhir yang dipangkas')->with([[89, false], [91, true]]);

it('masa simpan payload mengikuti config (30 hari: 31 hari dikosongkan, 29 hari tetap)', function (string $status) {
    config(['fms.payload_retensi_hari' => 30]);
    $lama = prunePayloadBaris($status, 31);
    $baru = prunePayloadBaris($status, 29);

    Artisan::call('fms:prune');

    expect(pruneSegar($lama)->payload)->toBeNull()->and(pruneSegar($baru)->payload)->not->toBeNull();
})->with('status akhir yang dipangkas');

it('masa simpan 180 hari lewat config: baris 91 hari yang tadinya dikosongkan kini tetap, 181 hari dikosongkan', function () {
    config(['fms.payload_retensi_hari' => 180]);
    $tengah = prunePayloadBaris(FmsOutbox::SENT, 91);
    $lama = prunePayloadBaris(FmsOutbox::SENT, 181);

    Artisan::call('fms:prune');

    expect(pruneSegar($tengah)->payload)->not->toBeNull()->and(pruneSegar($lama)->payload)->toBeNull();
});

it('pemangkasan idempoten: putaran kedua tidak mengosongkan apa pun dan tidak mengubah baris', function () {
    $semua = array_map(fn (string $status) => prunePayloadBaris($status, 91), [FmsOutbox::SENT, FmsOutbox::DISMISSED, FmsOutbox::IGNORED]);
    $macet = prunePayloadBaris(FmsOutbox::NEEDS_ADMIN, 91);

    $this->artisan('fms:prune')->expectsOutputToContain('payload_dikosongkan=3')->assertSuccessful();
    $sesudahPertama = array_map(fn (FmsOutbox $b) => pruneRow($b), [...$semua, $macet]);

    $this->artisan('fms:prune')->expectsOutputToContain('payload_dikosongkan=0')->assertSuccessful();

    expect(array_map(fn (FmsOutbox $b) => pruneRow($b), [...$semua, $macet]))->toEqual($sesudahPertama)
        ->and(pruneSegar($macet)->payload)->not->toBeNull();
});

it('--dry-run menghitung hanya baris yang memenuhi aturan baru dan tidak mengubah apa pun', function () {
    prunePayloadBaris(FmsOutbox::SENT, 91);
    prunePayloadBaris(FmsOutbox::NEEDS_ADMIN, 400);
    prunePayloadBaris(FmsOutbox::PENDING, 400);
    $sebelum = DB::table('fms_outbox')->orderBy('id')->get()->toArray();

    $this->artisan('fms:prune', ['--dry-run' => true])->expectsOutputToContain('payload_dikosongkan=1')->assertSuccessful();

    expect(DB::table('fms_outbox')->orderBy('id')->get()->toArray())->toEqual($sebelum);
});

it('pengosongan payload dalam beberapa kelompok bila jumlahnya melebihi satu kelompok; baris yang belum selesai tidak ikut', function () {
    $contoh = prunePayloadBaris(FmsOutbox::SENT, 91);
    $jumlah = FmsPemangkas::KELOMPOK + 5;

    // Baris tiruan langsung ke tabel; yang diuji hanya pemilihan dan penulisan per kelompok.
    pruneSisipkanSent($contoh, $jumlah);
    $macet = prunePayloadBaris(FmsOutbox::NEEDS_ADMIN, 400);

    $this->artisan('fms:prune')->expectsOutputToContain('payload_dikosongkan='.($jumlah + 1))->assertSuccessful();

    expect(DB::table('fms_outbox')->whereNotNull('payload')->pluck('id')->all())->toBe([$macet->id]);
});

it('retensi tidak sah di config (kosong, nol, negatif, teks) tidak menjadi satu hari: data tidak dihapus lebih awal dari 90 hari', function (mixed $nilai) {
    config(['fms.payload_retensi_hari' => $nilai, 'fms.percobaan_retensi_hari' => $nilai]);
    $baris = prunePayloadBaris(FmsOutbox::SENT, 30);
    $percobaan = pruneRiwayat($baris, 30);
    $payloadLama = prunePayloadBaris(FmsOutbox::SENT, 91);
    $percobaanLama = pruneRiwayat($payloadLama, 91);

    Artisan::call('fms:prune');

    expect(pruneSegar($baris)->payload)->not->toBeNull()
        ->and(DB::table('fms_outbox_percobaan')->where('id', $percobaan)->exists())->toBeTrue()
        ->and(pruneSegar($payloadLama)->payload)->toBeNull()
        ->and(DB::table('fms_outbox_percobaan')->where('id', $percobaanLama)->exists())->toBeFalse();
})->with(['nol' => [0], 'kosong' => [''], 'negatif' => [-5], 'huruf' => ['abc'], 'null' => [null]]);

it('pengosongan payload benar-benar dipecah per kelompok: tiap UPDATE hanya menyebut id kelompoknya, bukan satu UPDATE untuk semua baris', function () {
    $contoh = prunePayloadBaris(FmsOutbox::SENT, 91);
    $jumlah = FmsPemangkas::KELOMPOK * 2 + 4; // ditambah $contoh: tepat dua kelompok penuh dan satu sisa lima baris
    pruneSisipkanSent($contoh, $jumlah);

    $bind = pruneRekamSql('/^update\s+[`"]fms_outbox[`"]\s+set\s+[`"]payload[`"]/i', fn () => Artisan::call('fms:prune'));

    expect(DB::table('fms_outbox')->whereNotNull('payload')->count())->toBe(0)
        ->and($bind)->toHaveCount(3)
        // Tiap UPDATE membawa id kelompoknya (bind id + beberapa bind tetap untuk nilai null, status, dan batas waktu).
        ->and($bind[0])->toBeGreaterThan(FmsPemangkas::KELOMPOK)->toBeLessThan(FmsPemangkas::KELOMPOK + 10)
        ->and($bind[1])->toBeGreaterThan(FmsPemangkas::KELOMPOK)->toBeLessThan(FmsPemangkas::KELOMPOK + 10)
        ->and($bind[2])->toBeLessThan(20);
});

it('penghapusan riwayat percobaan benar-benar dipecah per kelompok: tiap DELETE hanya menyebut id kelompoknya', function () {
    $baris = FX::outboxSiap();
    $jumlah = FmsPemangkas::KELOMPOK + 5;

    foreach (array_chunk(range(1, $jumlah), 100) as $potongan) {
        DB::table('fms_outbox_percobaan')->insert(array_map(fn () => [
            'fms_outbox_id' => $baris->id, 'tipe' => 'POST', 'http_status' => 500, 'ringkasan' => 'uji', 'created_at' => now()->subDays(120),
        ], $potongan));
    }

    $bind = pruneRekamSql('/^delete\s+from\s+[`"]fms_outbox_percobaan[`"]/i', fn () => Artisan::call('fms:prune'));

    expect(FmsOutboxPercobaan::query()->count())->toBe(0)
        ->and($bind)->toBe([FmsPemangkas::KELOMPOK, 5]);
});

it('payload dikosongkan lewat jalur nyata 90 hari sejak baris dibuat (60 hari sebelum status akhir): 89 hari tetap, 91 hari kosong', function (string $status) {
    $baris = pruneJalurNyata($status);

    // Baris berumur 60 hari saat mencapai status akhir: 29 hari kemudian ia berumur 89 hari, dua hari sesudahnya 91 hari.
    pruneMajuHari(29);
    Artisan::call('fms:prune');
    expect(pruneSegar($baris)->payload)->not->toBeNull();

    pruneMajuHari(2);
    $this->artisan('fms:prune')->expectsOutputToContain('payload_dikosongkan=1')->assertSuccessful();

    $segar = pruneSegar($baris);
    expect($segar->payload)->toBeNull()->and($segar->status_sinkron)->toBe($status)->and($segar->payload_sha256)->not->toBeNull();
})->with('status akhir yang dipangkas');

it('SENT yang emailnya belum selesai tetap dipangkas payload-nya, dan email tetap terkirim sesudahnya (email tidak membaca payload)', function () {
    Mail::fake();
    $baris = FX::outboxTerkirim('FULL');
    expect($baris->status_sinkron)->toBe(FmsOutbox::SENT)->and($baris->status_email)->toBe(FmsOutbox::PENDING);

    pruneMajuHari(91);
    Artisan::call('fms:prune');
    expect(pruneSegar($baris)->payload)->toBeNull();

    FX::palsukan([FX::pdf()]);
    Artisan::call('fms:kirim-email');

    Mail::assertSent(InvoicePesertaMail::class, 1);
    expect(pruneSegar($baris)->status_email)->toBe(FmsOutbox::SENT)->and(pruneSegar($baris)->payload)->toBeNull();
});

it('NEEDS_ADMIN yang dibiarkan lama tetap diperiksa fms:periksa-status karena payload-nya tidak dipangkas', function () {
    $baris = FX::outboxSiap();
    FX::palsukan([FX::galat(409, 'CONFLICT', 'ACCOUNT_NOT_CONFIGURED')]);
    Artisan::call('fms:kirim-outbox');
    expect(pruneSegar($baris)->status_sinkron)->toBe(FmsOutbox::NEEDS_ADMIN);

    pruneMajuHari(200);
    Artisan::call('fms:prune');
    $rekam = FX::palsukan([FX::galat(404, 'NOT_FOUND', 'INVOICE_NOT_FOUND')]);
    Artisan::call('fms:periksa-status');

    expect(pruneSegar($baris)->payload)->not->toBeNull()->and(count($rekam))->toBe(1);
});
