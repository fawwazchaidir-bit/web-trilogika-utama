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
        $json = File::get(database_path('seeders/backup/pesanPrograms.json'));
        $pesanPrograms = json_decode($json, true);

        foreach ($pesanPrograms as $pesanProgram) {
            // Restore dari backup (data tepercaya): kolom sensitif seperti
            // status/harga bukan $fillable, jadi pakai forceFill. 'id' tetap
            // diabaikan seperti perilaku lama ($guarded = ['id']).
            (new PesanProgram)->forceFill(Arr::except($pesanProgram, ['id']))->save();
        }
    }
}
