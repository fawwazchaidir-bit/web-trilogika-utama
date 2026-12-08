<?php

namespace App\Http\Controllers;

use App\Models\FbAds;
use App\Models\FbMessage;
use Illuminate\Http\Request;

/**
 * Landing page iklan Meta (Facebook) dan penyimpanan lead-nya.
 */
class MetaLeadController extends Controller
{
    public function show($link)
    {
        $data = FbAds::where('link', $link)->firstOrFail();

        // Kirim data ke view
        return view('layouts.meta.fb_ads', compact('data'));
    }

    public function store(Request $request)
    {
        // Validasi input
        $request->validate([
            'phone' => ['required', 'regex:/^\+?[0-9]{6,20}$/'],
            'fbads_id' => 'required|integer|exists:fb_ads,id',
            'name' => 'required|string|max:255',
            'institution' => 'nullable|string',
        ]);

        // Ambil data dari form
        $phone = $request->input('phone'); // Nomor telepon lengkap (dengan kode negara)

        // Simpan data ke database jika belum ada
        FbMessage::create([
            'fbads_id' => $request->input('fbads_id'),
            'name' => $request->input('name'),
            'no_tlp' => $phone, // Menyimpan nomor telepon lengkap dengan kode negara
            // Instansi opsional (kolom nullable sejak BL-8); '' tetap disimpan sebagai string kosong.
            'instansi' => (string) $request->input('institution', ''),
        ]);

        // Kembalikan tampilan sukses
        return response()->json([
            'message' => 'Data berhasil disimpan!',
            'success' => true,
        ]);
    }
}
