<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\Testimonial;

class TestimonialSeeder extends Seeder
{
    public function run(): void
    {
        Testimonial::insert([
            [
                'name' => 'Miko al-malik',
                'position' => 'Backend Engineer',
                'company' => 'Industrial Bank of Korea',
                'photo' => 'alumni/dery.jpg',
                'youtube_url' => 'https://www.youtube.com/watch?v=wTq7wdlWGWs',
                'rating' => 5,
                'testimonial' => 'Bermula dari rasa penasaran yang dipicu oleh komputer lama milik ayahnya, hingga akhirnya berkarier di bidang teknologi.',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'name' => 'Faiz Rasyid',
                'position' => 'Fullstack Developer',
                'company' => 'CCN Singapore Airlines',
                'photo' => 'alumni/faiz.jpg',
                'youtube_url' => 'https://www.youtube.com/watch?v=9bZkp7q19f0',
                'rating' => 5,
                'testimonial' => 'Salary saya meningkat signifikan dan sekarang bekerja di perusahaan internasional setelah mengikuti program.',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'name' => 'Derry Fadilah',
                'position' => 'Software Engineer',
                'company' => 'MGG Software',
                'photo' => 'alumni/fawwaz.jpg',
                'youtube_url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
                'rating' => 5,
                'testimonial' => 'Setelah ikut program, saya langsung memahami arah belajar dan berhasil bekerja secara profesional.',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'name' => 'Iqbal Fachrian',
                'position' => 'Software QA',
                'company' => 'Bank Mandiri',
                'photo' => 'alumni/iqbal.jpg',
                'youtube_url' => 'https://www.youtube.com/watch?v=wTq7wdlWGWs',
                'rating' => 5,
                'testimonial' => 'Materi yang disampaikan sangat terstruktur dan membantu saya masuk ke dunia Quality Assurance.',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'name' => 'Yohanes Albert',
                'position' => 'Software Engineer',
                'company' => 'MGG Software',
                'photo' => 'alumni/yohanes.jpg',
                'youtube_url' => null, 
                'rating' => 4,
                'testimonial' => 'Program ini membantu saya mendapatkan pekerjaan remote dengan range salary yang jauh lebih baik.',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);
    }
}