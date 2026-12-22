<?php

use App\Models\FmsOutbox;
use App\Models\FmsOutboxPercobaan;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\FmsFixtures as FX;
use Tests\Support\PembayaranFixtures as F;

/**
 * fms:prune (harian): riwayat percobaan > 90 hari dihapus; payload beku (data pribadi peserta) > 365 hari dikosongkan pada
 * baris yang sudah tidak dikerjakan pengirim, sidik jari dan metadata tetap. Berjalan juga saat fitur mati. Keputusan D8.
 */
beforeEach(function () {
    F::siapkanPeran();
    config(['midtrans.server_key' => 'SB-Mid-server-TEST']);
    $this->travelTo(Carbon::parse('2026-12-08 10:00:00', 'Asia/Jakarta'));
});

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

function prunePayloadBaris(string $status, int $umurHari): FmsOutbox
{
    $baris = FX::outboxSiap();
    DB::table('fms_outbox')->where('id', $baris->id)->update(['status_sinkron' => $status, 'created_at' => now()->subDays($umurHari)]);

    return FmsOutbox::query()->findOrFail($baris->id);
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

it('payload lebih tua dari 365 hari dikosongkan pada baris selesai/berhenti, sidik jari dan metadata tetap', function (string $status) {
    $baris = prunePayloadBaris($status, 366);
    $sha = $baris->payload_sha256;
    DB::table('fms_outbox')->where('id', $baris->id)->update(['fms_invoice_number' => '00457']);

    $this->artisan('fms:prune')->expectsOutputToContain('payload_dikosongkan=1')->assertSuccessful();

    $segar = FmsOutbox::query()->findOrFail($baris->id);
    expect($segar->payload)->toBeNull()
        ->and($segar->payload_sha256)->toBe($sha)
        ->and($segar->fms_invoice_number)->toBe('00457')
        ->and($segar->status_sinkron)->toBe($status)
        ->and($segar->event_id)->toBe($baris->event_id);
})->with([FmsOutbox::SENT, FmsOutbox::NEEDS_ADMIN, FmsOutbox::IGNORED, FmsOutbox::DISMISSED]);

it('payload baris yang masih dikerjakan pengirim (PENDING, SENDING, FAILED_RETRYABLE) tidak pernah dikosongkan', function (string $status) {
    $baris = prunePayloadBaris($status, 400);

    Artisan::call('fms:prune');

    expect(FmsOutbox::query()->findOrFail($baris->id)->payload)->not->toBeNull();
})->with([FmsOutbox::PENDING, FmsOutbox::SENDING, FmsOutbox::FAILED_RETRYABLE]);

it('payload yang berumur tepat 365 hari atau kurang tidak dikosongkan', function () {
    $baris = prunePayloadBaris(FmsOutbox::SENT, 365);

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
