<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\Participant;

class ParticipantSeeder extends Seeder
{
    public function run()
    {
        Participant::create([
            'name' => 'Ahmad Arief',
            'nik' => '327xxxxxxxx',
            'place_of_birth' => 'Sleman',
            'date_of_birth' => '1999-09-09',
            'gender' => 'L',
            'email' => 'arief@example.com',
            'phone' => '081241248191',
            'address' => 'Sleman, Indonesia',
            'photo_path' => 'photos/sample.jpg',
        ]);
    }
}
