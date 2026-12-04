<?php

namespace App\Http\Requests;

/**
 * Validasi form ubah program (PUT admin.program.update). Sampul opsional; kolom
 * schedule_* ikut divalidasi tetapi tidak dipakai (jadwal diubah lewat modul jadwal).
 */
class UpdateProgramRequest extends ProgramRequest
{
    /**
     * Kolom yang TIDAK punya input di form admin (edit_program.blade.php) => nama field request.
     * Bila field-nya tidak dikirim, nilai di database dipertahankan; tanpa ini setiap
     * edit program lewat admin menimpa kurikulum dan meta SEO dengan null.
     * Bila field dikirim (termasuk kosong), nilainya diterapkan seperti biasa.
     */
    private const COLUMNS_WITHOUT_FORM_INPUT = [
        'kurikulum' => 'curriculum',
        'meta_title' => 'meta_title',
        'meta_description' => 'meta_description',
        'meta_keywords' => 'meta_keywords',
    ];

    /**
     * @return array<string, mixed>
     */
    public function programAttributes(?string $defaultTipe): array
    {
        $attributes = parent::programAttributes($defaultTipe);

        foreach (self::COLUMNS_WITHOUT_FORM_INPUT as $column => $field) {
            if (! $this->has($field)) {
                unset($attributes[$column]);
            }
        }

        return $attributes;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return $this->sharedRules('nullable|image|mimes:jpeg,png,jpg,gif|max:2048') + [
            'schedule_start_time.*' => 'datetime|nullable',
            'schedule_end_time.*' => 'datetime|nullable',
            'schedule_quota.*' => 'integer|min:1|nullable',
            'schedule_status.*' => 'in:draft,open,closed,done|nullable',
            'lms_course_id' => 'nullable|integer',
        ];
    }
}
