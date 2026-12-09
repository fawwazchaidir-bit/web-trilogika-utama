<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use App\Models\PesanProgram;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\File;

class PesanProgramSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $path = database_path('seeders/backup/pesanPrograms.json');

        // Berkas backup tidak ikut Git (berisi data peserta asli). Seeder lain sudah
        // melewati langkahnya bila backup tidak ada; ini disamakan supaya
        // `migrate --seed` di clone bersih tidak berhenti dengan error.
        if (! File::exists($path)) {
            $this->command?->warn("Backup tidak ditemukan ({$path}); PesanProgramSeeder dilewati.");

            return;
        }

        $this->pulihkan(json_decode(File::get($path), true));
    }

    /**
     * Pulihkan baris dari backup.
     *
     * Kolom ringkasan pembayaran (total_tagihan, total_dibayar, lunas_at) DIBUANG: riwayatnya (tabel pembayaran_pesanan)
     * tidak ada di backup ini. Ringkasan yang ikut masuk tanpa baris pembayaran menyimpang dari buku, dan
     * `pembayaran:backfill` melewati pesanan yang total_tagihan-nya sudah terisi, jadi riwayatnya tidak akan pernah dibangun.
     * Tanpa total_tagihan pesanan dianggap "lama" (status dan paid_at tetap apa adanya) dan backfill yang membangun
     * riwayat serta ringkasannya. Jalankan `php artisan pembayaran:backfill` sesudah seeding.
     *
     * @param  array<int, array<string, mixed>>  $pesanPrograms
     */
    public function pulihkan(array $pesanPrograms): void
    {
        foreach ($pesanPrograms as $pesanProgram) {
            // Restore dari backup (data tepercaya): kolom sensitif seperti
            // status/harga bukan $fillable, jadi pakai forceFill. 'id' tetap
            // diabaikan seperti perilaku lama ($guarded = ['id']).
            (new PesanProgram)->forceFill(Arr::except($pesanProgram, ['id', ...PesanProgram::KOLOM_RINGKASAN_PEMBAYARAN]))->save();
        }
    }
}
