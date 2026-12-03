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
            'nama' => 'required',
            'email' => 'required|email:rfc,dns',
            'no_hp' => 'required',
            'tempat_lahir' => 'required',
            'tgl_lahir' => 'required',
            'jenis_kelamin' => 'required',
            'profesi' => 'required',
            'instansi' => 'required',
            'alamat_ktp' => 'required',
            'alamat_domisili' => 'required',
            'pendidikan' => 'required',
            'nama_sekolah' => 'required',
            'id_program' => 'required|exists:programs,id',
            'program_schedule_id' => 'required|exists:program_schedules,id',
            'harga' => 'required|in:DP,FULL',
            'payment_method' => 'required|in:bank_transfer,qris',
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
