<?php

namespace App\Http\Requests\Fms;

/** Tombol "Kirim ulang" (kunci baru, badan beku yang sama): admin dan super-admin. */
class KirimUlangFmsRequest extends FmsAksiRequest
{
    public function authorize(): bool
    {
        return $this->staf();
    }

    public function rules(): array
    {
        return $this->aturanDasar();
    }
}
