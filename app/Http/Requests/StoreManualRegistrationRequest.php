<?php

namespace App\Http\Requests;

use App\Models\PembayaranPesanan;
use App\Services\Payment\PembayaranService;
use Illuminate\Validation\Rule;

/**
 * Validasi form "Tambah Pendaftar Manual" (POST admin.pesan-program.store): peserta yang membayar langsung di kantor atau
 * lokasi dan diinput admin. Data peserta diturunkan dari aturan form publik (StoreRegistrationRequest), dengan label dan
 * pesan Indonesia yang sama, dengan perbedaan:
 *  - email: email:rfc TANPA dns. Input di lokasi bisa offline dan admin bertanggung jawab atas isiannya;
 *  - jenis kelamin dan pendidikan dibatasi ke pilihan (select) yang sama dengan form publik;
 *  - tidak ada payment_method (tidak ada channel Midtrans) maupun field "harga" publik; diganti jenis_bayar.
 *
 * Harga, biaya admin, status, dan hasil promo TIDAK divalidasi di sini; semuanya dihitung server (PricingService dan
 * CreateManualRegistration). Isian pembayaran (metode, tanggal bayar, kwitansi, bukti) hanya dipakai bila status_bayar =
 * sudah; pada "belum" semuanya diabaikan karena belum ada pembayaran yang dicatat.
 *
 * Harga khusus (nego) hanya untuk super-admin: admin biasa yang mengirim harga_khusus mendapat 403, bukan sekadar
 * diabaikan, supaya percobaan menembus form tidak lolos diam-diam.
 */
class StoreManualRegistrationRequest extends StoreRegistrationRequest
{
    /** Pilihan jenis kelamin, sama dengan radio di form publik (nilai => label). */
    public const JENIS_KELAMIN = ['L' => 'Laki-laki', 'P' => 'Perempuan'];

    /** Pilihan pendidikan terakhir, sama dengan select di form publik. */
    public const PENDIDIKAN = ['SD', 'SMP', 'SMA/Sederajat', 'D1', 'D2', 'D3', 'D4', 'S1', 'S2', 'S3'];

    public const JENIS_BAYAR = ['FULL', 'DP'];

    public const STATUS_BAYAR = ['sudah', 'belum'];

    public function authorize(): bool
    {
        $user = $this->user();

        if ($user === null || ! $user->hasAnyRole(['admin', 'super-admin'])) {
            return false;
        }

        // Harga khusus: hanya super-admin (403 untuk admin biasa).
        return ! $this->filled('harga_khusus') || $user->hasRole('super-admin');
    }

    /**
     * Admin mengetik harga khusus seperti "1.500.000" atau "Rp 1.500.000"; titik di sini pemisah ribuan (format Indonesia).
     * Bentuk lain dibiarkan apa adanya dan ditolak aturan integer.
     */
    protected function prepareForValidation(): void
    {
        $harga = $this->input('harga_khusus');

        if (is_string($harga) && preg_match('/^\s*(?:Rp\.?\s*)?(\d{1,3}(?:\.\d{3})+|\d+)\s*$/i', $harga, $m) === 1) {
            $this->merge(['harga_khusus' => str_replace('.', '', $m[1])]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $peserta = array_diff_key(parent::rules(), array_flip(['harga', 'payment_method']));

        $peserta['email'] = 'required|email:rfc|max:255';
        $peserta['jenis_kelamin'] = ['required', Rule::in(array_keys(self::JENIS_KELAMIN))];
        $peserta['pendidikan'] = ['required', Rule::in(self::PENDIDIKAN)];

        // Tipe diperiksa sebelum exists/dipakai: tanpa ini parameter bertipe array (id_program[], promo_code[]) lolos
        // validasi lalu memicu 500 di action (Array to string conversion / Program::find(array) mengembalikan Collection).
        // Hanya request manual; request publik tidak diubah.
        $peserta['id_program'] = ['required', 'integer', 'exists:programs,id'];
        $peserta['program_schedule_id'] = ['required', 'integer', 'exists:program_schedules,id'];

        return $peserta + [
            'promo_code' => ['nullable', 'string', 'max:255'],
            'promo_code_id' => ['nullable', 'integer'],
            'referral_code_id' => ['nullable', 'integer'],
            'jenis_bayar' => ['required', Rule::in(self::JENIS_BAYAR)],
            'status_bayar' => ['required', Rule::in(self::STATUS_BAYAR)],
            'metode_bayar_manual' => ['required_if:status_bayar,sudah', 'nullable', 'string', Rule::in(PembayaranPesanan::METODE_MANUAL)],
            // Jam 12:00 WIB ditetapkan PembayaranService (tidak bergeser hari di laporan); di sini hanya tanggalnya.
            'tanggal_bayar' => ['required_if:status_bayar,sudah', 'nullable', 'date_format:Y-m-d', 'before_or_equal:today', 'after:'.now()->subYear()->toDateString()],
            'no_kwitansi' => ['nullable', 'string', 'max:100'],
            'catatan_admin' => ['nullable', 'string', 'max:2000'],
            // Tipe diperiksa dari ISI berkas (mimes), bukan nama berkas; .php dan .svg ditolak. Batas sama dengan service.
            'bukti_bayar' => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:'.PembayaranService::MAKS_BUKTI_KB],
            'harga_khusus' => ['nullable', 'integer', 'min:0', 'max:999999999999'],
            'alasan_harga_khusus' => ['required_with:harga_khusus', 'nullable', 'string', 'max:255'],
            'konfirmasi_duplikat' => ['nullable', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return parent::messages() + [
            'jenis_kelamin.in' => 'Jenis Kelamin tidak valid. Pilih Laki-laki atau Perempuan.',
            'pendidikan.in' => 'Pendidikan Terakhir tidak valid. Pilih salah satu dari daftar.',
            'id_program.integer' => 'Program tidak valid.',
            'program_schedule_id.integer' => 'Jadwal tidak valid.',
            'promo_code.string' => 'Kode promo atau referral tidak valid.',
            'promo_code.max' => 'Kode promo atau referral maksimal :max karakter.',
            'promo_code_id.integer' => 'Kode promo tidak valid, silakan terapkan ulang.',
            'referral_code_id.integer' => 'Kode referral tidak valid, silakan terapkan ulang.',
            'jenis_bayar.required' => 'Jenis pembayaran wajib dipilih.',
            'jenis_bayar.in' => 'Jenis pembayaran tidak valid (Full atau DP).',
            'status_bayar.required' => 'Status pembayaran wajib dipilih.',
            'status_bayar.in' => 'Status pembayaran tidak valid (sudah bayar atau belum bayar).',
            'metode_bayar_manual.required_if' => 'Metode pembayaran wajib dipilih untuk pendaftar yang sudah bayar.',
            'metode_bayar_manual.in' => 'Metode pembayaran tidak valid (tunai, transfer langsung, EDC, atau lainnya).',
            'tanggal_bayar.required_if' => 'Tanggal bayar wajib diisi untuk pendaftar yang sudah bayar.',
            'tanggal_bayar.date_format' => 'Tanggal bayar tidak valid. Pilih tanggal dari kalender atau tulis dengan format tahun-bulan-tanggal (contoh: 2026-12-31).',
            'tanggal_bayar.before_or_equal' => 'Tanggal bayar tidak boleh di masa depan.',
            'tanggal_bayar.after' => 'Tanggal bayar tidak boleh lebih dari 1 tahun yang lalu.',
            'no_kwitansi.max' => 'Nomor kwitansi maksimal 100 karakter.',
            'catatan_admin.max' => 'Catatan maksimal 2000 karakter.',
            'bukti_bayar.file' => 'Bukti pembayaran harus berupa berkas.',
            'bukti_bayar.mimes' => 'Bukti pembayaran harus berupa berkas JPG, PNG, atau PDF.',
            'bukti_bayar.max' => 'Bukti pembayaran maksimal '.(PembayaranService::MAKS_BUKTI_KB / 1024).' MB.',
            'bukti_bayar.uploaded' => 'Bukti pembayaran gagal diunggah. Pastikan ukurannya maksimal '.(PembayaranService::MAKS_BUKTI_KB / 1024).' MB.',
            'harga_khusus.integer' => 'Harga khusus harus berupa angka bulat tanpa desimal, mis. 1500000.',
            'harga_khusus.min' => 'Harga khusus tidak boleh negatif.',
            'harga_khusus.max' => 'Harga khusus terlalu besar.',
            'alasan_harga_khusus.required_with' => 'Alasan harga khusus wajib diisi.',
            'alasan_harga_khusus.max' => 'Alasan harga khusus maksimal 255 karakter.',
            'konfirmasi_duplikat.boolean' => 'Konfirmasi duplikat tidak valid.',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return parent::attributes() + [
            'jenis_bayar' => 'Jenis Pembayaran',
            'status_bayar' => 'Status Pembayaran',
            'metode_bayar_manual' => 'Metode Pembayaran',
            'tanggal_bayar' => 'Tanggal Bayar',
            'no_kwitansi' => 'No. Kwitansi',
            'catatan_admin' => 'Catatan',
            'bukti_bayar' => 'Bukti Pembayaran',
            'harga_khusus' => 'Harga Khusus',
            'alasan_harga_khusus' => 'Alasan Harga Khusus',
            'id_program' => 'Program',
            'program_schedule_id' => 'Jadwal',
        ];
    }

    /** Apakah admin menegaskan peserta ini memang boleh didaftarkan lagi walau emailnya sudah ada di jadwal yang sama. */
    public function konfirmasiDuplikat(): bool
    {
        return $this->boolean('konfirmasi_duplikat');
    }
}
