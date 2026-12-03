<?php

namespace App\Http\Controllers;

use App\Models\Schema;
use App\Support\DataTableOrder;
use Illuminate\Http\Request;
use Illuminate\Support\HtmlString;

class SchemaController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        return view('schema.index');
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
            'judul' => 'required',
            'nomor' => 'required',
            'jenis' => 'required',
            'gelar_non_akademik' => 'nullable|string',
            'use_jpl' => 'nullable|boolean',
            'kode_sertifikat' => 'nullable|string|max:50',
            'nomor_sertifikat_start' => 'nullable|integer|min:1',
            'acuan_skkni' => 'nullable|string',
        ]);

        $validate['use_jpl'] = $request->has('use_jpl') ? 1 : 0;

        Schema::create($validate);
        return redirect()->back()->with('success', 'Schema berhasil ditambahkan');

    }

    /**
     * Display the specified resource.
     */
    public function show(Schema $schema)
    {
        //
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(Schema $schema)
    {
        return response()->json([
            'success' => true,
            'message' => 'Detail Data Post',
            'data' => $schema
        ]);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, Schema $schema)
    {
        $validate = $request->validate([
            'judul' => 'required',
            'nomor' => 'required',
            'jenis' => 'required',
            'gelar_non_akademik' => 'nullable|string',
            'use_jpl' => 'nullable|boolean',
            'kode_sertifikat' => 'nullable|string|max:50',
            'nomor_sertifikat_start' => 'nullable|integer|min:1',
            'acuan_skkni' => 'nullable|string',
        ]);

        $validate['use_jpl'] = $request->has('use_jpl') ? 1 : 0;

        $schema->update($validate);
        return redirect()->back()->with('success', 'Schema berhasil di update');
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Schema $schema)
    {
        $schema->delete();
        return redirect()->back()->with('success', 'Schema berhasil di hapus');
    }

    public function getSchema()
    {
        if (request()->ajax()) {
            $schemas = Schema::select('schemas.*');
            return datatables()->eloquent($schemas)
                ->addIndexColumn()
                ->blacklist(['DT_RowIndex'])
                ->order(function ($q) {
                    DataTableOrder::apply($q, [
                        'judul' => 'schemas.judul $1',
                        'nomor' => 'schemas.nomor $1',
                        'jenis' => 'schemas.jenis $1',
                    ], 'schemas.created_at desc, schemas.id desc'); // terbaru di atas
                })
                ->addColumn('action', function ($row) {
                    $button = ($row->status == 'active') ?
                        '<a href="javascript:void(0)" class="btn btn-sm icon btn-primary updateStatusBtn" data-id=' . $row->id . '><i class="bi bi-eye"></i></a>' :
                        '<a href="javascript:void(0)" class="btn btn-sm icon btn-secondary updateStatusBtn" data-id=' . $row->id . '><i class="bi bi-eye-slash"></i></a>';

                    $button .= '
                    <a href="javascript:void(0)" id="btn-edit-post" class="btn btn-sm icon btn-warning btn-edit" data-id=' . $row->id . '><i class="bi bi-pencil"></i></a>
                    <a href="" class="btn btn-sm icon btn-danger" onclick="deleteSchema(' . $row->id . ')"><i class="bi bi-trash"></i></a>
                    <a href="' . route('admin.unit-kompetensi.index', $row->id) . '" class="btn btn-sm icon btn-info">UK</a>
                    ';
                    return new HtmlString($button);
                })
                ->rawColumns(['image'])
                ->make(true);
        }
    }

    public function status(Schema $schema)
    {

        $newStatus = $schema->status == 'active' ? 'inactive' : 'active';
        $schema->update(['status' => $newStatus]);
        return response()->json(['message' => "Status updated to $newStatus"], 200);
    }
}
