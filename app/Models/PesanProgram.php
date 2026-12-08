<?php

namespace App\Models;

use App\Models\Concerns\AuditsChanges;
use App\Services\Payment\TagihanResolver;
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
        ];
    }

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
     * lms_enrolled_at, total_tagihan, total_dibayar, lunas_at) sengaja TIDAK ada di sini: set secara eksplisit di
     * sisi server dengan forceFill([...])->save() atau atribut + save().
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
