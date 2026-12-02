<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\Unit;

class UnitSeeder extends Seeder
{
    public function run()
    {
        $schemaId = 1;

        $units = [
            ['code' => 'N.78SPS02.012.2', 'title' => 'Menjelaskan Prinsip Pelatihan', 'hours' => 2],
            ['code' => 'N.78SPS02.013.2', 'title' => 'Mengembangkan Rencana Program Pelatihan', 'hours' => 2],
            ['code' => 'N.78SPS02.014.2', 'title' => 'Merencanakan Aktivitas Belajar', 'hours' => 2],
            ['code' => 'N.78SPS02.015.2', 'title' => 'Menyampaikan Materi Pelatihan', 'hours' => 4],
            ['code' => 'N.78SPS02.016.2', 'title' => 'Mengelola Pelaksanaan Pelatihan', 'hours' => 2],
            ['code' => 'N.78SPS02.017.2', 'title' => 'Melakukan Evaluasi', 'hours' => 2],
            ['code' => 'N.78SPS02.018.2', 'title' => 'Melaporkan Hasil Pelatihan', 'hours' => 2],
            ['code' => 'N.78SPS02.019.2', 'title' => 'Memelihara Tempat Pelatihan', 'hours' => 1],
        ];

        foreach ($units as $index => $unit) {
            Unit::create([
                'schema_id' => $schemaId,
                'code' => $unit['code'],
                'title' => $unit['title'],
                'hours' => $unit['hours'],
                'order_number' => $index + 1,
            ]);
        }
    }
}
