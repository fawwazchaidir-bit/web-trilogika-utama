<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Support\ImageOptimizer;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\Rule;

class CategoryController extends Controller
{
    public function index()
    {
        $parents = Category::with(['children' => function($q){ $q->orderBy('name'); }])
            ->whereNull('parent_id')
            ->orderBy('name')
            ->get();
        return view('categories.index', compact('parents'));
    }

    public function create()
    {
        $parents = Category::whereNull('parent_id')->orderBy('name')->get();
        return view('categories.create', compact('parents'));
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'parent_id' => $this->aturanParent(),
            'image' => 'nullable|image|mimes:jpeg,png,jpg,gif,webp|max:2048',
            'meta_title' => 'nullable|string|max:60',
            'meta_description' => 'nullable|string|max:160',
        ], $this->pesanParent());
        $data['slug'] = $this->slugUnik($data['name']);

        // Handle image upload
        if ($request->hasFile('image')) {
            $image = $request->file('image');
            $imageName = time() . '_' . Str::slug($data['name']) . '.' . $image->guessExtension();
            
            // Ensure directory exists
            $destinationPath = public_path('image/category');
            if (!File::isDirectory($destinationPath)) {
                File::makeDirectory($destinationPath, 0755, true);
            }
            
            $image->move($destinationPath, $imageName);
            
            ImageOptimizer::optimizeAfterResponse($destinationPath . '/' . $imageName);
            $data['image'] = $imageName;
        }

        Category::create($data);
        return redirect()->route('admin.categories.index')->with('success','Kategori berhasil dibuat');
    }

    public function edit(Category $category)
    {
        $parents = Category::whereNull('parent_id')->where('id','!=',$category->id)->orderBy('name')->get();
        return view('categories.edit', compact('category','parents'));
    }

    public function update(Request $request, Category $category)
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'parent_id' => $this->aturanParent(),
            'image' => 'nullable|image|mimes:jpeg,png,jpg,gif,webp|max:2048',
            'meta_title' => 'nullable|string|max:60',
            'meta_description' => 'nullable|string|max:160',
        ], $this->pesanParent());
        $data['slug'] = $this->slugUnik($data['name'], $category->id, $category->slug);

        // prevent setting itself as parent
        if(isset($data['parent_id']) && $data['parent_id'] == $category->id){
            return back()->withInput()->withErrors(['parent_id' => 'Tidak boleh memilih diri sendiri sebagai parent']);
        }

        // Hanya dua level (induk > sub): kategori yang sudah punya sub-kategori tidak boleh dipindah ke bawah
        // kategori lain, kalau tidak program pada sub-kategorinya hilang dari katalog (level ketiga).
        if (! empty($data['parent_id']) && $category->children()->exists()) {
            return back()->withInput()->withErrors(['parent_id' => 'Kategori ini punya sub-kategori sehingga tidak bisa dijadikan sub-kategori. Pindahkan atau hapus sub-kategorinya terlebih dahulu.']);
        }

        // Handle image removal
        if ($request->has('remove_image') && $request->remove_image == '1') {
            // Delete old image
            if ($category->image) {
                $oldImagePath = public_path('image/category/' . $category->image);
                if (File::exists($oldImagePath)) {
                    ImageOptimizer::forget($oldImagePath);
                    File::delete($oldImagePath);
                }
            }
            $data['image'] = null;
        }
        // Handle new image upload
        elseif ($request->hasFile('image')) {
            // Delete old image first
            if ($category->image) {
                $oldImagePath = public_path('image/category/' . $category->image);
                if (File::exists($oldImagePath)) {
                    ImageOptimizer::forget($oldImagePath);
                    File::delete($oldImagePath);
                }
            }
            
            $image = $request->file('image');
            $imageName = time() . '_' . Str::slug($data['name']) . '.' . $image->guessExtension();
            
            // Ensure directory exists
            $destinationPath = public_path('image/category');
            if (!File::isDirectory($destinationPath)) {
                File::makeDirectory($destinationPath, 0755, true);
            }
            
            $image->move($destinationPath, $imageName);
            
            ImageOptimizer::optimizeAfterResponse($destinationPath . '/' . $imageName);
            $data['image'] = $imageName;
        }

        $category->update($data);
        return redirect()->route('admin.categories.index')->with('success','Kategori berhasil diperbarui');
    }

    public function destroy(Category $category)
    {
        if ($category->children()->exists()) {
            return back()->withErrors(['delete' => 'Hapus subkategori terlebih dahulu']);
        }
        if ($category->programs()->exists()) {
            return back()->withErrors(['delete' => 'Kategori terpakai oleh program']);
        }
        
        // Delete image if exists
        if ($category->image) {
            $imagePath = public_path('image/category/' . $category->image);
            if (File::exists($imagePath)) {
                ImageOptimizer::forget($imagePath);
                File::delete($imagePath);
            }
        }
        
        $category->delete();
        return redirect()->route('admin.categories.index')->with('success','Kategori dihapus');
    }

    /**
     * parent_id harus kategori level atas (parent_id-nya kosong): katalog hanya mengenal induk > sub-kategori.
     *
     * @return array<int, mixed>
     */
    private function aturanParent(): array
    {
        return ['nullable', Rule::exists('categories', 'id')->whereNull('parent_id')];
    }

    /** @return array<string, string> */
    private function pesanParent(): array
    {
        return ['parent_id.exists' => 'Kategori induk harus kategori level atas (bukan sub-kategori).'];
    }

    /**
     * Slug unik dari nama: bila sudah dipakai kategori lain diberi akhiran -2, -3, dst. (kolom slug unique,
     * jadi nama kembar atau yang menghasilkan slug sama sebelumnya error 500). Saat ubah, kategori sendiri
     * dikecualikan dan slug sekarang dipertahankan selama masih turunan nama yang sama (URL tidak berubah).
     */
    private function slugUnik(string $nama, ?int $abaikanId = null, ?string $slugSekarang = null): string
    {
        $dasar = mb_substr(Str::slug($nama) ?: 'kategori', 0, 240);

        if ($slugSekarang !== null && preg_match('/^'.preg_quote($dasar, '/').'(-\d+)?$/', $slugSekarang)) {
            return $slugSekarang;
        }

        $slug = $dasar;
        $urutan = 2;

        while (Category::where('slug', $slug)->when($abaikanId, fn ($q) => $q->where('id', '!=', $abaikanId))->exists()) {
            $slug = $dasar.'-'.$urutan++;
        }

        return $slug;
    }
}

