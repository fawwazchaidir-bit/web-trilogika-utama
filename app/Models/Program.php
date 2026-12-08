<?php

namespace App\Models;

use App\Models\Concerns\AuditsChanges;
use App\Casts\KurikulumJson;
use App\Models\Concerns\TracksSlugHistory;
use App\Support\HtmlSanitizer;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Cviebrock\EloquentSluggable\Sluggable;


class Program extends Model
{
    use HasFactory, Sluggable, SoftDeletes, TracksSlugHistory, AuditsChanges;

    /** Atribut yang dicatat ke log aktivitas (lihat AuditsChanges). */
    protected function auditAttributes(): array
    {
        return ['title', 'slug', 'harga', 'harga_dp', 'status', 'category_id'];
    }

    protected $fillable = [
        'title',
        'content',
        'content_images',
        'image',
        'image_alt',
        'slug',
        'status',
        'tipe_pelaksanaan',
        'harga',
        'harga_dp',
        'harga_diskon',
        'link',
        'rundown',
        'category_id',
        'kurikulum',
        'setifikasi',
        'meta_title',
        'meta_description',
        'meta_keywords',
        'meta_pixel_id',
        'start_date',
        'end_date',
        'schema_id',
        'lms_course_id',
    ];

    protected $casts = [
        'content_images' => 'array',
        'kurikulum' => KurikulumJson::class,
    ];

    protected static function booted(): void
    {
        // T2: link adalah kunci URL pendaftaran (/daftar/{link}); program tanpa link membuat halaman publik error 500.
        // Sluggable mengisi slug pada event saving yang terdaftar lebih dulu (saat boot trait), jadi slug sudah ada di sini.
        // Berlaku untuk semua jalur simpan lewat model: form admin, webhook LMS, seeder, command.
        static::saving(function (Program $program) {
            if (blank($program->link) && filled($program->slug)) {
                $program->link = $program->linkUnikDariSlug();
            }
        });
    }

    /**
     * Link dari slug. Kolom link unik (termasuk program terhapus), jadi bila slug ini sudah dipakai
     * sebagai link program lain ditambah akhiran -2, -3, dst. (pola yang sama dengan webhook LMS).
     */
    private function linkUnikDariSlug(): string
    {
        $dasar = mb_substr((string) $this->slug, 0, 240);
        $calon = $dasar;
        $urut = 2;

        while (static::withTrashed()
            ->where('link', $calon)
            ->when($this->exists, fn ($q) => $q->whereKeyNot($this->getKey()))
            ->exists()) {
            $calon = $dasar.'-'.$urut++;
        }

        return $calon;
    }

    public function schedules()
    {
        return $this->hasMany(ProgramSchedule::class);
    }

    public function schema()
    {
        return $this->belongsTo(Schema::class);
    }

    /**
     * Kategori program (kolom category_id). Category tidak memakai SoftDeletes;
     * kategori yang terhapus membuat relasi bernilai null.
     */
    public function category()
    {
        return $this->belongsTo(Category::class);
    }

    /**
     * Relationship: Program has many Peserta
     */
    public function pesertas()
    {
        return $this->hasMany(Peserta::class);
    }

    public function activeSchedules()
    {
        return $this->schedules()->where('status', 'open');
    }

    /**
     * Sanitasi HTML editor saat simpan (W1: stored XSS). Berlaku untuk create/update/fill.
     * Halaman publik merender kolom ini dengan {!! !!}, jadi isinya harus sudah bersih.
     */
    protected function content(): Attribute
    {
        return Attribute::make(
            set: fn ($value) => HtmlSanitizer::clean($value, HtmlSanitizer::PROFILE_EDITOR),
        );
    }

    public function sluggable(): array
    {
        return [
            'slug' => [
                'source' => 'title',
                // Kolom slug unique mencakup baris yang sudah dihapus lunak: tanpa ini judul yang sama dengan
                // program terhapus menghasilkan slug kembar dan simpan gagal 500 (S11).
                'includeTrashed' => true,
            ],
        ];
    }

    /**
     * Jadwal aktif (status open) terdekat yang belum berakhir, urut start_time.
     * Memakai relasi activeSchedules: muat dengan with('activeSchedules') bila
     * dipanggil untuk banyak program.
     */
    public function getNearestScheduleAttribute(): ?ProgramSchedule
    {
        return $this->activeSchedules
            ->filter(fn (ProgramSchedule $schedule) => $schedule->isOpenForRegistration())
            ->sortBy('start_time')
            ->first();
    }

    /**
     * Harga belum bisa dipakai: NULL (belum ditetapkan, mis. kursus LMS tanpa harga) atau NEGATIF
     * (salah ketik/data lama). Keduanya BUKAN gratis; pendaftaran ditolak di server (CreateRegistration).
     */
    public function hasUnsetPrice(): bool
    {
        return $this->harga === null || (float) $this->harga < 0;
    }

    /** Program gratis: harga 0 yang eksplisit (NULL dan negatif tidak termasuk). */
    public function isFree(): bool
    {
        return ! $this->hasUnsetPrice() && (float) $this->harga == 0.0;
    }

    /**
     * Harga siap tampil. Belum ditetapkan (NULL atau negatif) tampil "Belum ditetapkan", bukan "Rp 0"
     * atau "Rp -100.000"; hanya harga 0 eksplisit yang tampil "Gratis".
     */
    public function getHargaLabelAttribute(): string
    {
        if ($this->hasUnsetPrice()) {
            return 'Belum ditetapkan';
        }

        if ($this->isFree()) {
            return 'Gratis';
        }

        return 'Rp '.number_format((float) $this->harga, 0, ',', '.');
    }

    /** Harga untuk disisipkan ke JavaScript (selalu angka valid >= 0; belum ditetapkan jadi 0 karena form pendaftaran ditutup). */
    public function getHargaJsAttribute(): int|float|string
    {
        return $this->hasUnsetPrice() ? 0 : $this->harga;
    }

    /**
     * Apakah pendaftaran untuk jadwal ini masih dibuka: program aktif DAN jadwal terbuka
     * (ProgramSchedule::isOpenForRegistration: status open, end_time NULL atau belum lewat).
     * Dipakai server (CreateRegistration) dan halaman publik agar aturannya satu.
     */
    public function isScheduleOpenForRegistration(ProgramSchedule $schedule): bool
    {
        return $this->status === 'active' && $schedule->isOpenForRegistration();
    }

    /**
     * Jadwal yang boleh ditawarkan pada form pendaftaran, urut start_time.
     *
     * @return \Illuminate\Support\Collection<int, ProgramSchedule>
     */
    public function registrationSchedules(): \Illuminate\Support\Collection
    {
        return $this->schedules()
            ->where('status', 'open')
            ->orderBy('start_time')
            ->get()
            ->filter(fn (ProgramSchedule $schedule) => $this->isScheduleOpenForRegistration($schedule))
            ->values();
    }

    /**
     * Ikon dan label tipe pelaksanaan; nilai kosong/tak dikenal dianggap online.
     *
     * @return array{icon: string, label: string}
     */
    public function getTipePelaksanaanInfoAttribute(): array
    {
        $labels = [
            'online' => ['icon' => 'bi-camera-video', 'label' => 'Full Online'],
            'offline' => ['icon' => 'bi-building', 'label' => 'Full Offline'],
            'hybrid' => ['icon' => 'bi-arrows-angle-expand', 'label' => 'Hybrid (Online & Offline)'],
        ];

        return $labels[$this->tipe_pelaksanaan ?? 'online'] ?? $labels['online'];
    }

    /**
     * Kurikulum sebagai array section, apa pun format simpannya.
     *
     * Cast KurikulumJson sudah menangani data ter-encode ganda (data produksi
     * lama) maupun data baru; accessor ini tinggal menormalkan hasilnya
     * (null, teks, atau skalar menjadi array kosong).
     *
     * @return array<int, mixed>
     */
    public function getKurikulumSectionsAttribute(): array
    {
        $value = $this->kurikulum;

        if (is_string($value)) {
            $value = json_decode($value, true);
        }

        return is_array($value) ? $value : [];
    }

    // Fallback attributes to keep legacy views working after schedule fields moved.
    //
    // Accessor ini TIDAK memicu query sendiri (dulu `$this->schedules->first()` memuat
    // semua jadwal tiap diakses = N+1 di halaman daftar). Pemanggil wajib
    // eager load `schedules` (mis. `->with('schedules')`); tanpa itu dan tanpa kolom
    // start_date/end_date, hasilnya null.
    //
    // Fallback memakai jadwal PALING AWAL (urut start_time), dan end_date diambil dari
    // jadwal yang sama dengan start_date, bukan max(end_time).
    public function getStartDateAttribute($value)
    {
        return $value ?? $this->earliestLoadedSchedule()?->start_time;
    }

    public function getEndDateAttribute($value)
    {
        return $value ?? $this->earliestLoadedSchedule()?->end_time;
    }

    private function earliestLoadedSchedule(): ?ProgramSchedule
    {
        if (! $this->relationLoaded('schedules')) {
            return null;
        }

        // Jadwal tanpa start_time diabaikan: sortBy menaruh null paling awal, sehingga tanggal mulai
        // dan selesai program ikut kosong walau ada jadwal yang valid.
        return $this->schedules->whereNotNull('start_time')->sortBy('start_time')->first();
    }
}
