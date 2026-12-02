<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\Certificate;
use App\Models\Unit;

class CertificateUnitSeeder extends Seeder
{
    public function run()
    {
        $certificate = Certificate::first();
        $units = Unit::orderBy('order_number')->get();

        foreach ($units as $unit) {
            $certificate->units()->attach($unit->id, [
                'order_number' => $unit->order_number
            ]);
        }
    }
}
