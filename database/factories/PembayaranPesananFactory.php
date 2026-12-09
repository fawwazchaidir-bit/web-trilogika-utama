<?php

namespace Database\Factories;

use App\Models\PembayaranPesanan;
use App\Models\PesanProgram;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Baris pembayaran untuk TES. Menulis baris langsung (melewati PembayaranService), jadi total_dibayar dan status pesanan
 * TIDAK ikut berubah; panggil PembayaranService::hitungUlang($pesanan) sesudahnya bila tes membutuhkannya. Jalur produksi
 * hanya lewat PembayaranService (lihat PembayaranSatuPintuTest).
 *
 * Default: pembayaran penuh manual Rp1.000.000 secara tunai, dibayar sekarang.
 *
 * @extends Factory<PembayaranPesanan>
 */
class PembayaranPesananFactory extends Factory
{
    protected $model = PembayaranPesanan::class;

    public function definition(): array
    {
        return [
            'pesan_program_id' => PesanProgram::factory(),
            'jenis' => PembayaranPesanan::JENIS_PENUH,
            'nominal' => 1000000,
            'admin_fee' => 0,
            'sumber' => PembayaranPesanan::SUMBER_MANUAL,
            'metode' => PembayaranPesanan::METODE_TUNAI,
            'dibayar_at' => now(),
            'perlu_rekonsiliasi' => false,
        ];
    }

    public function dp(int $nominal = 500000): static
    {
        return $this->state(fn () => ['jenis' => PembayaranPesanan::JENIS_DP, 'nominal' => $nominal]);
    }

    public function pelunasan(int $nominal = 1000000): static
    {
        return $this->state(fn () => ['jenis' => PembayaranPesanan::JENIS_PELUNASAN, 'nominal' => $nominal]);
    }

    public function penuh(int $nominal = 1000000): static
    {
        return $this->state(fn () => ['jenis' => PembayaranPesanan::JENIS_PENUH, 'nominal' => $nominal]);
    }

    public function refund(int $nominal = 100000): static
    {
        return $this->state(fn () => ['jenis' => PembayaranPesanan::JENIS_REFUND, 'nominal' => $nominal]);
    }

    public function midtrans(string $orderId, string $metode = 'qris', int $adminFee = 0): static
    {
        return $this->state(fn () => [
            'sumber' => PembayaranPesanan::SUMBER_MIDTRANS,
            'metode' => $metode,
            'midtrans_order_id' => $orderId,
            'admin_fee' => $adminFee,
        ]);
    }

    public function migrasi(bool $perluRekonsiliasi = false): static
    {
        return $this->state(fn () => [
            'sumber' => PembayaranPesanan::SUMBER_MIGRASI,
            'metode' => null,
            'perlu_rekonsiliasi' => $perluRekonsiliasi,
        ]);
    }

    public function perluRekonsiliasi(): static
    {
        return $this->migrasi(true);
    }

    public function dibatalkan(?User $oleh = null, string $alasan = 'Salah input'): static
    {
        return $this->state(fn () => [
            'dibatalkan_at' => now(),
            'dibatalkan_oleh' => $oleh?->getKey(),
            'alasan_batal' => $alasan,
        ]);
    }
}
