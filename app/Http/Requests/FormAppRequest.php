<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Validasi form APL-01 (data pribadi + data pekerjaan).
 * Data selalu milik user yang sedang login; tidak ada ID dari URL/input.
 */
class FormAppRequest extends FormRequest
{
    public const PRIBADI = [
        'nama', 'alamat', 'telepon', 'nik', 'provinsi', 'kabupaten', 'kecamatan',
        'kalurahan', 'kode_pos', 'pendidikan', 'nama_sekolah', 'jenis_kelamin',
        'tempat_lahir', 'tanggal_lahir', 'warga_negara',
    ];

    public const PEKERJAAN = [
        'jabatan', 'nama_institusi', 'alamat_kantor', 'tlp_kantor',
        'kode_pos_kantor', 'fax_kantor', 'email_kantor',
    ];

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return array_merge(
            array_fill_keys(self::PRIBADI, 'required'),
            array_fill_keys(self::PEKERJAAN, 'nullable|string'),
        );
    }

    public function pribadi(): array
    {
        return $this->safe()->only(self::PRIBADI);
    }

    public function pekerjaan(): array
    {
        return $this->safe()->only(self::PEKERJAAN);
    }
}
