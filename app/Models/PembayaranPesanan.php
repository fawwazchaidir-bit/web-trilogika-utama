<?php

namespace App\Models;

use App\Models\Concerns\AuditsChanges;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Satu pembayaran pesanan = satu baris. Baris TIDAK PERNAH dihapus: salah input di-void (dibatalkan_at + alasan_batal),
 * dan refund adalah baris tersendiri (nominal tetap positif; tandanya dihitung dari `jenis`, lihat nilai_bersih).
 *
 * Penulisan hanya lewat App\Services\Payment\PembayaranService (satu pintu tulis). Karena itu tidak ada kolom $fillable:
 * service mengisi dengan forceFill, dan mass assignment dari request tidak punya jalan masuk. total_dibayar di
 * pesan_programs adalah cache dari SUM baris yang berlaku; hanya PembayaranService yang menjaganya tetap cocok.
 */
class PembayaranPesanan extends Model
{
    use AuditsChanges, HasFactory;

    protected $table = 'pembayaran_pesanan';

    /** Pembayaran sedikit dan penting, jadi pembuatan dan perubahan SEMUANYA dicatat (tidak ada penghapusan). */
    protected static $recordEvents = ['created', 'updated'];

    // Jenis
    public const JENIS_DP = 'dp';

    public const JENIS_PELUNASAN = 'pelunasan';

    public const JENIS_PENUH = 'penuh';

    public const JENIS_REFUND = 'refund';

    public const JENIS = [self::JENIS_DP, self::JENIS_PELUNASAN, self::JENIS_PENUH, self::JENIS_REFUND];

    /** Label tampilan jenis (bahasa Indonesia). */
    public const LABEL_JENIS = [
        self::JENIS_DP => 'DP',
        self::JENIS_PELUNASAN => 'Pelunasan',
        self::JENIS_PENUH => 'Pembayaran Penuh',
        self::JENIS_REFUND => 'Refund',
    ];

    // Sumber
    public const SUMBER_MIDTRANS = 'midtrans';

    public const SUMBER_MANUAL = 'manual';

    public const SUMBER_MIGRASI = 'migrasi';

    public const SUMBER = [self::SUMBER_MIDTRANS, self::SUMBER_MANUAL, self::SUMBER_MIGRASI];

    public const LABEL_SUMBER = [
        self::SUMBER_MIDTRANS => 'Midtrans',
        self::SUMBER_MANUAL => 'Manual',
        self::SUMBER_MIGRASI => 'Migrasi data lama',
    ];

    // Metode pembayaran manual (metode Midtrans bebas: qris, bank_transfer, gopay, ...)
    public const METODE_TUNAI = 'tunai';

    public const METODE_TRANSFER_LANGSUNG = 'transfer_langsung';

    public const METODE_EDC = 'edc';

    public const METODE_LAINNYA = 'lainnya';

    public const METODE_MANUAL = [
        self::METODE_TUNAI,
        self::METODE_TRANSFER_LANGSUNG,
        self::METODE_EDC,
        self::METODE_LAINNYA,
    ];

    public const LABEL_METODE_MANUAL = [
        self::METODE_TUNAI => 'Tunai',
        self::METODE_TRANSFER_LANGSUNG => 'Transfer langsung',
        self::METODE_EDC => 'EDC',
        self::METODE_LAINNYA => 'Lainnya',
    ];

    /**
     * Ekspresi SQL nilai bersih per baris (refund negatif), untuk SUM omzet di MySQL maupun SQLite. CAST AS SIGNED
     * wajib: nominal berkolom UNSIGNED, dan di MySQL operasi yang menghasilkan angka negatif dari kolom UNSIGNED
     * (mis. 0 - nominal) menjadi error "BIGINT UNSIGNED value is out of range".
     */
    public const SQL_NILAI_BERSIH = "CASE WHEN jenis = 'refund' THEN -CAST(nominal AS SIGNED) ELSE CAST(nominal AS SIGNED) END";

    /**
     * Penjaga terakhir terhadap penghapusan: riwayat uang tidak boleh hilang, termasuk lewat tinker atau skrip sekali
     * pakai. Salah input dikoreksi dengan void (PembayaranService::batalkan). Query massal langsung ke tabel tidak lewat
     * hook ini; itu dijaga tes satu-pintu-tulis yang memeriksa sumber kode.
     */
    protected static function booted(): void
    {
        static::deleting(function (self $pembayaran) {
            throw new LogicException('Baris pembayaran tidak boleh dihapus. Gunakan PembayaranService::batalkan() untuk membatalkannya (void).');
        });
    }

    /** Atribut yang dicatat ke log aktivitas (lihat AuditsChanges). Path bukti boleh (isi berkas tidak ada di log). */
    protected function auditAttributes(): array
    {
        return [
            'pesan_program_id', 'jenis', 'nominal', 'admin_fee', 'sumber', 'metode', 'midtrans_order_id',
            'midtrans_transaction_id', 'midtrans_transaction_status', 'dibayar_at',
            'no_kwitansi', 'bukti_bayar', 'dicatat_oleh', 'perlu_rekonsiliasi',
            'dibatalkan_at', 'dibatalkan_oleh', 'alasan_batal',
        ];
    }

    protected $casts = [
        'nominal' => 'integer',
        'admin_fee' => 'integer',
        'dibayar_at' => 'datetime',
        'dibatalkan_at' => 'datetime',
        'perlu_rekonsiliasi' => 'boolean',
    ];

    /** Pesanan pemilik pembayaran. withTrashed: pembayaran pesanan yang di-soft-delete tidak boleh "hilang". */
    public function pesanan(): BelongsTo
    {
        return $this->belongsTo(PesanProgram::class, 'pesan_program_id')->withTrashed();
    }

    public function pencatat(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dicatat_oleh');
    }

    public function pembatal(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dibatalkan_oleh');
    }

    /** Hanya pembayaran yang berlaku (belum di-void). */
    public function scopeBerlaku(Builder $query): Builder
    {
        return $query->whereNull($this->qualifyColumn('dibatalkan_at'));
    }

    /** Hanya pembayaran yang masih menunggu rekonsiliasi (hasil backfill yang tidak pasti). */
    public function scopePerluRekonsiliasi(Builder $query): Builder
    {
        return $query->where($this->qualifyColumn('perlu_rekonsiliasi'), true);
    }

    /**
     * Daftar kerja halaman rekonsiliasi dan angka badge di menu: baris bertanda perlu_rekonsiliasi yang MASIH BERLAKU.
     * Baris yang sudah di-void tidak ikut karena tidak bisa dikoreksi (service menolaknya) dan tidak lagi memengaruhi uang
     * yang diterima, jadi tidak ada gunanya menahan daftar agar tidak pernah kosong. Satu definisi untuk semua pemakainya.
     */
    public function scopeMenungguRekonsiliasi(Builder $query): Builder
    {
        return $query->perluRekonsiliasi()->berlaku();
    }

    /** Nominal bertanda: refund negatif, selain itu positif. Dasar omzet (basis kas) dan total_dibayar. */
    protected function nilaiBersih(): Attribute
    {
        return Attribute::get(fn () => $this->jenis === self::JENIS_REFUND ? -(int) $this->nominal : (int) $this->nominal);
    }

    public function isRefund(): bool
    {
        return $this->jenis === self::JENIS_REFUND;
    }

    public function isVoid(): bool
    {
        return $this->dibatalkan_at !== null;
    }

    /**
     * Baris pelunasan buatan backfill (bukan uang yang dicatat orang atau Midtrans). Hanya baris ini yang bisa ditandai
     * "bukan pelunasan (harga program naik)" di halaman rekonsiliasi.
     */
    public function isPelunasanBackfill(): bool
    {
        return $this->jenis === self::JENIS_PELUNASAN && $this->sumber === self::SUMBER_MIGRASI;
    }

    /**
     * Frasa jenis di awal kalimat pesan: "Pembayaran DP", "Pembayaran Pelunasan", dan "Pembayaran Penuh" (label jenis penuh
     * sudah memuat kata Pembayaran, jadi tidak diawali lagi: bukan "Pembayaran Pembayaran Penuh").
     */
    public function frasaPembayaran(): string
    {
        return $this->jenis === self::JENIS_PENUH ? $this->labelJenis() : 'Pembayaran '.$this->labelJenis();
    }

    public function labelJenis(): string
    {
        return self::LABEL_JENIS[$this->jenis] ?? (string) $this->jenis;
    }
}
