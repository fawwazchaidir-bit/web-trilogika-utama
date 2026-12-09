<?php

namespace App\Http\Controllers;

use App\Models\Article;
use App\Support\ImageOptimizer;
use App\Models\Tag;
use App\Support\DataTableOrder;
use App\Support\PesanFormAdmin;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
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
            'tags' => $this->aturanTags(),
        ], PesanFormAdmin::gambar());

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
        $article->tags()->sync($this->idTag($validatedData['tags'] ?? null));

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
        $date = str_replace([' ', '-', ':'], '', date('Y-m-d', time()));
        $validatedData = $request->validate([
            'title' => 'required|string|max:255',
            'content' => 'required',
            'created_at' => 'required',
            'image' => 'image|mimes:jpeg,png,jpg,gif|max:2048',
            'meta_title' => 'nullable|string|max:60',
            'meta_description' => 'nullable|string|max:160',
            'image_alt' => 'nullable|string|max:255',
            'tags' => $this->aturanTags(),
        ], PesanFormAdmin::gambar());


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
        $article->update(Arr::except($validatedData, ['tags']));

        // Tag disinkronkan setelah validasi lolos, juga saat dikosongkan (semua tag dilepas dari artikel).
        // Bila form tidak mengirim field tags sama sekali, tag yang ada dibiarkan.
        if (array_key_exists('tags', $validatedData)) {
            $article->tags()->sync($this->idTag($validatedData['tags']));
        }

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

    /**
     * Aturan input tags (dipisah koma): teks bebas, tiap tag maksimal 255 karakter (panjang kolom tags.name).
     *
     * @return array<int, mixed>
     */
    private function aturanTags(): array
    {
        return ['nullable', 'string', 'max:5000', function (string $attribute, mixed $value, \Closure $fail) {
            foreach ($this->daftarTag(is_string($value) ? $value : null) as $nama) {
                if (mb_strlen($nama) > 255) {
                    $fail('Setiap tag maksimal 255 karakter.');

                    return;
                }
            }
        }];
    }

    /**
     * Nama tag dari input "a, b, c": dipotong spasi, entri kosong dibuang, nama kembar disatukan.
     *
     * @return array<int, string>
     */
    private function daftarTag(?string $input): array
    {
        return collect(explode(',', (string) $input))
            ->map(fn (string $nama) => trim($nama))
            ->filter(fn (string $nama) => $nama !== '')
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Id tag untuk disinkronkan ke artikel; tag yang belum ada dibuat. Input kosong menghasilkan daftar
     * kosong, sehingga sync() melepas semua tag.
     *
     * @return array<int, int>
     */
    private function idTag(?string $input): array
    {
        return collect($this->daftarTag($input))
            ->map(fn (string $nama) => Tag::firstOrCreate(['name' => $nama])->id)
            ->unique()
            ->values()
            ->all();
    }
}
