<?php

namespace App\Http\Requests;

/**
 * Validasi form ubah program (PUT admin.program.update). Sampul opsional. Jadwal tidak
 * diubah lewat form ini (modul jadwal terpisah), jadi tidak ada rule schedule_*.
 */
class UpdateProgramRequest extends ProgramRequest
{
    /**
     * Kolom => nama field request untuk kurikulum dan meta SEO. Form admin kini mengirim semuanya;
     * bila suatu field tidak dikirim (klien lain), nilai di database dipertahankan agar tidak
     * tertimpa null. Bila field dikirim (termasuk kosong), nilainya diterapkan seperti biasa.
     */
    private const COLUMNS_PRESERVED_WHEN_ABSENT = [
        'kurikulum' => 'curriculum',
        'meta_title' => 'meta_title',
        'meta_description' => 'meta_description',
        'meta_keywords' => 'meta_keywords',
        'image_alt' => 'image_alt',
    ];

    /**
     * @return array<string, mixed>
     */
    public function programAttributes(?string $defaultTipe): array
    {
        $attributes = parent::programAttributes($defaultTipe);

        foreach (self::COLUMNS_PRESERVED_WHEN_ABSENT as $column => $field) {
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
            'lms_course_id' => 'nullable|integer',
        ];
    }
}
