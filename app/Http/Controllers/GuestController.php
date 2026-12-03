<?php

namespace App\Http\Controllers;

use App\Http\Requests\FormAppRequest;
use App\Models\BuktiPersyaratan;
use App\Models\DataPekerjaan;
use App\Models\DataSertifikasi;
use App\Models\District;
use App\Models\Province;
use App\Models\Regency;
use App\Models\Schema;
use App\Models\UserData;
use App\Models\Village;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;


class GuestController extends Controller
{

    public function index()
    {
        return view('guest.apl_01.index');
    }
    public function formApp()
    {
        $userData = UserData::where('user_id', auth()->user()->id)->first();
        $dataPekerjaan = DataPekerjaan::where('user_id', auth()->user()->id)->first();
        $provinces = Province::pluck('name', 'id');
        if ($userData) {
            $regencies = Regency::where('province_id', $userData->provinsi)->pluck('name', 'id');
            $districts = District::where('regency_id', $userData->kabupaten)->pluck('name', 'id');
            $villages = Village::where('district_id', $userData->kecamatan)->pluck('name', 'id');
            return view('guest.form_app_edit', compact(['userData', 'dataPekerjaan', 'provinces', 'regencies', 'districts', 'villages']));
        } else {
            return view('guest.form_app', compact('provinces'));
        }
    }

    public function formAppStore(FormAppRequest $request)
    {
        $userId = $request->user()->id;

        UserData::create($request->pribadi() + ['user_id' => $userId]);
        DataPekerjaan::create($request->pekerjaan() + ['user_id' => $userId]);

        return redirect('dashboard')->with('success', 'Data anda berhasil di simpan');
    }

    /**
     * Update data APL-01 milik user yang sedang login.
     * Sengaja tidak menerima ID dari URL agar user tidak bisa mengubah
     * data orang lain (IDOR).
     */
    public function formAppUpdate(FormAppRequest $request)
    {
        $userId = $request->user()->id;

        UserData::where('user_id', $userId)->firstOrFail()
            ->update($request->pribadi());

        DataPekerjaan::updateOrCreate(
            ['user_id' => $userId],
            $request->pekerjaan()
        );

        return redirect('dashboard')->with('success', 'Data Anda berhasil di update');
    }

    public function buktiPersyaratan()
    {
        $datas = BuktiPersyaratan::where('user_id', auth()->user()->id)->get();

        $inputs = collect(
            [
                [
                    'type' => 'ijazah',
                    'name' => 'ijazah',
                    'label' => 'Ijazah',
                    'description' => 'File Maksimal 1 MB format pdf',
                ],
                [
                    'type' => 'sk_kerja',
                    'name' => 'sk_kerja',
                    'label' => 'Surat Pengalaman Kerja',
                    'description' => 'File Maksimal 1 MB format pdf',
                ],
                [
                    'type' => 'ktp',
                    'name' => 'ktp',
                    'label' => 'KTP',
                    'description' => 'File Maksimal 1 MB format pdf',
                ],
                [
                    'type' => 'foto',
                    'name' => 'foto',
                    'label' => 'Pas Foto 3x4',
                    'description' => 'File Maksimal 1 MB format pdf',
                ],
                [
                    'type' => 'cv',
                    'name' => 'cv',
                    'label' => 'Curiculum Vitae ',
                    'description' => 'File Maksimal 1 MB format pdf',
                ],
            ]
        )->map(function ($item) {
            return (object) $item;
        });

        if ($datas->count() > 0) {
            return view('guest.bukti_persyaratan_edit', compact(['datas', 'inputs']));
        } else {
            return view('guest.bukti_persyaratan', compact('inputs'));
        }
    }

    public function buktiPersyaratanStore(Request $request)
    {
        $request->validate([
            'type' => 'required|array',
            'type.*' => 'required|string',
            'file' => 'required|array',
            'file.*' => 'mimes:pdf,jpg,png|max:1024',
        ]);

        $files = $request->file;
        $types = $request->type;
        // dd($files);
        foreach ($types as $key => $type) {
            if (isset($files[$key])) {
                $file = $files[$key];
                $fileName = Carbon::now()->format('YmdHis') . '_' . $files[$key]->hashName();
                $path = Storage::disk('private')->putFileAs('bukti_persyaratan/' . $type, $file, $fileName);
                BuktiPersyaratan::create([
                    'user_id' => auth()->user()->id,
                    'path' => $path,
                    'type' => $type,
                ]);
            } else {
                BuktiPersyaratan::create([
                    'user_id' => auth()->user()->id,
                    'path' => null,
                    'type' => $type,
                ]);
            }
        }
        return redirect('dashboard')->with('success', 'Data Anda berhasil di simpan');
    }

    public function buktiPersyaratanUpdate(Request $request)
    {
        $buktiPersyaratan = BuktiPersyaratan::where('user_id', auth()->user()->id)->get();
        // dd($buktiPersyaratan);
        $request->validate([
            'type' => 'required|array',
            'type.*' => 'required|string',
            'file' => 'required|array',
            'file.*' => 'mimes:pdf,jpg,png|max:1024',
        ]);
        $files = $request->file;
        $types = $request->type;
        foreach ($types as $key => $type) {
            if (isset($files[$key])) {
                $file = $files[$key];
                $fileExist = $buktiPersyaratan[$key]->path ?? 'null';
                if (Storage::disk('private')->exists($fileExist)) {
                    Storage::disk('private')->delete($buktiPersyaratan[$key]->path);
                }
                $fileName = Carbon::now()->format('YmdHis') . '_' . $files[$key]->hashName();
                $path = Storage::disk('private')->putFileAs('bukti_persyaratan/' . $type, $file, $fileName);

                if ($buktiPersyaratan[$key]->path == null) {
                    $path = Storage::disk('private')->putFileAs('bukti_persyaratan/' . $type, $file, $fileName);
                    BuktiPersyaratan::where('user_id', auth()->user()->id)
                        ->where('type', $type)
                        ->update([
                            'path' => $path,
                        ]);
                } else {
                    BuktiPersyaratan::where('user_id', auth()->user()->id)
                        ->where('type', $type)
                        ->update([
                            'path' => $path,
                        ]);
                }
            }
        }
        return redirect('dashboard')->with('success', 'Data Anda berhasil di update');
    }

    public function allSertifikasi()
    {
        $schemas = Schema::all();
        return view('guest.daftar_sertifikasi', compact('schemas'));
    }

    public function showSertifikasi($id)
    {
        $data = DataSertifikasi::where('user_id', auth()->user()->id)->first();
        // dd($data);
        if ($data == null) {
            $schemas = Schema::with('unitKompetensis')->where('id', $id)->first();
            return view('guest.show_sertifikasi', compact('schemas'));
        } else if ($data->status == 'daftar') {
            return redirect('dashboard')->with('success', 'anda sudah mendaftar sertifikasi tunggu konfirmasi dari admin');
        } else {
            $schemas = Schema::with('unitKompetensis')->where('id', $id)->first();
            return view('guest.show_sertifikasi', compact('schemas'));
        }
    }

    public function daftarSertifikasi(Request $request)
    {
        $sertifikasi = $request->validate([
            'tujuan' => 'required',
        ]);

        $sertifikasi['schema_id'] = $request->schema_id;

        $schema = Schema::findOrFail($request->schema_id)->first();
        // dd($sertifikasi);
        // Pemilik & status ditentukan server (bukan $fillable), jadi forceFill.
        $dataSertifikasi = new DataSertifikasi($sertifikasi);
        $dataSertifikasi->forceFill([
            'user_id' => auth()->user()->id,
            'status' => 'daftar',
        ])->save();
        return redirect('dashboard')->with('success', 'berhasil mendaftar sertifikasi ' . $schema->judul);
    }


}
