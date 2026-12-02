<?php

namespace App\Http\Controllers;

use App\Models\UnitKompetensi;
use Illuminate\Http\Request;
use App\Models\Schema;

class UnitKompetensiController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index($schemaId)
    {
        $schema = Schema::findOrFail($schemaId);
        $units = UnitKompetensi::where('schema_id', $schemaId)->get();
        if (!$units) {
            return view('schema.unitKom');
        }
        return view('schema.unitKom', compact(['units','schema']));
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        //
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $validate = $request->validate([
            'kode' => 'required',
            'judul' => 'required',
            'judul_en' => 'nullable|string',
            'jpl' => 'nullable|integer',
            'jenis_standar' => 'required',
        ]);

        $validate['schema_id'] = $request->schema_id;
        UnitKompetensi::create($validate);

        return redirect()->back()->with('success', 'Unit Kompetensi berhasil ditambahkan');
    }

    /**
     * Display the specified resource.
     */
    public function show(UnitKompetensi $unitKompetensi)
    {
        //
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(UnitKompetensi $unitKompetensi)
    {
        return response()->json([
                'success' => true,
                'message' => 'Detail Data Unit Kompetensi',
                'data'    => $unitKompetensi
            ]);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, UnitKompetensi $unitKompetensi)
    {
        $validate = $request->validate([
            'kode' => 'required',
            'judul' => 'required',
            'judul_en' => 'nullable|string',
            'jpl' => 'nullable|integer',
            'jenis_standar' => 'required',
        ]);

        $unitKompetensi->update($validate);

        return redirect()->back()->with('success', 'Unit Kompetensi berhasil diupdate');
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(UnitKompetensi $unitKompetensi)
    {
        $unitKompetensi->delete();
        return redirect()->back()->with('success', 'Unit Kompetensi berhasil di hapus');
    }

    
}
