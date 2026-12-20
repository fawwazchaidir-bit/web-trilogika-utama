<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Satu baris = satu pembayaran Midtrans terverifikasi yang harus dilaporkan ke FMS (invoice otomatis). Ditulis dalam
 * transaksi yang SAMA dengan baris buku pembayarannya (PembayaranService::catatDariMidtrans lewat
 * FmsOutboxService), dan dikirim kemudian oleh command terjadwal; tidak pernah ada HTTP di jalur webhook.
 *
 * Tidak ada kolom $fillable: baris dibuat dan diubah dengan forceFill([...]) di FmsOutboxService (sama dengan
 * PembayaranPesanan), sehingga tidak ada jalan masuk mass assignment dari request. `payload` memuat data pribadi
 * peserta (nama, email, telepon) sehingga disembunyikan dari serialisasi (toArray/JSON) dan tidak dicatat ke Activity
 * Log (model ini tanpa AuditsChanges). Kolom status bernama status_sinkron (bukan `status`) supaya tidak tertukar
 * dengan pesan_programs.status.
 */
class FmsOutbox extends Model
{
    protected $table = 'fms_outbox';

    // Status sinkron ke FMS (kolom status_sinkron).
    public const PENDING = 'PENDING';

    public const SENDING = 'SENDING';

    public const SENT = 'SENT';

    public const FAILED_RETRYABLE = 'FAILED_RETRYABLE';

    public const NEEDS_ADMIN = 'NEEDS_ADMIN';

    public const IGNORED = 'IGNORED';

    public const DISMISSED = 'DISMISSED';

    public const STATUS_SINKRON = [
        self::PENDING, self::SENDING, self::SENT, self::FAILED_RETRYABLE, self::NEEDS_ADMIN, self::IGNORED, self::DISMISSED,
    ];

    /**
     * Email otomatis SENGAJA tidak dikirim untuk baris ini (kolom status_email). Dipakai baris susulan hasil pencocokan
     * celah (fms:cocokkan-outbox): pembayarannya terjadi sebelum fitur menyala, jadi peserta tidak boleh tiba-tiba
     * menerima email invoice lama. Admin tetap dapat memakai "Kirim ulang email" (mengubahnya menjadi PENDING).
     */
    public const EMAIL_DILEWATI = 'DILEWATI';

    // Status email peserta (kolom status_email; NULL = belum relevan). Memakai nilai yang sama dengan sinkron.
    public const EMAIL_STATUS = [
        self::PENDING, self::SENDING, self::SENT, self::FAILED_RETRYABLE, self::NEEDS_ADMIN, self::EMAIL_DILEWATI,
    ];

    /** Awalan kunci idempotensi: wp:<externalId> (percobaan pertama dan semua retry otomatis), wp:<externalId>:r<n> (kirim ulang). */
    public const AWALAN_KUNCI = 'wp:';

    protected $casts = [
        'percobaan' => 'integer',
        'resend_seq' => 'integer',
        'last_http_status' => 'integer',
        'email_percobaan' => 'integer',
        'next_attempt_at' => 'datetime',
        'locked_until' => 'datetime',
        'sent_at' => 'datetime',
        'email_next_attempt_at' => 'datetime',
        'email_locked_until' => 'datetime',
        'email_sent_at' => 'datetime',
        'diselesaikan_at' => 'datetime',
    ];

    /** Payload beku memuat data pribadi peserta: jangan ikut tersaji lewat toArray()/toJson(). */
    protected $hidden = ['payload'];

    /**
     * Kunci idempotensi untuk urutan kirim ke-$resendSeq: wp:<eventId> untuk 1 (juga semua retry otomatis, karena kunci
     * lama memutar jawaban lama), wp:<eventId>:r<n> untuk kirim ulang setelah penyebab penolakan diperbaiki.
     */
    public static function kunciIdempotensi(string $eventId, int $resendSeq = 1): string
    {
        return self::AWALAN_KUNCI.$eventId.($resendSeq > 1 ? ':r'.$resendSeq : '');
    }

    /** Pesanan pemilik. withTrashed: pesanan yang di-soft-delete tidak boleh membuat event "hilang". */
    public function pesanan(): BelongsTo
    {
        return $this->belongsTo(PesanProgram::class, 'pesan_program_id')->withTrashed();
    }

    public function pembayaran(): BelongsTo
    {
        return $this->belongsTo(PembayaranPesanan::class, 'pembayaran_pesanan_id');
    }

    /** Riwayat panggilan ke FMS (bukan atribut `percobaan`, yang berisi hitungan POST). */
    public function riwayat(): HasMany
    {
        return $this->hasMany(FmsOutboxPercobaan::class, 'fms_outbox_id');
    }

    /**
     * Daftar kerja "Sinkron FMS" dan angka badge sidebar: baris yang butuh tindakan manusia. Dua keadaan: sinkron ke FMS
     * berhenti di NEEDS_ADMIN, atau sinkron sudah SENT tetapi email ke peserta berhenti di NEEDS_ADMIN (email tidak sah,
     * SMTP gagal berulang). Baris IGNORED, DISMISSED, dan yang masih mencoba otomatis (FAILED_RETRYABLE) tidak termasuk.
     * Satu definisi untuk filter daftar pendaftar (?fms=perlu_tindakan), halaman daftar, dan badge, supaya angkanya sama.
     */
    public function scopePerluTindakan(Builder $query): Builder
    {
        return $query->where(function (Builder $w) {
            $w->where($this->qualifyColumn('status_sinkron'), self::NEEDS_ADMIN)
                ->orWhere(function (Builder $e) {
                    $e->where($this->qualifyColumn('status_sinkron'), self::SENT)
                        ->where($this->qualifyColumn('status_email'), self::NEEDS_ADMIN);
                });
        });
    }

    /**
     * Email peserta yang boleh dikerjakan sekarang: sinkron SENT, email belum pernah terkirim (email_sent_at kosong =
     * penjaga email ganda), dan salah satu dari: PENDING/FAILED_RETRYABLE yang jadwalnya sudah tiba, atau SENDING yang
     * lease-nya habis (prosesnya mati). Dipakai daftar kandidat dan klaim agar keduanya tidak pernah berbeda pendapat.
     */
    public function scopeEmailJatuhTempo(Builder $query, CarbonInterface $sekarang): Builder
    {
        return $query
            ->where($this->qualifyColumn('status_sinkron'), self::SENT)
            ->whereNull($this->qualifyColumn('email_sent_at'))
            ->where(function (Builder $w) use ($sekarang) {
                $w->where(function (Builder $a) use ($sekarang) {
                    $a->whereIn($this->qualifyColumn('status_email'), [self::PENDING, self::FAILED_RETRYABLE])
                        ->where(fn (Builder $t) => $t->whereNull($this->qualifyColumn('email_next_attempt_at'))->orWhere($this->qualifyColumn('email_next_attempt_at'), '<=', $sekarang));
                })->orWhere(function (Builder $b) use ($sekarang) {
                    $b->where($this->qualifyColumn('status_email'), self::SENDING)
                        ->where(fn (Builder $t) => $t->whereNull($this->qualifyColumn('email_locked_until'))->orWhere($this->qualifyColumn('email_locked_until'), '<', $sekarang));
                });
            });
    }

    /**
     * Apakah tabel outbox sudah ada? Pada jendela antara kode baru terpasang dan `php artisan migrate`, halaman admin
     * (daftar pendaftar, detail, sidebar) tidak boleh menjadi 500 hanya karena kolom/badge FMS. Gagal membaca = false.
     */
    public static function tabelAda(): bool
    {
        try {
            return Schema::hasTable((new self)->getTable());
        } catch (Throwable) {
            return false;
        }
    }
}
