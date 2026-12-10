<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class LmsService
{
    /**
     * Kunci respons LMS yang tidak pernah boleh dibaca, disimpan, atau ditampilkan (tanpa membedakan huruf, di
     * kedalaman mana pun): LMS lama (sebelum 27 Feb 2026) mengirim password awal dalam teks polos lewat `credentials`.
     * Dibuang di sini, satu pintu untuk semua pemanggil, sebagai lapis pertahanan bila LMS masih mengirimnya.
     *
     * Sengaja lebar (cocok sebagai potongan nama kunci, bukan kata utuh): selain password/credentials juga bentuk
     * singkat atau berbahasa lain (pwd, pass, kata_sandi) dan rahasia lain (secret, token, api_key). Pemanggil hanya
     * butuh field seperti is_new_user, jadi kunci yang ikut terbuang tanpa sengaja tidak merugikan.
     */
    private const POLA_KUNCI_RAHASIA = '/pass|pwd|sandi|secret|token|credential|api[_-]?key/i';

    /** Batas panjang akhir (termasuk "...") pesan dari LMS yang dicatat di log atau diteruskan ke admin. */
    private const BATAS_PESAN = 200;

    protected $baseUrl;

    protected $apiKey;

    public function __construct()
    {
        // Pastikan URL tidak diakhiri dengan trailing slash
        $this->baseUrl = rtrim((string) config('services.lms.url'), '/');
        // Gunakan API Key untuk autentikasi server-to-server
        $this->apiKey = config('services.lms.api_key');
    }

    /**
     * Helper untuk membuat HTTP request dengan auth headers
     */
    protected function client()
    {
        // Timeout 15 detik: LMS yang lambat tidak boleh membuat klik enroll admin menggantung
        // sampai batas bawaan Laravel (30 detik) atau batas waktu PHP.
        return Http::timeout(15)->withHeaders([
            'X-API-KEY' => $this->apiKey,
            'Accept' => 'application/json',
        ]);
    }

    /**
     * Alamat halaman login LMS untuk dibagikan ke peserta (kartu info dan pesan "Copy Pesan untuk Peserta").
     *
     * Urutan: (1) LMS_LOGIN_URL bila terisi dan berupa URL http/https yang punya host, dipakai apa adanya (tanpa
     * garis miring akhir); (2) selain itu diturunkan dari LMS_API_URL menjadi {skema}://{host}[:port]/login, karena
     * halaman "/" LMS adalah landing page dan login ada di "/login". Nilai yang tidak lolos (kosong, tanpa skema atau
     * host, skema selain http/https seperti javascript:, berisi spasi/karakter kontrol/kutip, atau memuat user:password@)
     * dianggap kosong. Null bila keduanya kosong atau tidak valid.
     */
    public function loginUrl(): ?string
    {
        $diatur = $this->bagianUrlHttp(config('services.lms.login_url'));

        if ($diatur !== null) {
            // Garis miring akhir dibuang hanya bila URL tidak punya query/fragment (supaya "?next=/" tidak rusak)
            $url = trim((string) config('services.lms.login_url'));

            return preg_match('/[?#]/', $url) ? $url : rtrim($url, '/');
        }

        $asal = $this->bagianUrlHttp($this->baseUrl);

        if ($asal === null) {
            return null;
        }

        return $asal['scheme'].'://'.$asal['host'].(isset($asal['port']) ? ':'.$asal['port'] : '').'/login';
    }

    /**
     * Teks yang disalin admin untuk dikirim ke peserta lewat chat/email. TANPA password: LMS mengirim sendiri email
     * "Atur password"; peserta lama cukup memakai "Lupa password" di halaman login. Nama dan email berasal dari form
     * pendaftaran publik, jadi spasi/baris baru di dalamnya dipadatkan agar tidak bisa menyisipkan baris palsu.
     * Tanpa URL login, baris "Login di:" dihilangkan.
     */
    public static function pesanUntukPeserta(string $nama, string $email, ?string $urlLogin): string
    {
        $rapikan = fn (string $nilai): string => trim((string) preg_replace('/[\p{Cc}\p{Zl}\p{Zp}\s]+/u', ' ', $nilai));

        $baris = ['Halo '.$rapikan($nama).', akun LMS Trilogika Edutama Anda sudah aktif.'];

        if ($urlLogin) {
            $baris[] = 'Login di: '.$urlLogin;
        }

        $baris[] = 'Email: '.$rapikan($email);
        $baris[] = 'Bila belum punya password, cek email "Atur password" dari LMS, atau klik "Lupa password" di halaman login.';

        return implode("\n", $baris);
    }

    /**
     * Enroll user to LMS Course
     *
     * Hasil sukses: ['success' => true, 'data' => respons LMS TANPA kunci pembawa rahasia (lihat POLA_KUNCI_RAHASIA)].
     * Hasil gagal: ['success' => false, 'status' => int|null, 'message' => teks aman untuk admin,
     * 'retry_after' => detik|null, 'lms_message' => pesan LMS (hanya untuk 422)|null]. status null = timeout,
     * LMS tidak terjangkau, atau API key belum dikonfigurasi.
     *
     * @return array
     */
    public function enrollUser(array $userData)
    {
        try {
            if (empty($this->apiKey)) {
                Log::error('LMS Service: API Key not configured.');

                return $this->hasilGagalTanpaRespons('LMS Configuration Error');
            }

            // Kirim Request ke LMS
            $response = $this->client()->post($this->baseUrl.'/enroll', [
                'name' => $userData['name'],
                'email' => $userData['email'],
                'course_id' => $userData['lms_course_id'],
                'payment_ref' => $userData['payment_ref'] ?? null,
            ]);

            if ($response->successful()) {
                Log::info('LMS Enrollment Success: '.$userData['email']);

                return [
                    'success' => true,
                    'data' => $this->bersihkanRahasia($response->json()),
                ];
            }

            return $this->hasilGagal(
                $response,
                'LMS Enrollment Failed',
                'LMS menolak permintaan enroll. Silakan coba lagi atau hubungi developer.'
            );

        } catch (\Exception $e) {
            $this->catatPengecualian($e);

            return $this->hasilGagalTanpaRespons('Tidak dapat terhubung ke LMS. Silakan coba lagi nanti.');
        }
    }

    /**
     * Reset user password via LMS API. LMS hanya menjadwalkan email berisi tautan atur password; password tidak
     * pernah dikirim balik. Bentuk hasil sama dengan enrollUser().
     *
     * @return array
     */
    public function resetPassword(string $email)
    {
        try {
            if (empty($this->apiKey)) {
                Log::error('LMS Service: API Key not configured.');

                return $this->hasilGagalTanpaRespons('LMS Configuration Error');
            }

            $response = $this->client()->post($this->baseUrl.'/reset-password', [
                'email' => $email,
            ]);

            if ($response->successful()) {
                Log::info('LMS Reset Password Success: '.$email);

                return [
                    'success' => true,
                    'data' => $this->bersihkanRahasia($response->json()),
                ];
            }

            return $this->hasilGagal(
                $response,
                'LMS Reset Password Failed',
                'LMS menolak permintaan reset password. Silakan coba lagi atau hubungi developer.'
            );

        } catch (\Exception $e) {
            $this->catatPengecualian($e);

            return $this->hasilGagalTanpaRespons('Tidak dapat terhubung ke LMS. Silakan coba lagi nanti.');
        }
    }

    /**
     * Get list of courses from LMS
     */
    public function getCourses()
    {
        try {
            $response = $this->client()->get($this->baseUrl.'/courses');

            if ($response->successful()) {
                return $response->json();
            }

            return [];
        } catch (\Exception $e) {
            $this->catatPengecualian($e, 'getCourses');

            return [];
        }
    }

    /**
     * Buang kunci pembawa rahasia (POLA_KUNCI_RAHASIA) dari respons LMS di kedalaman mana pun (objek bersarang maupun daftar). Bukan
     * array (null, angka, teks) menjadi array kosong: pemanggil hanya membaca field bentuk-objek seperti is_new_user.
     */
    protected function bersihkanRahasia(mixed $data): array
    {
        if (! is_array($data)) {
            return [];
        }

        $bersih = [];

        foreach ($data as $kunci => $nilai) {
            if (is_string($kunci) && preg_match(self::POLA_KUNCI_RAHASIA, $kunci)) {
                continue;
            }

            $bersih[$kunci] = is_array($nilai) ? $this->bersihkanRahasia($nilai) : $nilai;
        }

        return $bersih;
    }

    /**
     * Hasil gagal dari respons HTTP non-2xx. Log memuat status; pesan LMS (dibatasi panjangnya) hanya untuk 422,
     * karena pesan itu memang dilihat admin. Pesan kode lain (401, 404, 429, 5xx) bisa berupa galat mentah yang
     * menyisipkan data akun atau SQL (mis. APP_DEBUG=true di LMS), jadi tidak dicatat. TIDAK PERNAH body mentah.
     * Pesan untuk admin tetap pesan umum, kecuali 422 yang membawa pesan LMS (berbahasa Indonesia menurut kontrak,
     * dirender admin lewat {{ }}) di kunci lms_message.
     */
    protected function hasilGagal(Response $response, string $labelLog, string $pesanUmum): array
    {
        $status = $response->status();
        $pesanLms = $this->pesanDariLms($response);

        Log::error($labelLog, ['status' => $status] + ($status === 422 ? ['message' => $pesanLms] : []));

        return [
            'success' => false,
            'status' => $status,
            'message' => $pesanUmum,
            'retry_after' => $this->bacaRetryAfter($response),
            'lms_message' => $status === 422 ? $pesanLms : null,
        ];
    }

    /** Hasil gagal tanpa respons HTTP: timeout, LMS tidak terjangkau, atau konfigurasi belum lengkap. */
    protected function hasilGagalTanpaRespons(string $pesan): array
    {
        return [
            'success' => false,
            'status' => null,
            'message' => $pesan,
            'retry_after' => null,
            'lms_message' => null,
        ];
    }

    /** Pesan teks dari JSON respons LMS, dipadatkan dan dibatasi panjangnya; null bila tidak ada. */
    protected function pesanDariLms(Response $response): ?string
    {
        $pesan = $response->json('message');

        if (! is_string($pesan)) {
            return null;
        }

        $pesan = trim((string) preg_replace('/[\p{C}\s]+/u', ' ', $pesan));

        if ($pesan === '') {
            return null;
        }

        // Panjang akhir (termasuk penanda "...") paling banyak BATAS_PESAN; pesan yang sudah muat tidak disentuh.
        // Ini satu-satunya tempat pemotongan; controller meneruskan nilainya apa adanya.
        return mb_strlen($pesan) > self::BATAS_PESAN
            ? rtrim(mb_substr($pesan, 0, self::BATAS_PESAN - 3)).'...'
            : $pesan;
    }

    /**
     * Detik tunggu dari LMS: kunci JSON retry_after dulu, bila tidak ada baru header Retry-After yang numerik
     * (bentuk tanggal HTTP diabaikan). Hanya bilangan hingga setahun; selain itu null.
     */
    protected function bacaRetryAfter(Response $response): ?int
    {
        $json = $response->json();
        $nilai = is_array($json) ? ($json['retry_after'] ?? data_get($json, 'data.retry_after')) : null;

        if (! is_numeric($nilai)) {
            $nilai = $response->header('Retry-After');
        }

        if (! is_numeric($nilai)) {
            return null;
        }

        $detik = (float) $nilai;

        return $detik > 0 && $detik <= 31536000 ? (int) ceil($detik) : null;
    }

    /**
     * Catat exception tanpa isi yang tak terduga: hanya nama kelasnya, dan pesan untuk gangguan koneksi/timeout
     * (pesan cURL berisi URL, bukan body). Pesan exception lain bisa memuat data permintaan/respons, termasuk password.
     */
    protected function catatPengecualian(\Exception $e, string $konteks = ''): void
    {
        $label = 'LMS Service'.($konteks !== '' ? ' '.$konteks : '').' Exception: '.get_class($e);

        Log::error($e instanceof ConnectionException ? $label.': '.Str::limit($e->getMessage(), 300) : $label);
    }

    /**
     * URL http/https yang valid (tanpa spasi, karakter kontrol, kutip, atau user:password@, dengan host), dipecah lewat
     * parse_url; null bila tidak memenuhi. Skema dikembalikan huruf kecil.
     *
     * @return array{scheme: string, host: string, port?: int}|null
     */
    protected function bagianUrlHttp(mixed $url): ?array
    {
        if (! is_string($url)) {
            return null;
        }

        $url = trim($url);

        if ($url === '' || preg_match('/[\s\p{C}"\'<>\\\\`]/u', $url)) {
            return null;
        }

        $bagian = parse_url($url);

        if (! is_array($bagian) || isset($bagian['user']) || isset($bagian['pass'])) {
            return null;
        }

        $skema = strtolower((string) ($bagian['scheme'] ?? ''));

        if (! in_array($skema, ['http', 'https'], true) || empty($bagian['host'])) {
            return null;
        }

        $hasil = ['scheme' => $skema, 'host' => $bagian['host']];

        if (isset($bagian['port'])) {
            $hasil['port'] = $bagian['port'];
        }

        return $hasil;
    }
}
