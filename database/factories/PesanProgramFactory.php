<?php

namespace Database\Factories;

use App\Models\PesanProgram;
use App\Models\Program;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Pesanan pendaftaran untuk TES. Hanya membuat baris pesanan; riwayat pembayarannya (jika perlu) dicatat lewat
 * App\Services\Payment\PembayaranService supaya total_dibayar dan status ikut konsisten. State di bawah mengisi kolom
 * ringkasan langsung hanya untuk meniru data lama yang belum di-backfill (total_tagihan NULL) atau pesanan baru.
 *
 * Default: pesanan FULL menunggu bayar (process_full), harga Rp1.000.000, total_tagihan sama dengan harga, tanpa biaya admin.
 *
 * @extends Factory<PesanProgram>
 */
class PesanProgramFactory extends Factory
{
    protected $model = PesanProgram::class;

    public function definition(): array
    {
        return [
            'id_program' => fn () => Program::query()->create([
                'title' => 'Program Uji '.Str::random(6),
                'harga' => 1000000,
                'content' => 'x',
                'status' => 'active',
            ])->getKey(),
            'nama' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'no_hp' => '0812'.fake()->numerify('########'),
            'tempat_lahir' => 'Bandung',
            'tgl_lahir' => '1995-03-04',
            'jenis_kelamin' => 'Perempuan',
            'alamat_ktp' => 'Jl. KTP 1',
            'alamat_domisili' => 'Jl. Domisili 2',
            'pendidikan' => 'S1',
            'harga' => 1000000,
            'admin_fee' => 0,
            'status' => 'process_full',
            'total_tagihan' => 1000000,
            'total_dibayar' => 0,
        ];
    }

    /** Pesanan yang sudah dibuat dengan order_id = uuid, seperti hasil CreateRegistration. */
    public function configure(): static
    {
        return $this->afterCreating(function (PesanProgram $pesanan) {
            if ($pesanan->order_id === null) {
                $pesanan->forceFill(['order_id' => $pesanan->uuid])->saveQuietly();
            }
        });
    }

    /** Pesanan DP: `harga` = nominal DP, tagihan penuh = harga program. */
    public function dp(int $nominalDp = 500000, int $tagihan = 1500000): static
    {
        return $this->state(fn () => [
            'harga' => $nominalDp,
            'status' => 'process_dp',
            'total_tagihan' => $tagihan,
        ]);
    }

    /** Pesanan lama yang belum di-backfill: total_tagihan NULL. */
    public function belumDibackfill(): static
    {
        return $this->state(fn () => ['total_tagihan' => null]);
    }

    public function gratis(): static
    {
        return $this->state(fn () => [
            'harga' => 0,
            'status' => 'paid_full',
            'payment_type' => 'free',
            'midtrans_status' => 'free',
            'total_tagihan' => 0,
            'paid_at' => now(),
        ]);
    }

    public function batal(): static
    {
        return $this->state(fn () => ['status' => 'canceled']);
    }
}
