<?php

namespace App\Http\Requests\Pembayaran;

use App\Services\Payment\MidtransPaymentService;
use Illuminate\Validation\Rule;

/**
 * Tombol status di halaman edit pesanan (PATCH admin.pesan-program.update): Paid DP, Paid Full, Canceled.
 *
 * Kolom `status` pada permintaan ini adalah PILIHAN TOMBOL, bukan nilai yang ditulis ke pesanan. Hanya tiga pilihan yang
 * dikenal; status mentah lain (process_dp, process_full, dp, full, apa pun) ditolak di sini. Pilihan paid_dp/paid_full
 * pun tidak mengubah status: ia mencatat pembayaran (nominal, tanggal, metode wajib), dan status pesanan lalu
 * DITURUNKAN PembayaranService dari total pembayaran. Mengirim paid_full dengan nominal sebagian tetap menghasilkan paid_dp.
 *
 * Opsi "anggap lunas" (sisa dijadikan potongan) khusus super-admin dan hanya bersama Paid Full; admin biasa yang
 * mengirimnya (mis. lewat permintaan manual) ditolak 403.
 */
class UbahStatusPesananRequest extends PembayaranFormRequest
{
    public const AKSI_PAID_DP = MidtransPaymentService::STATUS_PAID_DP;

    public const AKSI_PAID_FULL = MidtransPaymentService::STATUS_PAID_FULL;

    public const AKSI_CANCELED = MidtransPaymentService::STATUS_CANCELED;

    public const AKSI = [self::AKSI_PAID_DP, self::AKSI_PAID_FULL, self::AKSI_CANCELED];

    public function authorize(): bool
    {
        if ($this->user() === null) {
            return false;
        }

        return ! $this->boolean('anggap_lunas') || $this->hanyaSuperAdmin();
    }

    /** Error validasi kembali ke halaman edit pesanan itu sendiri. */
    protected function getRedirectUrl(): string
    {
        return route('admin.pesan-program.edit', $this->parameterRute('pesan_program'));
    }

    public function rules(): array
    {
        $aturan = ['status' => ['required', 'string', Rule::in(self::AKSI)]];

        if (! in_array($this->input('status'), [self::AKSI_PAID_DP, self::AKSI_PAID_FULL], true)) {
            // Canceled (atau pilihan tak dikenal yang sudah ditolak di atas): tidak ada isian pembayaran yang diproses.
            return $aturan;
        }

        $anggapLunas = $this->boolean('anggap_lunas');
        // Dengan "anggap lunas", nominal boleh kosong (hanya menutup sisa). Bila nominal diisi, tanggal dan metode wajib.
        $adaPembayaran = ! $anggapLunas || filled($this->input('nominal'));

        return $aturan + $this->aturanBayar(nominalWajib: ! $anggapLunas, tanggalWajib: $adaPembayaran, metodeWajib: $adaPembayaran) + [
            'anggap_lunas' => ['nullable', 'boolean', function (string $atribut, mixed $nilai, \Closure $gagal) {
                if ($this->boolean('anggap_lunas') && $this->input('status') !== self::AKSI_PAID_FULL) {
                    $gagal('Opsi anggap lunas hanya bisa dipakai bersama Paid Full.');
                }
            }],
            'alasan_anggap_lunas' => [Rule::requiredIf($anggapLunas), 'nullable', 'string', 'max:500'],
        ];
    }

    public function messages(): array
    {
        return parent::messages() + [
            'status.required' => 'Pilih salah satu: Paid DP, Paid Full, atau Canceled.',
            'status.in' => 'Pilihan status tidak valid. Status pesanan tidak bisa diatur bebas; pilih Paid DP, Paid Full, atau Canceled.',
            'status.string' => 'Pilihan status tidak valid.',
            'alasan_anggap_lunas.required' => 'Alasan menganggap lunas wajib diisi.',
            'alasan_anggap_lunas.max' => 'Alasan menganggap lunas maksimal 500 karakter.',
        ];
    }

    public function aksi(): string
    {
        return $this->validated('status');
    }

    public function anggapLunas(): bool
    {
        return $this->aksi() === self::AKSI_PAID_FULL && $this->boolean('anggap_lunas');
    }

    public function alasanAnggapLunas(): string
    {
        return (string) $this->validated('alasan_anggap_lunas');
    }

    /** @return array<string, mixed> */
    public function dataPembayaran(string $jenis): array
    {
        return $this->dataBayar($jenis);
    }
}
