<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class PesanProgram extends Model
{
    use HasFactory, SoftDeletes;

    protected $guarded = ['id'];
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
