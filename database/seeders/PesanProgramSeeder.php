<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use App\Models\PesanProgram;
use Illuminate\Support\Facades\File;

class PesanProgramSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $json = File::get(database_path('seeders/backup/pesanPrograms.json'));
        $pesanPrograms = json_decode($json, true);

        foreach ($pesanPrograms as $pesanProgram) {
            // Lakukan sesuatu, misalnya menyimpan ke dalam basis data
            PesanProgram::create($pesanProgram);
        }
    }
}
