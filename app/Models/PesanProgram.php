<?php

namespace App\Models;

use App\Models\Concerns\AuditsChanges;
use App\Services\Payment\MidtransPaymentService;
use App\Services\Payment\TagihanResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class PesanProgram extends Model
{
    use HasFactory, SoftDeletes, AuditsChanges;

    /** Pendaftaran publik masuk tiap hari: yang dicatat hanya perubahan status/nominal dan penghapusan, bukan tiap pendaftaran baru. */
    protected static $recordEvents = ['updated', 'deleted', 'restored'];

    /** Atribut yang dicatat ke log aktivitas (lihat AuditsChanges). */
    protected function auditAttributes(): array
    {
        return [
            'status', 'payment_type', 'harga', 'admin_fee', 'discount_amount', 'midtrans_status', 'paid_at',
            'total_tagihan', 'total_dibayar', 'lunas_at',
            // Pendaftar manual: siapa yang menginput dan alasan harga khusus (catatan_admin sengaja tidak dicatat: teks bebas).
            'dibuat_oleh', 'alasan_harga_khusus',
        ];
    }

    /**
     * Kolom ringkasan pembayaran: cache dari riwayat di pembayaran_pesanan, hanya ditulis PembayaranService. Impor data
     * dari backup (seeder) membuangnya supaya pesanan dianggap "lama" dan dibangun lewat `pembayaran:backfill`.
     */
    public const KOLOM_RINGKASAN_PEMBAYARAN = ['total_tagihan', 'total_dibayar', 'lunas_at'];

    protected $casts = [
        'total_tagihan' => 'integer',
        'total_dibayar' => 'integer',
        'lunas_at' => 'datetime',
    ];

    /**
     * Hanya kolom yang berasal dari formulir pendaftaran publik yang boleh
     * di-mass-assign. Kolom sensitif (uuid, status, harga, admin_fee,
     * discount_amount, cashback_amount, cashback_transferred(_at), is_alumni,
     * alumni_user_id, promo_code_id, referral_code_id, snap_token, order_id,
     * midtrans_status, payment_type, payment_synced_at, paid_at, code_usage_counted_at,
     * lms_enrolled_at, total_tagihan, total_dibayar, lunas_at, catatan_admin, dibuat_oleh, alasan_harga_khusus)
     * sengaja TIDAK ada di sini: set secara eksplisit di sisi server dengan forceFill([...])->save() atau atribut + save().
     */
    protected $fillable = [
        'nama', 'email', 'no_hp', 'tempat_lahir', 'tgl_lahir', 'jenis_kelamin',
        'profesi', 'instansi', 'alamat_ktp', 'alamat_domisili', 'pendidikan',
        'nama_sekolah', 'id_program', 'program_schedule_id', 'payment_method',
    ];
    protected $date = ['deleted_at'];

    public static function boot(){
        parent::boot();
        static::creating(function($model){
            $model->uuid=Str::uuid();
        });
    }

    public function program()
    {
        return $this->belongsTo(Program::class, 'id_program')->withTrashed();
    }

    public function schedule()
    {
        return $this->belongsTo(ProgramSchedule::class, 'program_schedule_id')->withTrashed();
    }

    /** Admin yang menginput pesanan ini (hanya terisi untuk pendaftar manual). */
    public function pembuat()
    {
        return $this->belongsTo(User::class, 'dibuat_oleh');
    }

    /** Pesanan manual: dibuat admin dari panel untuk peserta yang membayar langsung (tanpa Midtrans). */
    public function isManual(): bool
    {
        return $this->payment_type === MidtransPaymentService::PAYMENT_TYPE_MANUAL;
    }

    /**
     * Pesanan yang diinput admin dari panel (pendaftar manual), termasuk yang total Rp0 dan bertipe free (aturan gratis
     * menang atas penanda manual): penandanya dibuat_oleh, yang tidak pernah terisi pada pendaftaran publik.
     */
    public function diinputAdmin(): bool
    {
        return $this->dibuat_oleh !== null;
    }

    /** Hanya pesanan manual (payment_type = manual). Sumber "Manual" di filter daftar pendaftar dan agregasi dasbor. */
    public function scopeManual(Builder $query): Builder
    {
        return $query->where('pesan_programs.payment_type', MidtransPaymentService::PAYMENT_TYPE_MANUAL);
    }

    /** Selain pesanan manual: sumber "Online (Midtrans)", termasuk pesanan gratis dan data lama tanpa payment_type. */
    public function scopeOnline(Builder $query): Builder
    {
        return $query->where(function (Builder $w) {
            $w->whereNull('pesan_programs.payment_type')
                ->orWhere('pesan_programs.payment_type', '!=', MidtransPaymentService::PAYMENT_TYPE_MANUAL);
        });
    }

    public function tags()
    {
        return $this->belongsToMany(Tag::class, 'pesan_program_tag', 'pesan_program_id', 'tag_id');
    }

    /**
     * Riwayat pembayaran (termasuk yang di-void; pakai ->berlaku() untuk yang masih berlaku). Tidak ikut hilang
     * ketika pesanan di-soft-delete: tabel pembayaran tidak punya soft delete, dan FK-nya RESTRICT sehingga pesanan
     * yang punya pembayaran tidak bisa dihapus permanen.
     */
    public function pembayaran(): HasMany
    {
        return $this->hasMany(PembayaranPesanan::class, 'pesan_program_id');
    }

    /**
     * Baris outbox integrasi FMS pesanan ini (satu per pembayaran Midtrans yang dilaporkan; pada praktiknya satu).
     * Hanya dibaca halaman admin (lencana, panel); jangan lupa eager-load di daftar: lazy loading dilarang di non-produksi.
     */
    public function fmsOutbox(): HasMany
    {
        return $this->hasMany(FmsOutbox::class, 'pesan_program_id');
    }

    /**
     * Total yang harus dibayar penuh (tanpa biaya admin). Pesanan lama yang belum di-backfill belum punya
     * total_tagihan; angkanya lalu ditentukan dengan aturan yang sama dengan backfill (TagihanResolver), TANPA
     * menyimpannya (membaca tidak boleh menulis).
     */
    public function totalTagihanEfektif(): int
    {
        if ($this->total_tagihan !== null) {
            return (int) $this->total_tagihan;
        }

        return app(TagihanResolver::class)->totalTagihanUntuk($this);
    }

    /**
     * Pesanan yang sudah menerima pembayaran sebagian dan masih punya sisa tagihan (status paid_dp). Satu definisi untuk
     * filter "Ada sisa tagihan" di daftar pendaftar (?ada_sisa=1) dan kartu Piutang DP di dasbor, supaya jumlah di kartu
     * dan isi daftar yang dituju sama. Pesanan dibatalkan tidak termasuk (statusnya bukan paid_dp) dan yang di-soft-delete
     * tidak termasuk (scope bawaan).
     *
     * Pesanan lama yang belum di-backfill (total_tagihan NULL, total_dibayar 0 palsu) dinilai dengan aturan resolver yang
     * sama: tagihan = harga program, sisa ada bila harga program lebih besar dari nominal DP yang tercatat di `harga`.
     */
    public function scopeAdaSisaTagihan(Builder $query): Builder
    {
        return $query
            ->whereIn('pesan_programs.status', ['paid_dp', 'dp'])
            ->where(function (Builder $w) {
                $w->where(function (Builder $m) {
                    $m->whereNotNull('pesan_programs.total_tagihan')
                        ->whereColumn('pesan_programs.total_tagihan', '>', 'pesan_programs.total_dibayar');
                })->orWhere(function (Builder $m) {
                    $m->whereNull('pesan_programs.total_tagihan')
                        ->whereRaw('COALESCE((select programs.harga from programs where programs.id = pesan_programs.id_program), 0) > pesan_programs.harga');
                });
            });
    }

    /** Sisa yang masih harus dibayar: max(0, total_tagihan - total_dibayar). */
    public function sisaTagihan(): int
    {
        return max(0, $this->totalTagihanEfektif() - (int) $this->total_dibayar);
    }

    /**
     * Relasi ke kode referral yang digunakan saat pendaftaran (cashback untuk alumni)
     */
    public function referralCode()
    {
        return $this->belongsTo(ReferralCode::class, 'referral_code_id');
    }

    /**
     * Relasi ke kode promo yang digunakan saat pendaftaran (diskon langsung)
     */
    public function promoCode()
    {
        return $this->belongsTo(PromoCode::class, 'promo_code_id');
    }

    /**
     * Relasi ke kode referral yang dimiliki peserta ini (sebagai alumni)
     */
    public function referralCodeAsOwner()
    {
        return $this->hasOne(ReferralCode::class, 'user_id', 'alumni_user_id');
    }

    /**
     * Delete the PesanProgram record and its associated tags.
     *
     * @return bool|null
     * @throws \Exception
     */
    public function deletePesanProgram()
    {
        try {
            // Menghapus relasi many-to-many dengan tabel 'tags'
            $this->tags()->detach();

            // Menghapus PesanProgram itu sendiri
            return $this->delete();
        } catch (\Exception $e) {
            // Tangani error jika diperlukan
            return false;
        }
    }
}
