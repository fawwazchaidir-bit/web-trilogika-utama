<?php

namespace App\Models;

use App\Support\HtmlSanitizer;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Carbon\Carbon;
use Cviebrock\EloquentSluggable\Sluggable;


class Program extends Model
{
    use HasFactory, Sluggable, SoftDeletes;

    protected $fillable = [
        'title',
        'content',
        'content_images',
        'image',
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
        'kurikulum' => 'array',
    ];

    public function schedules()
    {
        return $this->hasMany(ProgramSchedule::class);
    }

    public function schema()
    {
        return $this->belongsTo(Schema::class);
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
        $now = Carbon::now();

        return $this->activeSchedules
            ->filter(fn ($schedule) => $schedule->end_time && $now->lte($schedule->end_time))
            ->sortBy('start_time')
            ->first();
    }

    /**
     * Apakah pendaftaran untuk jadwal ini masih dibuka (program aktif dan jadwal belum berakhir).
     */
    public function isScheduleOpenForRegistration(ProgramSchedule $schedule): bool
    {
        return $this->status === 'active' && $schedule->end_time && Carbon::now()->lte($schedule->end_time);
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
     * Kolom di-cast 'array', tetapi form admin mengirim string JSON sehingga
     * data baru tersimpan ter-encode dua kali (cast mengembalikan string),
     * sedangkan data lama bisa berupa JSON biasa (cast mengembalikan array).
     * Keduanya, juga null/rusak, dinormalkan di sini.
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

        return $this->schedules->sortBy('start_time')->first();
    }
}
