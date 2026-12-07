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
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;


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
        // Dikunci per type agar view tidak bergantung pada urutan/jumlah baris
        $datas = BuktiPersyaratan::where('user_id', auth()->user()->id)->get()->keyBy('type');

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

    /**
     * Jenis berkas persyaratan yang sah (sama dengan koleksi $inputs di buktiPersyaratan()).
     */
    private const TYPE_BUKTI_PERSYARATAN = ['ijazah', 'sk_kerja', 'ktp', 'foto', 'cv'];

    public function buktiPersyaratanStore(Request $request)
    {
        $this->simpanBuktiPersyaratan($request);

        return redirect('dashboard')->with('success', 'Data Anda berhasil di simpan');
    }

    public function buktiPersyaratanUpdate(Request $request)
    {
        $this->simpanBuktiPersyaratan($request);

        return redirect('dashboard')->with('success', 'Data Anda berhasil di update');
    }

    /**
     * Simpan/ganti berkas persyaratan milik user yang login (dipakai store & update).
     *
     * - 'type' wajib ada di whitelist (tidak pernah jadi nama folder dari input bebas).
     * - satu record per (user_id, type) via firstOrNew; tidak ada pencocokan lewat indeks.
     * - file disimpan lewat store() ke disk 'private' dengan nama acak (bukan nama asli klien).
     * - file lama dihapus hanya setelah file baru berhasil tersimpan.
     * - type tanpa file tetap dibuatkan record (path null) bila belum ada, sama seperti
     *   perilaku lama, agar halaman edit tetap menampilkan seluruh jenis berkas.
     */
    private function simpanBuktiPersyaratan(Request $request): void
    {
        $request->validate([
            'type' => 'required|array',
            'type.*' => ['required', 'string', 'distinct', Rule::in(self::TYPE_BUKTI_PERSYARATAN)],
            'file' => 'required|array',
            'file.*' => 'nullable|file|mimes:pdf,jpg,png|max:1024',
        ]);

        $userId = $request->user()->id;

        foreach ($request->input('type') as $i => $type) {
            $record = BuktiPersyaratan::firstOrNew(['user_id' => $userId, 'type' => $type]);
            $file = $request->file("file.$i");

            if ($file) {
                $pathBaru = $file->store('bukti_persyaratan/' . $type, 'private');

                if ($pathBaru === false) {
                    throw ValidationException::withMessages([
                        "file.$i" => 'Berkas gagal disimpan, silakan coba lagi.',
                    ]);
                }

                $pathLama = $record->path;
                $record->path = $pathBaru;
                $record->save();

                if ($pathLama && $pathLama !== $pathBaru) {
                    Storage::disk('private')->delete($pathLama);
                }
            } elseif (! $record->exists) {
                $record->path = null;
                $record->save();
            }
        }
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
            $schemas = Schema::with('unitKompetensis')->where('id', $id)->firstOrFail();
            return view('guest.show_sertifikasi', compact('schemas'));
        } else if ($data->status == 'daftar') {
            return redirect('dashboard')->with('success', 'anda sudah mendaftar sertifikasi tunggu konfirmasi dari admin');
        } else {
            $schemas = Schema::with('unitKompetensis')->where('id', $id)->firstOrFail();
            return view('guest.show_sertifikasi', compact('schemas'));
        }
    }

    public function daftarSertifikasi(Request $request)
    {
        $sertifikasi = $request->validate([
            'tujuan' => 'required|string|max:255',
            'schema_id' => ['required', 'integer', Rule::exists('schemas', 'id')->whereNull('deleted_at')],
        ]);

        // Ambil schema sesuai id yang dipilih (bukan schema pertama di tabel)
        $schema = Schema::findOrFail($sertifikasi['schema_id']);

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
