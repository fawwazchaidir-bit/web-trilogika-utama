<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Support\ImageOptimizer;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\File;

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
            'parent_id' => 'nullable|exists:categories,id',
            'image' => 'nullable|image|mimes:jpeg,png,jpg,gif,webp|max:2048',
            'meta_title' => 'nullable|string|max:60',
            'meta_description' => 'nullable|string|max:160',
        ]);
        $data['slug'] = Str::slug($data['name']);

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
            'parent_id' => 'nullable|exists:categories,id',
            'image' => 'nullable|image|mimes:jpeg,png,jpg,gif,webp|max:2048',
            'meta_title' => 'nullable|string|max:60',
            'meta_description' => 'nullable|string|max:160',
        ]);
        $data['slug'] = Str::slug($data['name']);

        // prevent setting itself as parent
        if(isset($data['parent_id']) && $data['parent_id'] == $category->id){
            return back()->withErrors(['parent_id' => 'Tidak boleh memilih diri sendiri sebagai parent']);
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
}

