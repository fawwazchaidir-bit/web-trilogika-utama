<?php

namespace App\Http\Requests;

use App\Support\PesanFormAdmin;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;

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
     * Program gratis (harga 0): harga_dp otomatis 0, walau form mengirim nilai bawaan (500000).
     * Tanpa ini aturan harga_dp <= harga memblokir simpan program gratis, dan harga_dp yang tersimpan
     * bisa menagih DP pada program gratis.
     */
    protected function prepareForValidation(): void
    {
        $harga = $this->input('harga');

        if (is_numeric($harga) && (float) $harga == 0.0) {
            $this->merge(['harga_dp' => 0]);
        }
    }

    /**
     * Pesan Indonesia untuk sampul yang bermasalah (terlalu besar, format salah) dan link kembar.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return PesanFormAdmin::gambar() + [
            'link.unique' => 'Link sudah dipakai program lain (termasuk program yang sudah dihapus). Pakai link yang berbeda.',
        ];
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
            'harga' => [
                'required', 'numeric', 'min:0', 'max:999999999999.99',
                // Kolom decimal(14,2): harga positif yang dibulatkan jadi 0.00 (mis. 0.001) akan tersimpan
                // sebagai Rp0 = gratis. Gratis harus eksplisit (isi 0), sama seperti webhook LMS.
                function (string $attribute, mixed $value, \Closure $fail) {
                    if (is_numeric($value) && (float) $value > 0 && round((float) $value, 2) <= 0) {
                        $fail('Harga minimal Rp 0,01. Isi 0 bila program gratis.');
                    }
                },
            ],
            'content' => 'required',
            'content_images' => 'nullable|array',
            'content_images.*' => 'nullable|string',
            'image' => $imageRule,
            'rundown' => 'nullable|image|mimes:jpeg,png,jpg,gif|max:2048',
            // Kolom programs.link unique dan barisnya ikut yang sudah dihapus (soft delete): tanpa aturan ini
            // link kembar lolos validasi lalu simpan gagal 500. Program yang sedang diubah dikecualikan.
            'link' => ['nullable', 'string', 'max:255', Rule::unique('programs', 'link')->ignore($this->route()?->parameter('program'))],
            'status' => 'required',
            'tipe_pelaksanaan' => 'nullable|in:online,offline,hybrid',
            'harga_dp' => 'required|numeric|min:0|lte:harga',
            'category_id' => 'nullable|exists:categories,id',
            'schema_id' => 'nullable|exists:schemas,id',
            // Kurikulum: JSON daftar bagian [{title, materi: [{name, jp}]}] dari builder di form admin.
            'curriculum' => ['nullable', 'json', $this->kurikulumStruktur(...)],
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            // Batas tampilan hasil pencarian Google: judul 60, deskripsi 160 karakter.
            'meta_title' => 'nullable|string|max:60',
            'meta_description' => 'nullable|string|max:160',
            'meta_keywords' => 'nullable|string|max:255',
            'image_alt' => 'nullable|string|max:255',
            'meta_pixel_id' => 'bail|nullable|string|digits_between:5,20',
        ];
    }

    private const KURIKULUM_MAKS_BAGIAN = 50;

    private const KURIKULUM_MAKS_MATERI = 100;

    /**
     * Struktur kurikulum: daftar bagian, tiap bagian punya "title" (teks <= 255, boleh kosong: halaman publik memakai "Section N") dan "materi"
     * (daftar [{name <= 255, jp angka <= 10 karakter}]). Batas jumlah mencegah payload raksasa.
     */
    private function kurikulumStruktur(string $attribute, mixed $value, \Closure $fail): void
    {
        if (! is_string($value) || $value === '') {
            return;
        }

        $data = json_decode($value, true);
        $pesan = 'Format kurikulum tidak valid.';

        if (! is_array($data) || ! array_is_list($data) || count($data) > self::KURIKULUM_MAKS_BAGIAN) {
            $fail($pesan);

            return;
        }

        foreach ($data as $bagian) {
            if (! is_array($bagian) || ! is_string($bagian['title'] ?? '') || mb_strlen($bagian['title'] ?? '') > 255) {
                $fail($pesan);

                return;
            }

            $materi = $bagian['materi'] ?? [];
            if (! is_array($materi) || ! array_is_list($materi) || count($materi) > self::KURIKULUM_MAKS_MATERI) {
                $fail($pesan);

                return;
            }

            foreach ($materi as $item) {
                $jp = $item['jp'] ?? '';
                if (! is_array($item)
                    || ! $this->teksValid($item['name'] ?? null, 255)
                    || ! (is_int($jp) || is_string($jp))
                    || ! preg_match('/^\d{0,10}$/', (string) $jp)) {
                    $fail($pesan);

                    return;
                }
            }
        }
    }

    private function teksValid(mixed $nilai, int $maks): bool
    {
        return is_string($nilai) && trim($nilai) !== '' && mb_strlen($nilai) <= $maks;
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
            'image_alt' => $data['image_alt'] ?? null,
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
