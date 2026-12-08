<?php

namespace App\Http\Controllers;

use App\Models\Portofolio;
use App\Support\ImageOptimizer;
use App\Support\DataTableOrder;
use App\Support\PesanFormAdmin;
use Illuminate\Http\Request;
use Illuminate\Support\HtmlString;

class PortofolioController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        //
        // $portofolios = Portofolio::orderBy('created_at','desc')->get();
        // return view('portofolio.index', compact('portofolios'));
        if (request()->ajax()) {
            $portofolios = Portofolio::select('portofolios.*');
            return datatables()->eloquent($portofolios)
            ->addIndexColumn()
            ->blacklist(['DT_RowIndex'])
            ->order(function ($q) {
                DataTableOrder::apply($q, [
                    'title' => 'portofolios.title $1',
                ], 'portofolios.created_at desc, portofolios.id desc'); // terbaru di atas
            })
                ->addColumn('image', function ($row) {
                    return '<img src="' . asset("image/portofolio/" . $row->image) . '" alt="Image" width="100" height="100">';
                })
                ->addColumn('action', function ($row) {
                    $button = '<a href="'.route('admin.portofolio.edit',$row->id).'" class="btn btn-sm btn-warning"><i class="bi bi-pencil"></i></a> 
                    <a href="" class="btn btn-sm btn-danger" onclick="deletePost('.$row->id.')"><i class="bi bi-trash"></i></a>
                    ';
                    return new HtmlString($button);
                })
                ->rawColumns(['image'])
                ->make(true);
        }
        return view('portofolio.index');
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        //
        return view('portofolio.add_portofolio');
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        //
        $date = str_replace([' ', '-', ':'], '', date('Y-m-d', time()));
// dd($request->all());
        $validatedData = $request->validate([
            'title' => 'required|string|max:255',
            'content' => 'required',
            'image' => 'required|image|mimes:jpeg,png,jpg,gif|max:2048',
            'meta_title' => 'nullable|string|max:60',
            'meta_description' => 'nullable|string|max:160',
            'image_alt' => 'nullable|string|max:255',
            'created_at' => 'nullable|date',
        ], PesanFormAdmin::gambar() + ['created_at.date' => 'Tanggal tidak valid.']);

        if ($request->hasFile('image')) {
            $file = $request->file('image');
            $fileName = $date . '_' . $file->hashName();
            $filePath = public_path() . '/image/portofolio/';
            $file->move($filePath, $fileName);
            ImageOptimizer::optimizeAfterResponse($filePath . $fileName);
        }

        Portofolio::create([
            'title' => $validatedData['title'],
            'content' => $validatedData['content'],
            'image' => $fileName,
            'meta_title' => $validatedData['meta_title'] ?? null,
            'meta_description' => $validatedData['meta_description'] ?? null,
            'image_alt' => $validatedData['image_alt'] ?? null,
            // Tanpa tanggal: pakai waktu sekarang. created_at NULL membuat portofolio tampil paling bawah
            // dan tanggalnya berubah mengikuti hari ini di halaman publik (R11).
            'created_at'=> $validatedData['created_at'] ?? now(),
        ]);

        return redirect()->route('admin.portofolio.index')->with('success', 'Portofolio berhasil ditambahkan');
    }

    /**
     * Display the specified resource.
     */
    public function show(Portofolio $portofolio)
    {
        //
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(Portofolio $portofolio)
    {
        //
        // dd($portofolio);
        return view('portofolio.edit_portofolio', compact('portofolio'));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, Portofolio $portofolio)
    {
        $date = str_replace([' ', '-', ':'], '', date('Y-m-d', time()));
        $validatedData = $request->validate([
            'title' => 'required|string|max:255',
            'content' => 'required',
            'image' => 'image|mimes:jpeg,png,jpg,gif|max:2048',
            'meta_title' => 'nullable|string|max:60',
            'meta_description' => 'nullable|string|max:160',
            'image_alt' => 'nullable|string|max:255',
            'created_at' => 'nullable|date',
        ], PesanFormAdmin::gambar() + ['created_at.date' => 'Tanggal tidak valid.']);

        if ($request->hasFile('image')) {
            $image = $request->file('image');
            // Cek & hapus di folder yang SAMA (sebelumnya cek di image/program,
            // hapus di image/portofolio, sehingga gambar lama tidak pernah terhapus).
            if ($portofolio->image && is_file(public_path('image/portofolio/' . $portofolio->image))) {
                ImageOptimizer::forget(public_path('image/portofolio/' . $portofolio->image));
                unlink(public_path('image/portofolio/' . $portofolio->image));
            }
            $newImage = $date . '_' . $image->hashName();
            $image->move(public_path('image/portofolio'), $newImage);
            ImageOptimizer::optimizeAfterResponse(public_path('image/portofolio/' . $newImage));
            $validatedData['image'] = $newImage;
        } else {
            $validatedData['image'] = $portofolio->image;
        }

        $portofolio->slug = null;
        // Tanggal dikosongkan: pertahankan tanggal yang ada (atau sekarang bila datanya lama dan NULL), jangan NULL.
        $validatedData['created_at'] = $validatedData['created_at'] ?? $portofolio->created_at ?? now();
        $portofolio->update($validatedData);
        return redirect()->route('admin.portofolio.index')->with('success', 'Portofolio berhasil diperbarui');
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Portofolio $portofolio)
    {
        if ($portofolio->image && is_file(public_path('image/portofolio/' . $portofolio->image))) {
            ImageOptimizer::forget(public_path('image/portofolio/' . $portofolio->image));
            unlink(public_path('image/portofolio/' . $portofolio->image));
        }
        $portofolio->delete();
        return redirect()->back()->with('success', 'Portofolio berhasil dihapus');
    }
}
