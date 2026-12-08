<?php

namespace App\Http\Controllers;

use App\Models\Article;
use App\Support\ImageOptimizer;
use App\Models\Tag;
use App\Support\DataTableOrder;
use Illuminate\Http\Request;
use Yajra\DataTables\Facades\DataTables;
use Illuminate\Support\HtmlString;


class ArticleController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        if (request()->ajax()) {
            $articles = Article::select('articles.*');
            return datatables()->eloquent($articles)
                ->addIndexColumn()
                ->blacklist(['DT_RowIndex'])
                ->order(function ($q) {
                    DataTableOrder::apply($q, [
                        'title' => 'articles.title $1',
                    ], 'articles.created_at desc, articles.id desc'); // terbaru di atas
                })
                ->addColumn('image', function ($row) {
                    return '<img src="' . asset("image/article/" . $row->image) . '" alt="Image" width="100" height="100">';
                })
                ->addColumn('action', function ($row) {
                    $button = '<a href="'.route('admin.article.edit',$row->id).'" class="btn btn-sm btn-warning"><i class="bi bi-pencil"></i></a>
                    <a href="" class="btn btn-sm btn-danger" onclick="deletePost('.$row->id.')"><i class="bi bi-trash"></i></a>
                    ';
                    return new HtmlString($button);
                })
                ->rawColumns(['image'])
                ->make(true);
        }
        return view('article.index');
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        return view('article.add_article');
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
     

        $date = str_replace([' ', '-', ':'], '', date('Y-m-d', time()));

        $validatedData = $request->validate([
            'title' => 'required|string|max:255',
            'content' => 'required',
            'image' => 'required|image|mimes:jpeg,png,jpg,gif|max:2048',
            'meta_title' => 'nullable|string|max:60',
            'meta_description' => 'nullable|string|max:160',
            'image_alt' => 'nullable|string|max:255',
        ]);

        if ($request->hasFile('image')) {
            $file = $request->file('image');
            $fileName = $date . '_' . $file->hashName();
            $filePath = public_path() . '/image/article/'; 
            $file->move($filePath, $fileName);
            ImageOptimizer::optimizeAfterResponse($filePath . $fileName);
        }

        $article = Article::create([
            'title' => $validatedData['title'],
            'content' => $validatedData['content'],
            'image' => $fileName,
            'meta_title' => $validatedData['meta_title'] ?? null,
            'meta_description' => $validatedData['meta_description'] ?? null,
            'image_alt' => $validatedData['image_alt'] ?? null,
        ]);

        // tag article
        if ($request->tags) { 
            
            $tags = explode(',', $request->tags); //mengubah string menjadi array
            $tags = collect($tags)->unique()->values()->all(); //menghindari nama tag yang sama
           
            foreach ($tags as $tag) { 
                if (Tag::where('name', $tag)->exists()) { 
                    $tag =  Tag::where('name', $tag)->first(); 
                    $article->tags()->attach($tag->id); 
                }else{ 
                    $tag =  Tag::create([
                        'name' => $tag
                    ]);
                    $article->tags()->attach($tag->id);
                }
            }
        }
       
        return redirect()->route('admin.article.index')->with('success', 'Program berhasil ditambahkan');
    }

    /**
     * Display the specified resource.
     */
    public function show(article $article)
    {
        //
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(article $article)
    {
        //
        $tags = $article->tags->pluck('name')->toArray();
        $tags = implode(',', $tags);
        // dd($tags);
        return view('article.edit_article', compact(['article', 'tags']));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, article $article)
    {
        if($request->tags){
            $tags = explode(',', $request->tags); //mengubah string menjadi array
            $tags = collect($tags)->unique()->values()->all(); //menghindari nama tag yang sama
            
            foreach ($tags as $tag) {
                $tag = Tag::firstOrCreate(['name' => $tag]);
                $tagId[]=$tag->id;
        }
        // dd($tagId);
        $article->tags()->sync($tagId);
        }

        $date = str_replace([' ', '-', ':'], '', date('Y-m-d', time()));
        $validatedData = $request->validate([
            'title' => 'required|string|max:255',
            'content' => 'required',
            'created_at' => 'required',
            'image' => 'image|mimes:jpeg,png,jpg,gif|max:2048',
            'meta_title' => 'nullable|string|max:60',
            'meta_description' => 'nullable|string|max:160',
            'image_alt' => 'nullable|string|max:255',
        ]);


        if ($request->hasFile('image')) {
            $image = $request->file('image');
            // Kolom image NOT NULL (bisa string kosong): tanpa cek ini path menunjuk
            // ke folder, file_exists() true, lalu unlink() folder -> error 500.
            if ($article->image && is_file(public_path('image/article/' . $article->image))) {
                ImageOptimizer::forget(public_path('image/article/' . $article->image));
                unlink(public_path('image/article/' . $article->image));
            }
            $newImage = $date . '_' . $image->hashName();
            $image->move(public_path('image/article'), $newImage);
            ImageOptimizer::optimizeAfterResponse(public_path('image/article/' . $newImage));
            $validatedData['image'] = $newImage;
        } else {
            $validatedData['image'] = $article->image;
        }

        $article->slug = null;
        $article->update($validatedData);
        return redirect()->route('admin.article.index')->with('success', 'Artikel berhasil diperbarui');
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(article $article)
    {
        //
        // if (Storage::disk('public')->exists('images/article/' . $article->image)) {
        //     Storage::disk('public')->delete('images/article/' . $article->image);
        // }

        if ($article->image && is_file(public_path('image/article/' . $article->image))) {
            ImageOptimizer::forget(public_path('image/article/' . $article->image));
            unlink(public_path('image/article/' . $article->image));
        }
        $article->delete();
        return redirect()->back()->with('success', 'Artikel berhasil dihapus');
    }
}
