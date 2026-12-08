<?php

namespace App\Http\Controllers;

use App\Models\Partner;
use App\Support\ImageOptimizer;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Storage;
use Yajra\DataTables\DataTables;

class PartnerController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        if ($request->ajax()) {
            $data = Partner::latest()->get();

            return DataTables::of($data)
                ->addIndexColumn()
                ->addColumn('action', function ($row) {
                    $editUrl = route('admin.partner.edit', $row->id);

                    return '
                        <a href="'.$editUrl.'" class="btn btn-sm btn-warning">
                            <i class="bi bi-pencil"></i>
                        </a>
                        <button onclick="deletePartner('.$row->id.')"
                            class="btn btn-sm btn-danger">
                            <i class="bi bi-trash"></i>
                        </button>
                    ';
                })
                ->rawColumns(['action'])
                ->make(true);
        }

        return view('partner.index');
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        return view('partner.add_partner');
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $request->validate([
            'title'   => 'required',
            'image'   => 'required|image|mimes:jpeg,png,jpg,gif,webp|max:2048',
            'content' => 'required'
        ]);

        $image = $request->file('image');
        $imageName = time() . '_' . $image->hashName();
        $destination = public_path('image/partner');
        if (!is_dir($destination)) {
            mkdir($destination, 0755, true);
        }
        $image->move($destination, $imageName);
        ImageOptimizer::optimizeAfterResponse($destination . '/' . $imageName, 640);

        Partner::create([
            'title'   => $request->title,
            'image'   => $imageName,
            'content' => $request->content,
        ]);

        return redirect()->route('admin.partner.index')->with('success', 'Partner berhasil ditambahkan');
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(Partner $partner)
    {
        return view('partner.edit_partner', compact('partner'));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, Partner $partner): RedirectResponse
    {
        $request->validate([
            'title'   => 'required',
            'image'   => 'sometimes|image|mimes:jpeg,png,jpg,gif,webp|max:2048',
            'content' => 'required'
        ]);

        if ($request->hasFile('image')) {
            if ($partner->image) {
                ImageOptimizer::forget(public_path('image/partner/' . $partner->image));
                @unlink(public_path('image/partner/' . $partner->image));
            }
            $image = $request->file('image');
            $imageName = time() . '_' . $image->hashName();
            $destination = public_path('image/partner');
            if (!is_dir($destination)) {
                mkdir($destination, 0755, true);
            }
            $image->move($destination, $imageName);
            ImageOptimizer::optimizeAfterResponse($destination . '/' . $imageName, 640);
            $partner->image = $imageName;
        }

        $partner->update([
            'title'   => $request->input('title'),
            'content' => $request->input('content'),
            'image'   => $partner->image ?? $partner->image
        ]);

        return redirect()->route('admin.partner.index')->with('success', 'Data Berhasil Diubah!');
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Partner $partner): RedirectResponse
    {
        if ($partner->image) {
            ImageOptimizer::forget(public_path('image/partner/' . $partner->image));
            @unlink(public_path('image/partner/' . $partner->image));
        }

        $partner->delete();

        return redirect()->back()->with('success', 'Partner berhasil dihapus');
    }
}
