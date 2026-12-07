<?php

namespace App\Http\Controllers;

use App\Models\Testimonial;
use App\Support\DataTableOrder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Yajra\DataTables\Facades\DataTables;


class TestimonialController extends Controller
{
    public function index(Request $request)
    {
        if ($request->ajax()) {
            $data = Testimonial::select('testimonials.*');

            return DataTables::eloquent($data)
                ->addIndexColumn()
                ->blacklist(['DT_RowIndex'])
                ->order(function ($q) {
                    DataTableOrder::apply($q, [
                        'name' => 'testimonials.name $1',
                        'position' => 'testimonials.position $1',
                        'company' => 'testimonials.company $1',
                        'rating' => 'testimonials.rating $1',
                        'status' => 'testimonials.is_active $1',
                    ], 'testimonials.created_at desc, testimonials.id desc'); // terbaru di atas
                })
                ->addColumn('status', function ($row) {
                    return $row->is_active
                        ? '<span class="badge bg-success">Aktif</span>'
                        : '<span class="badge bg-secondary">Nonaktif</span>';
                })
                ->addColumn('action', function ($row) {
                    $editUrl = route('admin.testimonial.edit', $row->id);

                    return '
                        <a href="'.$editUrl.'" class="btn btn-sm btn-warning"><i class="bi bi-pencil"></i></a>
                        <button onclick="deleteTestimonial('.$row->id.')" class="btn btn-sm btn-danger">
                            <i class="bi bi-trash"></i>
                        </button>
                    ';
                })
                ->rawColumns(['status', 'action'])
                ->make(true);
        }

        return view('testimonial.index');
    }

    
    public function create()
    {
        return view('testimonial.create');
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'testimonial' => 'required|string',
            'position' => 'nullable|string|max:255',
            'company' => 'nullable|string|max:255',
            'youtube_url' => 'nullable|url',
            'rating' => 'required|integer|min:1|max:5',
            // mimes tanpa svg: SVG bisa memuat script dan foto ini disajikan langsung dari storage publik (R14).
            'photo' => 'nullable|image|mimes:jpeg,png,jpg,gif,webp|max:2048',
        ], $this->pesanFoto());

        if ($request->hasFile('photo')) {
            $data['photo'] = $request->file('photo')
                ->store('alumni', 'public');
        }

        $data['is_active'] = $request->has('is_active');
        $data['is_highlight'] = $request->has('is_highlight');

        Testimonial::create($data);

        return redirect()
            ->route('admin.testimonial.index')
            ->with('success', 'Data berhasil ditambahkan');
    }

    public function edit(Testimonial $testimonial)
    {
        return view('testimonial.edit', compact('testimonial'));
    }

    public function update(Request $request, Testimonial $testimonial)
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'testimonial' => 'required|string',
            'position' => 'nullable|string|max:255',
            'company' => 'nullable|string|max:255',
            'youtube_url' => 'nullable|url',
            'rating' => 'required|integer|min:1|max:5',
            // mimes tanpa svg: SVG bisa memuat script dan foto ini disajikan langsung dari storage publik (R14).
            'photo' => 'nullable|image|mimes:jpeg,png,jpg,gif,webp|max:2048',
        ], $this->pesanFoto());

        if ($request->hasFile('photo')) {
            // hapus foto lama
            if ($testimonial->photo) {
                Storage::disk('public')->delete($testimonial->photo);
            }

            $data['photo'] = $request->file('photo')
                ->store('alumni', 'public');
        }

        $data['is_active'] = $request->has('is_active');
        $data['is_highlight'] = $request->has('is_highlight');

        $testimonial->update($data);

        return redirect()
            ->route('admin.testimonial.index')
            ->with('success', 'Data berhasil diperbarui');
    }

    public function destroy(Testimonial $testimonial)
    {
        $foto = $testimonial->photo;

        $testimonial->delete();

        $this->hapusFoto($foto);

        return redirect()
            ->route('admin.testimonial.index')
            ->with('success', 'Data berhasil dihapus');
    }

    /**
     * Hapus file foto dari disk public setelah barisnya terhapus. Hanya path di folder alumni/ yang disentuh
     * (tanpa ".." atau byte NUL), supaya isi kolom photo yang janggal tidak bisa menghapus file lain.
     */
    private function hapusFoto(?string $foto): void
    {
        if (! $foto || ! str_starts_with($foto, 'alumni/') || str_contains($foto, '..') || str_contains($foto, "\0")) {
            return;
        }

        Storage::disk('public')->delete($foto);
    }

    /** @return array<string, string> */
    private function pesanFoto(): array
    {
        return [
            'photo.image' => 'Foto harus berupa gambar (JPG, PNG, GIF, atau WebP).',
            'photo.mimes' => 'Format foto harus JPG, PNG, GIF, atau WebP. SVG tidak diperbolehkan.',
            'photo.max' => 'Ukuran foto maksimal 2 MB. Kecilkan foto lalu unggah lagi.',
            'photo.uploaded' => 'Foto gagal diunggah. Pastikan ukurannya tidak lebih dari 2 MB.',
        ];
    }
}
