<?php

namespace Database\Seeders;

// use Illuminate\Database\Console\Seeds\WithoutModelEvents;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        // \App\Models\User::factory(10)->create();

        // Seed base categories and subcategories
        $pelatihan = \App\Models\Category::firstOrCreate([
            'slug' => 'pelatihan-berbasis-kompetensi',
        ], [
            'name' => 'Pelatihan berbasis Kompetensi',
            'parent_id' => null,
        ]);

        $subs = [
            ['name' => 'Demi Chef', 'slug' => 'demi-chef'],
            ['name' => 'Training of Trainer', 'slug' => 'training-of-trainer'],
            ['name' => 'Digital Marketing', 'slug' => 'digital-marketing'],
            ['name' => 'Desa Wisata', 'slug' => 'desa-wisata'],
        ];

        foreach ($subs as $s) {
            \App\Models\Category::firstOrCreate([
                'slug' => $s['slug'],
            ], [
                'name' => $s['name'],
                'parent_id' => $pelatihan->id,
            ]);
        }

        // \App\Models\User::factory()->create([
        //     'name' => 'Test User',
        //     'email' => 'test@example.com',
        // ]);

        $this->call([
            UserSeeder::class,
            // CardSeeder::class,
            ProgramSeeder::class,
            ProgramScheduleSeeder::class,
            ArticleSeeder::class,
            SkemaJsonSeeder::class, // Menggunakan jsondata.json untuk Schema + Unit Kompetensi
            PortofolioSeeder::class,
            PesanProgramSeeder::class,
            PartnerSeeder::class,
            PesertaSeeder::class,
            TestimonialSeeder::class,
            // IndoRegionSeeder::class,

            // seeder sertif
            // ParticipantSeeder::class,
            // SchemaSeeder::class,
            // UnitSeeder::class,
            // CertificateSeeder::class,
            // CertificateUnitSeeder::class,

        ]);
    }
}
