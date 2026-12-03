<?php

namespace App\Http\Requests;

/**
 * Validasi form ubah program (PUT admin.program.update). Sampul opsional; kolom
 * schedule_* ikut divalidasi tetapi tidak dipakai (jadwal diubah lewat modul jadwal).
 */
class UpdateProgramRequest extends ProgramRequest
{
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
