<?php

use App\Models\FmsOutbox;
use App\Models\FmsOutboxPercobaan;
use App\Models\PembayaranPesanan;
use App\Models\PesanProgram;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\FmsFixtures;
use Tests\Support\PembayaranFixtures as F;

/**
 * Skema outbox FMS dan kolom transaksi Midtrans pada buku pembayaran: bentuk tabel, kunci unik, FK RESTRICT, idempotensi
 * migrasi, batas nama 64 karakter, dan model yang tidak membuang atribut diam-diam.
 */
const MIGRASI_OUTBOX = 'database/migrations/2026_12_20_100100_create_fms_outbox_tables.php';

const MIGRASI_KOLOM_TRANSAKSI = 'database/migrations/2026_12_20_100000_add_midtrans_transaksi_to_pembayaran_pesanan_table.php';

beforeEach(function () {
    F::siapkanPeran();
    $this->travelTo(Carbon::parse('2026-12-08 10:00:00', 'Asia/Jakarta'));
});

/** Satu pesanan dengan satu baris buku Midtrans, tanpa hook (FMS mati) supaya outbox bisa diisi tes secara langsung. */
function fmsBarisBuku(): array
{
    $pesanan = F::pesanan('FULL');
    $baris = FmsFixtures::catat($pesanan);

    return [$pesanan, $baris];
}

/** @return array<string, mixed> */
function fmsAtributOutbox(PesanProgram $pesanan, PembayaranPesanan $baris, array $ubah = []): array
{
    return $ubah + [
        'pesan_program_id' => $pesanan->id,
        'pembayaran_pesanan_id' => $baris->id,
        'event_id' => 'midtrans:'.$pesanan->uuid,
        'order_uuid' => $pesanan->uuid,
        'idempotency_key' => 'wp:midtrans:'.$pesanan->uuid,
        'status_sinkron' => FmsOutbox::PENDING,
    ];
}

function fmsSisipOutbox(PesanProgram $pesanan, PembayaranPesanan $baris, array $ubah = []): FmsOutbox
{
    $outbox = new FmsOutbox;
    $outbox->forceFill(fmsAtributOutbox($pesanan, $baris, $ubah))->save();

    return $outbox;
}

it('membuat tabel fms_outbox dan fms_outbox_percobaan dengan kolom yang dirancang', function () {
    expect(Schema::hasTable('fms_outbox'))->toBeTrue()
        ->and(Schema::hasTable('fms_outbox_percobaan'))->toBeTrue();

    foreach ([
        'pesan_program_id', 'pembayaran_pesanan_id', 'event_id', 'order_uuid', 'payload', 'payload_sha256', 'status_sinkron',
        'alasan', 'pesan_terakhir', 'percobaan', 'resend_seq', 'idempotency_key', 'next_attempt_at', 'locked_until',
        'last_http_status', 'fms_request_id', 'sent_at', 'fms_invoice_number', 'fms_document_type', 'fms_payment_status',
        'status_email', 'email_percobaan', 'email_next_attempt_at', 'email_locked_until', 'email_sent_at', 'email_dokumen',
        'email_pesan_terakhir', 'dibuat_ulang_oleh', 'diselesaikan_oleh', 'diselesaikan_at', 'catatan_penanganan',
        'created_at', 'updated_at',
    ] as $kolom) {
        expect(Schema::hasColumn('fms_outbox', $kolom))->toBeTrue("fms_outbox.{$kolom} tidak ada");
    }

    foreach ([
        'fms_outbox_id', 'tipe', 'idempotency_key', 'http_status', 'kode', 'reason', 'fms_request_id', 'durasi_ms',
        'ringkasan', 'oleh', 'created_at',
    ] as $kolom) {
        expect(Schema::hasColumn('fms_outbox_percobaan', $kolom))->toBeTrue("fms_outbox_percobaan.{$kolom} tidak ada");
    }
});

it('tidak memakai nama kolom "status" di outbox (pemindai satu-pintu-tulis dan pesan_programs.status)', function () {
    expect(Schema::hasColumn('fms_outbox', 'status'))->toBeFalse()
        ->and(Schema::hasColumn('fms_outbox', 'status_sinkron'))->toBeTrue();
});

it('menambah kolom transaksi Midtrans yang nullable pada pembayaran_pesanan', function () {
    expect(Schema::hasColumn('pembayaran_pesanan', 'midtrans_transaction_id'))->toBeTrue()
        ->and(Schema::hasColumn('pembayaran_pesanan', 'midtrans_transaction_status'))->toBeTrue();

    $kolom = collect(Schema::getColumns('pembayaran_pesanan'))->keyBy('name');

    expect($kolom['midtrans_transaction_id']['nullable'])->toBeTrue()
        ->and($kolom['midtrans_transaction_status']['nullable'])->toBeTrue();
});

it('nama index dan foreign key di migrasi eksplisit dan tidak lebih dari 64 karakter', function () {
    $sumber = file_get_contents(base_path(MIGRASI_OUTBOX));
    preg_match_all("/'(fms_outbox[a-z_]*)'/", $sumber, $cocok);
    $nama = array_values(array_unique(array_filter($cocok[1], fn (string $n) => $n !== 'fms_outbox' && $n !== 'fms_outbox_percobaan')));

    expect($nama)->not->toBeEmpty();

    foreach ($nama as $satu) {
        expect(strlen($satu))->toBeLessThanOrEqual(64, "Nama {$satu} melebihi 64 karakter");
    }

    // Index yang dibutuhkan pengirim (status + jadwal) dan email.
    expect($nama)->toContain('fms_outbox_status_next_index')
        ->toContain('fms_outbox_email_next_index')
        ->toContain('fms_outbox_pembayaran_unique')
        ->toContain('fms_outbox_event_unique');
});

it('migrasi idempoten: dijalankan ulang tidak melempar dan tidak mengubah data', function () {
    [$pesanan, $baris] = fmsBarisBuku();
    fmsSisipOutbox($pesanan, $baris);

    foreach ([MIGRASI_KOLOM_TRANSAKSI, MIGRASI_OUTBOX] as $berkas) {
        $migrasi = require base_path($berkas);
        $migrasi->up();
        $migrasi->up();
    }

    expect(FmsOutbox::query()->count())->toBe(1)
        ->and(Schema::hasTable('fms_outbox_percobaan'))->toBeTrue();
});

it('migrasi memakai anonymous class tanpa ->change(), SKIP LOCKED, atau doctrine (kode tanpa komentar)', function () {
    foreach ([MIGRASI_OUTBOX, MIGRASI_KOLOM_TRANSAKSI] as $berkas) {
        $kode = '';
        foreach (token_get_all(file_get_contents(base_path($berkas))) as $token) {
            if (! is_array($token) || ! in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                $kode .= is_array($token) ? $token[1] : $token;
            }
        }

        expect($kode)->toContain('return new class extends Migration')
            ->not->toContain('->change()')
            ->not->toContain('SKIP LOCKED')
            ->not->toContain('doctrine');
    }
});

it('down lalu up membuat ulang kedua tabel outbox', function () {
    $migrasi = require base_path(MIGRASI_OUTBOX);

    $migrasi->down();
    expect(Schema::hasTable('fms_outbox'))->toBeFalse()
        ->and(Schema::hasTable('fms_outbox_percobaan'))->toBeFalse();

    $migrasi->up();
    expect(Schema::hasTable('fms_outbox'))->toBeTrue()
        ->and(Schema::hasTable('fms_outbox_percobaan'))->toBeTrue();
});

it('satu baris buku pembayaran hanya boleh punya satu baris outbox (UNIQUE)', function () {
    [$pesanan, $baris] = fmsBarisBuku();
    fmsSisipOutbox($pesanan, $baris);

    expect(fn () => fmsSisipOutbox($pesanan, $baris, ['event_id' => 'midtrans:lain']))->toThrow(QueryException::class)
        ->and(FmsOutbox::query()->count())->toBe(1);
});

it('event_id harus unik di seluruh outbox (UNIQUE)', function () {
    [$pesanan1, $baris1] = fmsBarisBuku();
    [$pesanan2, $baris2] = fmsBarisBuku();
    fmsSisipOutbox($pesanan1, $baris1, ['event_id' => 'midtrans:kembar']);

    expect(fn () => fmsSisipOutbox($pesanan2, $baris2, ['event_id' => 'midtrans:kembar']))->toThrow(QueryException::class);
});

it('baris buku dan pesanan yang punya outbox tidak bisa dihapus (FK RESTRICT)', function () {
    [$pesanan, $baris] = fmsBarisBuku();
    fmsSisipOutbox($pesanan, $baris);

    expect(fn () => DB::table('pembayaran_pesanan')->where('id', $baris->id)->delete())->toThrow(QueryException::class)
        ->and(fn () => DB::table('pesan_programs')->where('id', $pesanan->id)->delete())->toThrow(QueryException::class)
        ->and(FmsOutbox::query()->count())->toBe(1);
});

it('riwayat percobaan ikut terhapus bersama baris outbox-nya (CASCADE)', function () {
    [$pesanan, $baris] = fmsBarisBuku();
    $outbox = fmsSisipOutbox($pesanan, $baris);

    $percobaan = new FmsOutboxPercobaan;
    $percobaan->forceFill([
        'fms_outbox_id' => $outbox->id,
        'tipe' => FmsOutboxPercobaan::TIPE_POST,
        'http_status' => 201,
    ])->save();

    expect($percobaan->fresh()->created_at)->not->toBeNull()
        ->and(FmsOutboxPercobaan::query()->count())->toBe(1);

    DB::table('fms_outbox')->where('id', $outbox->id)->delete();

    expect(FmsOutboxPercobaan::query()->count())->toBe(0);
});

it('nilai bawaan baris outbox: PENDING, nol percobaan, urutan kirim 1, email belum relevan', function () {
    [$pesanan, $baris] = fmsBarisBuku();

    DB::table('fms_outbox')->insert([
        'pesan_program_id' => $pesanan->id,
        'pembayaran_pesanan_id' => $baris->id,
        'event_id' => 'midtrans:'.$pesanan->uuid,
        'order_uuid' => (string) $pesanan->uuid,
        'idempotency_key' => 'wp:midtrans:'.$pesanan->uuid,
    ]);

    $segar = FmsOutbox::query()->sole();

    expect($segar->status_sinkron)->toBe(FmsOutbox::PENDING)
        ->and($segar->percobaan)->toBe(0)
        ->and($segar->resend_seq)->toBe(1)
        ->and($segar->email_percobaan)->toBe(0)
        ->and($segar->status_email)->toBeNull()
        ->and($segar->payload)->toBeNull();
});

it('payload beku (data pribadi peserta) tidak ikut serialisasi model', function () {
    [$pesanan, $baris] = fmsBarisBuku();
    $outbox = fmsSisipOutbox($pesanan, $baris, ['payload' => '{"nama":"Budi"}', 'payload_sha256' => hash('sha256', '{"nama":"Budi"}')]);

    $segar = FmsOutbox::query()->find($outbox->id);

    expect($segar->payload)->toBe('{"nama":"Budi"}')
        ->and($segar->toArray())->not->toHaveKey('payload')
        ->and($segar->toJson())->not->toContain('Budi');
});

it('model outbox tidak membuang atribut diam-diam: mass assignment ditolak, forceFill berhasil', function () {
    expect(fn () => FmsOutbox::query()->create(['order_uuid' => 'x']))->toThrow(MassAssignmentException::class)
        ->and(fn () => FmsOutboxPercobaan::query()->create(['tipe' => 'POST']))->toThrow(MassAssignmentException::class);
});

it('kunci idempotensi: wp:<externalId> untuk urutan 1 dan wp:<externalId>:r<n> untuk kirim ulang', function () {
    $eventId = 'midtrans:9b1f2c1e-3a45-4c0e-9d3b-0f6a7e1b2c3d';

    expect(FmsOutbox::kunciIdempotensi($eventId))->toBe('wp:'.$eventId)
        ->and(FmsOutbox::kunciIdempotensi($eventId, 1))->toBe('wp:'.$eventId)
        ->and(FmsOutbox::kunciIdempotensi($eventId, 2))->toBe('wp:'.$eventId.':r2')
        ->and(FmsOutbox::kunciIdempotensi($eventId, 13))->toBe('wp:'.$eventId.':r13')
        ->and(strlen(FmsOutbox::kunciIdempotensi($eventId, 99999)))->toBeLessThanOrEqual(128);
});

it('relasi outbox ke pesanan, pembayaran, dan riwayat memuat tanpa lazy loading', function () {
    [$pesanan, $baris] = fmsBarisBuku();
    fmsSisipOutbox($pesanan, $baris);

    $outbox = FmsOutbox::query()->with(['pesanan', 'pembayaran', 'riwayat'])->sole();

    expect($outbox->pesanan->is($pesanan))->toBeTrue()
        ->and($outbox->pembayaran->is($baris))->toBeTrue()
        ->and($outbox->riwayat)->toHaveCount(0);
});

it('pesanan yang di-soft-delete tetap terbaca dari outbox (withTrashed)', function () {
    [$pesanan, $baris] = fmsBarisBuku();
    fmsSisipOutbox($pesanan, $baris);
    $pesanan->delete();

    $outbox = FmsOutbox::query()->with('pesanan')->sole();

    expect($outbox->pesanan)->not->toBeNull()
        ->and($outbox->pesanan->trashed())->toBeTrue();
});

it('buku pembayaran menyimpan transaction_id dan transaction_status Midtrans permanen', function () {
    $pesanan = F::pesanan('FULL');
    $transaksi = FmsFixtures::transaksi($pesanan, ['transaction_id' => 'b6c1f0de-1c2d-4e5f-8a9b-0c1d2e3f4a5b']);

    F::layanan()->catatDariMidtrans($pesanan, $transaksi);

    $baris = PembayaranPesanan::query()->where('pesan_program_id', $pesanan->id)->sole();

    expect($baris->midtrans_transaction_id)->toBe('b6c1f0de-1c2d-4e5f-8a9b-0c1d2e3f4a5b')
        ->and($baris->midtrans_transaction_status)->toBe('settlement')
        ->and($baris->midtrans_order_id)->toBe((string) $pesanan->order_id);
});

it('transaksi tanpa transaction_id menyimpan NULL, tanpa mengubah pencatatan uang', function () {
    $pesanan = F::pesanan('FULL');
    $transaksi = FmsFixtures::transaksi($pesanan);
    unset($transaksi->transaction_id, $transaksi->transaction_status);

    F::layanan()->catatDariMidtrans($pesanan, $transaksi);

    $baris = PembayaranPesanan::query()->where('pesan_program_id', $pesanan->id)->sole();

    expect($baris->midtrans_transaction_id)->toBeNull()
        ->and($baris->midtrans_transaction_status)->toBeNull()
        ->and($baris->nominal)->toBe(1500000)
        ->and($pesanan->fresh()->status)->toBe('paid_full');
});

it('pembayaran manual dan migrasi tidak pernah mengisi kolom transaksi Midtrans', function () {
    $pesanan = F::pesanan('DP');

    F::layanan()->catat($pesanan, F::data(['jenis' => 'dp', 'nominal' => 500000]), F::admin());

    $baris = PembayaranPesanan::query()->where('pesan_program_id', $pesanan->id)->sole();

    expect($baris->sumber)->toBe('manual')
        ->and($baris->midtrans_transaction_id)->toBeNull()
        ->and($baris->midtrans_transaction_status)->toBeNull();
});
