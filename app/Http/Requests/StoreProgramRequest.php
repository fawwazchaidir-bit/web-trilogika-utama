<?php

namespace App\Http\Requests;

/**
 * Validasi form tambah program (POST admin.program.store). Sampul wajib.
 */
class StoreProgramRequest extends ProgramRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return $this->sharedRules('required|image|mimes:jpeg,png,jpg,gif|max:2048') + [
            'lms_course_id' => 'nullable|integer',
        ];
    }
}
