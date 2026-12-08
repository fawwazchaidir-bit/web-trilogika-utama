<?php

namespace App\Http\Controllers;


use App\Models\FbAds;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Yajra\DataTables\DataTables;

class FbAdsController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        $fbAds = FbAds::orderBy('created_at', 'desc');

        // Menggunakan DataTables untuk server-side processing
        if (request()->ajax()) {
            return DataTables::of($fbAds)
                ->addIndexColumn()
                ->addColumn('action', function ($row) {
                    return '
                        <a href="' . route('admin.fbAds.edit', $row->id) . '" class="btn btn-primary"><i class="bi bi-pencil"></i></a>
                        <a href="' . route('page.meta', ['link' => $row->link]) . '" class="btn btn-primary" target="_blank"><i class="bi bi-eye"></i></a>
                        <button type="button" onclick="deletePost(' . $row->id . ')" class="btn btn-danger"><i class="bi bi-trash"></i></button>
                    ';
                })
                ->addColumn('image', function ($row) {
                    return '<img src="' . e(asset('image/fbadds/' . $row->image)) . '" width="100" height="100" alt="Image">';
                })
                ->addColumn('pixels', function ($row) {
                    return $row->pixels; // Menampilkan pixel_id yang disimpan di kolom pixels
                })
                ->rawColumns(['action', 'image']) // pastikan kolom image dirender sebagai HTML
                ->make(true);
        }

        return view('fbAds.index');
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        return view('fbAds.create');
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $date = str_replace([' ', '-', ':'], '', date('Y-m-d_H:i:s', time()));

        // Validasi data yang diterima dari form
        $validatedData = $request->validate([
            'title' => 'required|string|max:255',
            'price' => 'required|numeric|min:0',
            'image' => 'required|image|mimes:jpeg,png,jpg,gif|max:2084',
            'link' => 'required|unique:fb_ads,link|string|max:255',
            'pixels' => 'bail|required|string|digits_between:5,20', // Pixel ID Meta: 5-20 digit angka
        ]);

        // Menyimpan gambar yang diupload
        if($request->hasFile('image')) {
            $file = $request->file('image');
            $fileName = $date . '_' . $file->hashName();
            $filePath = public_path() . '/image/fbadds/';
            $file->move($filePath, $fileName);
        }

        // Membuat record FbAd
        $fbAd = FbAds::create([
            'title' => $validatedData['title'],
            'price' => $validatedData['price'],
            'image' => $fileName,
            'link' => $validatedData['link'],
            'pixels' => $validatedData['pixels'], // Menyimpan pixel_id
        ]);

        return redirect()->route('admin.fbAds.index')->with('success', 'Iklan Facebook berhasil ditambahkan');
    }

    /**
     * Display the specified resource.
     */
    public function show(FbAds $fbAd)
    {
        // If there's a dedicated show view, render it. Otherwise redirect to edit as a fallback.
        if (view()->exists('fbAds.show')) {
            return view('fbAds.show', compact('fbAd'));
        }

        return redirect()->route('admin.fbAds.edit', $fbAd->id);
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(FbAds $fbAd)
    {
        return view('fbAds.edit', compact('fbAd'));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, FbAds $fbAd)
    {
        $date = str_replace([' ', '-', ':'], '', date('Y-m-d_H:i:s', time()));
        $fileName = $fbAd->image;
        // Validasi data yang diterima dari form
        $validatedData = $request->validate([
            'title' => 'required|string|max:255',
            'price' => 'required|numeric',
            'image' => 'nullable|image|mimes:jpeg,png,jpg,gif|max:1024',
            'link' => 'required|unique:fb_ads,link,' . $fbAd->id . '|string|max:255',
            'pixels' => 'bail|required|string|digits_between:5,20', // Pixel ID Meta: 5-20 digit angka
        ]);
        
        // dd(file_exists(public_path() . '/image/fbadds/' . $fbAd->image));
        // Jika ada gambar baru yang diupload
        if ($request->hasFile('image')) {
            // Menghapus gambar lama jika ada
            if (file_exists(public_path() . '/image/fbadds/' . $fbAd->image)) {
                unlink(public_path('image/fbadds/' . $fbAd->image));
            }

            // Menyimpan gambar baru
            $file = $request->file('image');
            $fileName = $date . '_' . $file->hashName();
            $filePath = public_path() . '/image/fbadds/';
            $file->move($filePath, $fileName);
        }

        // Memperbarui data FbAd
        $fbAd->update([
            'title' => $validatedData['title'],
            'price' => $validatedData['price'],
            'link' => $validatedData['link'],
            'pixels' => $validatedData['pixels'], // Memperbarui pixel_id
            'image' => $fileName,
        ]);

        return redirect()->route('admin.fbAds.index')->with('success', 'Iklan Facebook berhasil diperbarui');
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(FbAds $fbAd)
    {
        try {
            // Menghapus file gambar (disimpan di public/image/fbadds saat tambah/ubah). basename() menutup
            // kemungkinan path traversal bila kolom image berisi path, dan is_file() mencegah unlink folder
            // saat kolom image kosong.
            $gambar = $fbAd->image ? public_path('image/fbadds/' . basename($fbAd->image)) : null;
            if ($gambar && is_file($gambar)) {
                unlink($gambar);
            }

            // Menghapus record FbAd
            $fbAd->delete();

            // Mengembalikan response dengan status sukses
            return response()->json(['status' => 'success', 'message' => 'Iklan Facebook berhasil dihapus']);
        } catch (\Exception $e) {
            // Menangani error jika ada masalah
            return response()->json(['status' => 'error', 'message' => 'Terjadi kesalahan saat menghapus data']);
        }
    }
}
