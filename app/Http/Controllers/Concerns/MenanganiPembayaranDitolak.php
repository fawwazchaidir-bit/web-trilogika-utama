<?php

namespace App\Http\Controllers\Concerns;

use App\Exceptions\PembayaranDitolak;
use Illuminate\Http\RedirectResponse;

/**
 * Memetakan penolakan bisnis PembayaranService ke respons web: tanpa wewenang (403) atau tidak ditemukan (404) menjadi
 * halaman error, selain itu kembali ke form dengan isian lama dan pesan di field terkait. Penolakan bukan kegagalan
 * sistem: tidak ada 500, tidak ada perubahan yang tersisa (service membatalkannya).
 */
trait MenanganiPembayaranDitolak
{
    /**
     * @param  array<string, string>  $petaField  nama field service => nama input di form (bila berbeda)
     */
    protected function tanggapiPenolakan(PembayaranDitolak $e, string $kembaliKe, array $petaField = []): RedirectResponse
    {
        if (in_array($e->httpStatus, [403, 404], true)) {
            abort($e->httpStatus, $e->getMessage());
        }

        return redirect($kembaliKe)
            ->withInput()
            ->withErrors([($petaField[$e->field] ?? $e->field) => $e->getMessage()]);
    }
}
