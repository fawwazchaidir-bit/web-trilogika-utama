<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

/**
 * Dasar form program admin (tambah dan ubah): aturan yang sama di kedua form dan
 * pemetaan hasil validasi ke kolom tabel programs. Otorisasi cukup lewat middleware
 * route (auth + role admin|super-admin).
 */
abstract class ProgramRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Aturan bersama; hanya gambar sampul yang berbeda (wajib saat tambah, opsional saat ubah).
     *
     * @return array<string, mixed>
     */
    protected function sharedRules(string $imageRule): array
    {
        return [
            'title' => 'required',
            // min:0 dan max (muat decimal(14,2)): harga negatif dianggap gratis oleh pendaftaran, jadi ditolak.
            'harga' => 'required|numeric|min:0|max:999999999999.99',
            'content' => 'required',
            'content_images' => 'nullable|array',
            'content_images.*' => 'nullable|string',
            'image' => $imageRule,
            'rundown' => 'nullable|image|mimes:jpeg,png,jpg,gif|max:2048',
            'link' => 'nullable|string|max:255',
            'status' => 'required',
            'tipe_pelaksanaan' => 'nullable|in:online,offline,hybrid',
            'harga_dp' => 'required|numeric|min:0|lte:harga',
            'category_id' => 'nullable|exists:categories,id',
            'schema_id' => 'nullable|exists:schemas,id',
            'curriculum' => 'nullable|json',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'meta_title' => 'nullable|string|max:255',
            'meta_description' => 'nullable|string',
            'meta_keywords' => 'nullable|string',
            'meta_pixel_id' => 'nullable|string|max:50',
        ];
    }

    /**
     * Kolom programs dari hasil validasi, tanpa sampul/rundown (diurus ProgramImageStorage).
     * Field opsional yang tidak dikirim menjadi null (atau [] untuk gambar isi); form kurikulum
     * dikirim sebagai "curriculum" tetapi disimpan di kolom "kurikulum".
     *
     * @param  string|null  $defaultTipe  nilai tipe_pelaksanaan bila tidak dikirim
     * @return array<string, mixed>
     */
    public function programAttributes(?string $defaultTipe): array
    {
        $data = $this->validated();

        return [
            'title' => $data['title'],
            'harga' => $data['harga'],
            'content' => $data['content'],
            'content_images' => $data['content_images'] ?? [],
            'link' => $data['link'] ?? null,
            'status' => $data['status'],
            'tipe_pelaksanaan' => $data['tipe_pelaksanaan'] ?? $defaultTipe,
            'harga_dp' => $data['harga_dp'],
            'category_id' => $data['category_id'] ?? null,
            'schema_id' => $data['schema_id'] ?? null,
            'kurikulum' => $data['curriculum'] ?? null,
            'start_date' => $data['start_date'] ?? null,
            'end_date' => $data['end_date'] ?? null,
            'meta_title' => $data['meta_title'] ?? null,
            'meta_description' => $data['meta_description'] ?? null,
            'meta_keywords' => $data['meta_keywords'] ?? null,
            'meta_pixel_id' => $data['meta_pixel_id'] ?? null,
            'lms_course_id' => $data['lms_course_id'] ?? null,
        ];
    }

    /** Program terhubung ke kursus LMS (0 atau kosong berarti tidak terhubung). */
    public function hasLmsCourse(): bool
    {
        return ! empty($this->validated()['lms_course_id']);
    }

    public function uploadedImage(): ?UploadedFile
    {
        return $this->hasFile('image') ? $this->file('image') : null;
    }

    public function uploadedRundown(): ?UploadedFile
    {
        return $this->hasFile('rundown') ? $this->file('rundown') : null;
    }
}
