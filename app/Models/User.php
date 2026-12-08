<?php

namespace App\Models;

use App\Models\Concerns\AuditsChanges;
// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable, HasRoles, AuditsChanges;

    /**
     * Pembuatan user TIDAK dicatat oleh model. Pendaftaran publik (/register) dan login Google membuat user tanpa
     * login, jadi pencatatan 'created' di sini bisa dipicu siapa pun; barisnya sendiri (users.created_at) sudah
     * menjadi catatan pendaftaran. User yang dibuat admin dicatat lewat aksi eksplisit (user_dibuat).
     * Perubahan dan penghapusan tetap dicatat (User tidak memakai SoftDeletes, jadi tidak ada event 'restored').
     */
    protected static $recordEvents = ['updated', 'deleted'];

    /** Atribut yang dicatat ke log aktivitas (lihat AuditsChanges). */
    protected function auditAttributes(): array
    {
        return ['name', 'email'];
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'email_verified_at',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
        'password' => 'hashed',
    ];
    

    public function socialAccounts(){
        return $this->hasMany(SocialAccount::class);
    }

    public function userData(){
        return $this->hasOne(UserData::class);
    }

    public function buktiPersyaatan(){
        return $this->hasOne(BuktiPersyaratan::class);
    }
    public function schemas(){
        return $this->belongsToMany(Schema::class,'data_sertifikasi');
    }
    public function dataPekerjaan(){
        return $this->hasOne(DataPekerjaan::class);
    }

    /**
     * Relasi ke kode referral yang dimiliki user (Alumni)
     */
    public function referralCodes()
    {
        return $this->hasMany(ReferralCode::class, 'user_id');
    }
}
