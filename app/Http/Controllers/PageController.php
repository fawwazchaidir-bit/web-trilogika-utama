<?php

namespace App\Http\Controllers;

use App\Models\Partner;
use App\Models\Program;
use App\Models\Testimonial;

/**
 * Halaman publik yang membaca data tetapi ringan: beranda dan kelas alumni.
 * Halaman statis memakai Route::view di routes/web.php.
 */
class PageController extends Controller
{
    public function home()
    {
        $programs = Program::orderBy('created_at', 'desc')->take(3)->get();
        $partners = Partner::orderBy('created_at', 'desc')->get();

        return view('guest.home', compact(['programs', 'partners']));
    }

    public function kelasAlumni()
    {
        $highlightTestimonials = Testimonial::where('is_active', 1)
            ->where('is_highlight', 1)
            ->latest()
            ->limit(4)
            ->get();

        $testimonials = Testimonial::where('is_active', 1)
            ->latest()
            ->get();

        return view('guest.kelas-alumni', compact(
            'highlightTestimonials',
            'testimonials'
        ));
    }
}
