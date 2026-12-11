<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Peserta;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class PesertaController extends Controller
{
    /**
     * Field yang diterima dari aplikasi LSP. Dipakai penuh untuk peserta baru; pada peserta yang
     * sudah ada hanya mengisi kolom yang masih kosong, karena datanya sudah milik web utama (nama
     * dan NIK tampil di sertifikat). Status dan program_id tidak pernah diterima dari LSP.
     * Kontrak bersama: tests/Fixtures/apl-peserta-CONTOH.json (file yang sama ada di repo LSP).
     */
    private const FIELD_LSP = [
        'nama', 'nik', 'email', 'telepon', 'tanggal_lahir', 'tempat_lahir', 'jenis_kelamin',
        'warga_negara', 'pendidikan', 'alamat', 'kode_pos', 'nama_sekolah', 'kode_skema',
    ];

    /**
     * Receive peserta data from APL (aplikasi LSP)
     * POST /api/peserta/from-apl
     */
    public function storeFromApl(Request $request)
    {
        try {
            // Batas panjang mengikuti kolom dan sama dengan pengirim di LSP.
            $validator = Validator::make($request->all(), [
                'user_id' => 'required|integer',
                'nama' => 'required|string|max:255',
                'nik' => 'nullable|string|max:255',
                'email' => 'nullable|email|max:255',
                'telepon' => 'nullable|string|max:255',
                'tanggal_lahir' => 'nullable|date',
                'tempat_lahir' => 'nullable|string|max:255',
                'jenis_kelamin' => 'nullable|in:L,P',
                'warga_negara' => 'nullable|string|max:255',
                'pendidikan' => 'nullable|string|max:255',
                'alamat' => 'required|string|max:255',
                'kode_pos' => 'nullable|string|max:255',
                'nama_sekolah' => 'nullable|string|max:255',
                'kode_skema' => 'nullable|string|max:255',
                'nama_skema' => 'nullable|string|max:255',
            ]);

            // T3: peserta dicari hanya dari kunci yang terisi, jadi salah satunya wajib ada.
            // Tanpa ini kunci kosong ikut dicocokkan dan mengambil peserta lain yang kuncinya juga kosong.
            $validator->after(function ($validator) use ($request) {
                if (! $request->filled('email') && ! $request->filled('nik')) {
                    $validator->errors()->add('email', 'Email atau NIK wajib diisi salah satu.');
                }
            });

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation failed',
                    'errors' => $validator->errors()
                ], 422);
            }

            // Check if peserta already exists (by email or NIK), hanya dari kunci yang terisi.
            $cocokEmail = $request->filled('email') ? Peserta::where('email', $request->email)->first() : null;
            $cocokNik = $request->filled('nik') ? Peserta::where('nik', $request->nik)->first() : null;

            // Pengganti aturan unique:pesertas,nik (yang menolak kiriman ulang NIK yang sama): NIK yang
            // sudah ada berarti peserta itu sendiri. Yang tetap ditolak hanya bila email dan NIK
            // menunjuk dua peserta berbeda, supaya NIK tidak berganda dan salah satu tidak tertimpa.
            if ($cocokEmail && $cocokNik && $cocokEmail->id !== $cocokNik->id) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation failed',
                    'errors' => ['nik' => ['NIK sudah terdaftar pada peserta lain dengan email berbeda.']],
                ], 422);
            }

            $peserta = $cocokNik ?? $cocokEmail;

            // Email bisa dipakai bersama dan NIK bisa salah ketik: kiriman yang tampaknya milik orang
            // lain ditolak, bukan digabungkan ke peserta yang sudah ada.
            if ($peserta && $galat = $this->galatBedaOrang($peserta, $request)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation failed',
                    'errors' => $galat,
                ], 422);
            }

            $data = collect($validator->validated())
                ->only(self::FIELD_LSP)
                ->filter(fn ($nilai) => $nilai !== null && $nilai !== '')
                ->all();

            if ($peserta) {
                // Hanya melengkapi yang kosong; isian yang sudah ada tidak pernah diganti.
                $peserta->update(array_filter(
                    $data,
                    fn (string $kolom) => $this->belumTerisi($peserta, $kolom),
                    ARRAY_FILTER_USE_KEY
                ));

                Log::info('Peserta updated from APL', [
                    'peserta_id' => $peserta->id,
                    'user_id' => $request->user_id
                ]);

                return $this->jawabPeserta($peserta, 'Peserta sudah ada; hanya isian kosong yang dilengkapi');
            }

            // Create new peserta
            $peserta = Peserta::create($data + ['status' => 'active']);

            Log::info('Peserta created from APL', [
                'peserta_id' => $peserta->id,
                'user_id' => $request->user_id
            ]);

            return $this->jawabPeserta($peserta, 'Peserta berhasil dibuat', 201);

        } catch (\Exception $e) {
            Log::error('Error storing peserta from APL', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Terjadi kesalahan pada server. Silakan coba lagi.'
            ], 500);
        }
    }

    /**
     * Galat bila kiriman tidak meyakinkan sebagai orang yang sama dengan peserta ini: NIK-nya
     * berbeda, atau namanya berbeda padahal NIK dan email tidak sama-sama cocok.
     *
     * @return array<string, list<string>>|null
     */
    private function galatBedaOrang(Peserta $peserta, Request $request): ?array
    {
        $nikLama = $this->nikPolos($peserta->nik);
        $nikBaru = $this->nikPolos($request->input('nik'));

        if ($nikLama !== '' && $nikBaru !== '' && $nikLama !== $nikBaru) {
            return ['nik' => ['NIK berbeda dengan peserta beremail sama di web utama.']];
        }

        $nikSama = $nikLama !== '' && $nikLama === $nikBaru;
        $emailSama = $request->filled('email')
            && strcasecmp(trim((string) $peserta->email), trim((string) $request->input('email'))) === 0;

        if (! ($nikSama && $emailSama) && $this->namaPolos($peserta->nama) !== $this->namaPolos($request->input('nama'))) {
            return ['nama' => ['Nama berbeda dengan peserta ber-NIK atau email sama di web utama.']];
        }

        return null;
    }

    /** NIK tanpa pemisah; isian asal seperti "-" menjadi kosong sehingga tidak menandai orang yang sama. */
    private function nikPolos(?string $nik): string
    {
        return (string) preg_replace('/[\s.\-]+/', '', (string) $nik);
    }

    /** Nama tanpa beda huruf besar, spasi, dan tanda baca. */
    private function namaPolos(?string $nama): string
    {
        return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower((string) $nama));
    }

    private function belumTerisi(Peserta $peserta, string $kolom): bool
    {
        $nilai = $peserta->getAttribute($kolom);

        // "-" adalah alamat sementara pada peserta yang dibuat dari LMS.
        return blank($nilai) || ($kolom === 'alamat' && trim((string) $nilai) === '-');
    }

    /**
     * Cek keberadaan peserta berdasarkan email.
     * GET /api/peserta/check-email
     */
    public function checkByEmail(Request $request)
    {
        $request->validate([
            'email' => 'required|email'
        ]);

        return $this->jawabCek(Peserta::where('email', $request->email)->first());
    }

    /**
     * Cek keberadaan peserta berdasarkan NIK.
     * GET /api/peserta/check-nik
     */
    public function checkByNik(Request $request)
    {
        $request->validate([
            'nik' => 'required|string'
        ]);

        return $this->jawabCek(Peserta::where('nik', $request->nik)->first());
    }

    private function jawabCek(?Peserta $peserta)
    {
        if (! $peserta) {
            return response()->json([
                'success' => false,
                'message' => 'Peserta tidak ditemukan',
                'exists' => false
            ], 404);
        }

        return $this->jawabPeserta($peserta, 'Peserta ditemukan');
    }

    /** Respons sengaja tanpa data pribadi: cukup identitas, keberadaan, dan status. */
    private function jawabPeserta(Peserta $peserta, string $pesan, int $kode = 200)
    {
        return response()->json([
            'success' => true,
            'message' => $pesan,
            'exists' => true,
            'peserta_id' => $peserta->id,
            'status' => $peserta->status,
        ], $kode);
    }
}
