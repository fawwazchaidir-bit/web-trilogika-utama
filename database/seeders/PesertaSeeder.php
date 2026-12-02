<?php

namespace Database\Seeders;

use App\Models\Peserta;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class PesertaSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $pesertas = [
            [
                'nama' => 'Ahmad Arief Harwoko',
                'nik' => '3374010101900001',
                'email' => 'ahmad.arief@example.com',
                'telepon' => '081234567890',
                'tempat_lahir' => 'Semarang',
                'tanggal_lahir' => '1990-01-01',
                'jenis_kelamin' => 'L',
                'warga_negara' => 'Indonesia',
                'pendidikan' => 'S1',
                'alamat' => 'Jl. Contoh No. 123, Semarang',
                'kode_pos' => '50123',
                'nama_sekolah' => 'Universitas Diponegoro',
            ],
            [
                'nama' => 'Siti Nurhaliza',
                'nik' => '3374010202910002',
                'email' => 'siti.nurhaliza@example.com',
                'telepon' => '081234567891',
                'tempat_lahir' => 'Yogyakarta',
                'tanggal_lahir' => '1991-02-15',
                'jenis_kelamin' => 'P',
                'warga_negara' => 'Indonesia',
                'pendidikan' => 'D3',
                'alamat' => 'Jl. Malioboro No. 45, Yogyakarta',
                'kode_pos' => '55271',
                'nama_sekolah' => 'Politeknik Negeri Yogyakarta',
            ],
            [
                'nama' => 'Budi Santoso',
                'nik' => '3374010303920003',
                'email' => 'budi.santoso@example.com',
                'telepon' => '081234567892',
                'tempat_lahir' => 'Solo',
                'tanggal_lahir' => '1992-03-20',
                'jenis_kelamin' => 'L',
                'warga_negara' => 'Indonesia',
                'pendidikan' => 'SMA/SMK',
                'alamat' => 'Jl. Slamet Riyadi No. 67, Solo',
                'kode_pos' => '57131',
                'nama_sekolah' => 'SMK Negeri 1 Surakarta',
            ],
            [
                'nama' => 'Dewi Lestari',
                'nik' => '3374010404930004',
                'email' => 'dewi.lestari@example.com',
                'telepon' => '081234567893',
                'tempat_lahir' => 'Bandung',
                'tanggal_lahir' => '1993-04-10',
                'jenis_kelamin' => 'P',
                'warga_negara' => 'Indonesia',
                'pendidikan' => 'S1',
                'alamat' => 'Jl. Dago No. 89, Bandung',
                'kode_pos' => '40135',
                'nama_sekolah' => 'Institut Teknologi Bandung',
            ],
            [
                'nama' => 'Eko Prasetyo',
                'nik' => '3374010505940005',
                'email' => 'eko.prasetyo@example.com',
                'telepon' => '081234567894',
                'tempat_lahir' => 'Jakarta',
                'tanggal_lahir' => '1994-05-25',
                'jenis_kelamin' => 'L',
                'warga_negara' => 'Indonesia',
                'pendidikan' => 'S2',
                'alamat' => 'Jl. Sudirman No. 111, Jakarta',
                'kode_pos' => '10220',
                'nama_sekolah' => 'Universitas Indonesia',
            ],
        ];

        foreach ($pesertas as $peserta) {
            Peserta::create($peserta);
        }
    }
}
