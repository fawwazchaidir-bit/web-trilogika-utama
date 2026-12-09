<?php

namespace App\Models;

use App\Exceptions\JejakAktivitasTidakTerbacaException;
use App\Models\Concerns\AuditsChanges;
use App\Support\AdminInvitations;
use App\Support\AuditLog;
// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Guard;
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
        'password_set_at' => 'datetime',
        'suspended_at' => 'datetime',
    ];

    /**
     * Pencabutan link atur-password dipasang di sini (bukan di tiap controller) supaya berlaku untuk SEMUA jalur
     * yang menyentuh akun: link undangan, Lupa Password, halaman profil, link reset dari super-admin, tinker,
     * command, dan kode yang kelak ditambahkan. Update lewat query builder / SQL mentah tidak memicu event model;
     * untuk kasus itu NewPasswordController tetap menolak undangan pada akun yang password_set_at-nya terisi.
     */
    protected static function booted(): void
    {
        // Sebelum UPDATE: password pada akun yang sudah ada berubah menjadi nilai nyata berarti password
        // ditetapkan. Ditandai di UPDATE yang sama (tanpa save kedua). Tidak berlaku saat create (password acak
        // akun undangan tidak boleh dianggap aktivasi), dan tidak untuk password dikosongkan (cabang Google).
        static::saving(function (self $user) {
            if ($user->exists && $user->isDirty('password') && $user->password !== null && $user->password_set_at === null) {
                $user->password_set_at = now();
            }
        });

        // Setelah UPDATE berhasil: link yang beredar tidak boleh bertahan bila password berganti, email berganti
        // (token terikat ke alamat email), atau akun baru saja di-suspend.
        static::updated(function (self $user) {
            $suspendBaru = $user->wasChanged('suspended_at') && $user->isSuspended();

            if ($user->wasChanged('password') || $user->wasChanged('email') || $suspendBaru) {
                AdminInvitations::revokeAll((string) $user->getOriginal('email'), (string) $user->email);
            }
        });

        static::deleted(function (self $user) {
            AdminInvitations::revokeAll((string) $user->email);
        });
    }

    /** Role yang dianggap staf (diundang lewat email, bukan mendaftar sendiri). */
    public const STAFF_ROLES = ['admin', 'super-admin'];

    /**
     * suspended_at / suspended_by / password_set_at sengaja TIDAK masuk $fillable:
     * hanya diubah lewat forceFill dari alur suspend/undangan, bukan dari request.
     */
    public function suspendedBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'suspended_by');
    }

    public function isSuspended(): bool
    {
        return $this->suspended_at !== null;
    }

    /** Staf yang diundang tetapi belum pernah memasang password sendiri. */
    public function isAwaitingActivation(): bool
    {
        return $this->password_set_at === null && $this->hasAnyRole(self::STAFF_ROLES);
    }

    /** Jumlah super-admin yang masih aktif (tidak ter-suspend), opsional tanpa satu akun. */
    public static function activeSuperAdminCount(?int $exceptId = null): int
    {
        return static::role('super-admin')
            ->whereNull('users.suspended_at')
            ->when($exceptId !== null, fn ($q) => $q->where('users.id', '!=', $exceptId))
            ->count();
    }

    /**
     * Locking read atas super-admin aktif: SATU pernyataan (join users, model_has_roles, roles; tanpa subquery) yang
     * harus menjadi pernyataan PERTAMA di dalam transaksi pengaman.
     *
     * Mengapa begini. MySQL/MariaDB memakai REPEATABLE READ: snapshot dibentuk oleh SELECT biasa pertama dalam
     * transaksi, bukan saat BEGIN, dan SELECT biasa sesudahnya memakai snapshot itu. Scope role() milik Spatie memulai
     * dengan SELECT biasa atas tabel roles, dan whereHas-nya menjadi subquery exists yang dibaca tanpa kunci. Akibatnya
     * snapshot sudah terbentuk SEBELUM FOR UPDATE sempat menunggu, dan sesudah menunggu pembacaan lanjutan (refresh,
     * COUNT) melihat data lama: dua super-admin yang saling menghapus/suspend sama-sama lolos dan yang tersisa nol.
     * Dengan join, setiap tabel dibaca terkunci, jadi snapshot baru terbentuk SESUDAH kunci didapat. Pembacaan
     * terkunci selalu membaca data terbaru yang sudah di-commit.
     */
    public static function kuerySuperAdminAktifTerkunci(): QueryBuilder
    {
        $contoh = new static;
        $pivot = config('permission.table_names.model_has_roles');
        $roles = config('permission.table_names.roles');
        $kunciModel = config('permission.column_names.model_morph_key', 'model_id');
        $kunciRole = config('permission.column_names.role_pivot_key') ?: 'role_id';

        return DB::table($contoh->getTable())
            ->join($pivot, function ($join) use ($pivot, $kunciModel, $contoh) {
                $join->on("{$pivot}.{$kunciModel}", '=', $contoh->getQualifiedKeyName())
                    ->where("{$pivot}.model_type", '=', $contoh->getMorphClass());
            })
            ->join($roles, "{$roles}.id", '=', "{$pivot}.{$kunciRole}")
            ->where("{$roles}.name", 'super-admin')
            ->where("{$roles}.guard_name", Guard::getDefaultName($contoh))
            ->whereNull($contoh->qualifyColumn('suspended_at'))
            ->orderBy($contoh->getQualifiedKeyName())
            ->lockForUpdate();
    }

    /**
     * Kunci semua baris super-admin aktif dan kembalikan id-nya (berurutan) dari pembacaan terkunci itu sendiri.
     * Keputusan "terakhir atau bukan" harus diambil dari daftar ini, bukan dari COUNT/refresh biasa sesudahnya.
     * Hanya bermakna di dalam DB::transaction, sebagai pernyataan pertamanya (lihat kuerySuperAdminAktifTerkunci).
     *
     * @return array<int, int>
     */
    public static function kunciSuperAdminAktif(): array
    {
        return static::kuerySuperAdminAktifTerkunci()
            ->pluck((new static)->getQualifiedKeyName())
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /** True bila akun ini satu-satunya super-admin aktif (aksi yang menghilangkannya harus ditolak). */
    public function isLastActiveSuperAdmin(): bool
    {
        return $this->hasRole('super-admin')
            && ! $this->isSuspended()
            && static::activeSuperAdminCount($this->id) === 0;
    }

    /**
     * Akun yang sudah dipakai sebagai pembuat/pemilik data tidak boleh dihapus permanen: FK created_by memang
     * SET NULL (promo, referral, dan surat tidak ikut terhapus), tetapi riwayatnya jadi yatim tanpa pembuat.
     * Aktivitas non-auth di log aktivitas juga dihitung (jejak audit yang tidak boleh yatim). Kaitan tanpa FK
     * (order lewat email, sertifikat lewat peserta) dicek terpisah oleh DataTerkaitAkun::ada().
     * Untuk akun seperti ini gunakan Suspend.
     */
    public function hasTransactionalData(): bool
    {
        $id = $this->getKey();

        $tabel = [
            ['referral_codes', 'created_by'],
            ['referral_codes', 'user_id'],
            ['promo_codes', 'created_by'],
            ['surats', 'created_by'],
            ['pesan_programs', 'alumni_user_id'],
            // Pembayaran yang dicatat/dibatalkan akun ini: FK SET NULL, tetapi riwayat uangnya tidak boleh kehilangan pelakunya.
            ['pembayaran_pesanan', 'dicatat_oleh'],
            ['pembayaran_pesanan', 'dibatalkan_oleh'],
            ['data_sertifikasis', 'user_id'],
        ];

        foreach ($tabel as [$nama, $kolom]) {
            if (DB::table($nama)->where($kolom, $id)->exists()) {
                return true;
            }
        }

        // Beda dengan MENULIS log (gagal = dilaporkan, aksi jalan terus), membaca log di sini adalah pengaman aksi yang
        // tidak bisa dibatalkan: log yang tidak terbaca berarti jejak audit akun tidak bisa dipastikan kosong, jadi
        // hapus ditolak (fail-closed) dan kegagalannya tetap dilaporkan. Guard berbasis FK di atas tidak bergantung
        // pada log, sehingga akun yang jelas punya data tetap dijawab 409 walau log rusak.
        $adaJejak = AuditLog::tahanGagal(fn () => DB::table(config('activitylog.table_name', 'activity_log'))
            ->where('causer_type', $this->getMorphClass())
            ->where('causer_id', $id)
            ->where(function ($q) {
                $q->whereNull('log_name')->orWhere('log_name', '!=', 'auth');
            })
            ->exists(), 'cek jejak aktivitas akun sebelum hapus');

        if ($adaJejak === null) {
            throw new JejakAktivitasTidakTerbacaException;
        }

        return $adaJejak;
    }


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
