<?php

namespace App\Http\Requests;

use App\Actions\Checkout\CodeSelection;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Validasi form pendaftaran program (POST pesan.program.store).
 *
 * Harga, biaya admin, status, dan kode promo/referral TIDAK divalidasi di sini
 * karena tidak dipercaya dari browser; semuanya dihitung ulang di server
 * (PricingService + CreateRegistration).
 */
class StoreRegistrationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // Kolom di database varchar(255): isian lebih panjang harus ditolak di sini, bukan
            // dibiarkan memicu error MySQL "Data too long" (500) yang menghilangkan pendaftaran.
            'nama' => 'required|string|max:255',
            'email' => 'required|email:rfc,dns|max:255',
            'no_hp' => 'required|string|max:255',
            'tempat_lahir' => 'required|string|max:255',
            // Tahun salah ketik (mis. 20255) atau tanggal tak masuk akal ditolak. date_format wajib:
            // rule `date` memakai strtotime(), yang membaca "20255-01-01" sebagai 20:25 tahun 2005 (lolos).
            'tgl_lahir' => 'required|date_format:Y-m-d|before:today|after:1940-01-01',
            'jenis_kelamin' => 'required|string|max:255',
            'profesi' => 'required|string|max:255',
            'instansi' => 'required|string|max:255',
            'alamat_ktp' => 'required|string|max:255',
            'alamat_domisili' => 'required|string|max:255',
            'pendidikan' => 'required|string|max:255',
            'nama_sekolah' => 'required|string|max:255',
            'id_program' => 'required|exists:programs,id',
            'program_schedule_id' => 'required|exists:program_schedules,id',
            'harga' => 'required|in:DP,FULL',
            'payment_method' => 'required|in:bank_transfer,qris',
        ];
    }

    /**
     * Pesan Bahasa Indonesia hanya untuk aturan yang ditambahkan di S8 (string, max, date_format,
     * before, after); pesan aturan lama (required, email, exists, in) sengaja tidak diubah.
     * Pesan ini tampil di formulir lewat JSON 422 (SweetAlert) maupun daftar error halaman.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        $pesan = [
            'tgl_lahir.date_format' => 'Tanggal Lahir tidak valid. Pilih tanggal dari kalender atau tulis dengan format tahun-bulan-tanggal (contoh: 1995-01-31).',
            'tgl_lahir.before' => 'Tanggal Lahir harus sebelum hari ini.',
            'tgl_lahir.after' => 'Tanggal Lahir harus setelah 1 Januari 1940.',
        ];

        foreach (['nama', 'email', 'no_hp', 'tempat_lahir', 'jenis_kelamin', 'profesi', 'instansi', 'alamat_ktp', 'alamat_domisili', 'pendidikan', 'nama_sekolah'] as $field) {
            $pesan["{$field}.max"] = ':attribute maksimal :max karakter.';
        }

        foreach (['nama', 'no_hp', 'tempat_lahir', 'jenis_kelamin', 'profesi', 'instansi', 'alamat_ktp', 'alamat_domisili', 'pendidikan', 'nama_sekolah'] as $field) {
            $pesan["{$field}.string"] = ':attribute harus berupa teks.';
        }

        return $pesan;
    }

    /**
     * Nama field sesuai label di formulir, supaya pesan error tidak menampilkan nama kolom mentah.
     *
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'nama' => 'Nama Lengkap',
            'email' => 'Email',
            'no_hp' => 'Nomor Telepon',
            'tempat_lahir' => 'Tempat Lahir',
            'tgl_lahir' => 'Tanggal Lahir',
            'jenis_kelamin' => 'Jenis Kelamin',
            'profesi' => 'Profesi / Jabatan',
            'instansi' => 'Perusahaan / Organisasi',
            'alamat_ktp' => 'Alamat KTP',
            'alamat_domisili' => 'Alamat Domisili',
            'pendidikan' => 'Pendidikan Terakhir',
            'nama_sekolah' => 'Sekolah / Universitas',
        ];
    }

    /**
     * Kode promo/referral yang dikirim peserta (null bila tidak ada).
     * ID dan teks kode harus cocok; dicek saat pesanan dibuat.
     */
    public function codeSelection(): ?CodeSelection
    {
        $isPromo = $this->filled('promo_code_id');

        if (! $isPromo && ! $this->filled('referral_code_id')) {
            return null;
        }

        return new CodeSelection(
            isPromo: $isPromo,
            id: $this->input($isPromo ? 'promo_code_id' : 'referral_code_id'),
            text: strtoupper(trim((string) $this->input('promo_code'))),
        );
    }
}
