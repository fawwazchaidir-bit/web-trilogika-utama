<?php

namespace App\Models;

use App\Support\HtmlSanitizer;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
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

    // Fallback attributes to keep legacy views working after schedule fields moved
    public function getStartDateAttribute($value)
    {
        return $value ?? optional($this->schedules->first())->start_time;
    }

    public function getEndDateAttribute($value)
    {
        return $value ?? optional($this->schedules->first())->end_time;
    }
}
