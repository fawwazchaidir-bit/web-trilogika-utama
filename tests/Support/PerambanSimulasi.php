<?php

namespace Tests\Support;

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Peramban tiruan untuk menguji alur login NYATA (POST /login, bukan actingAs).
 *
 * Mengapa perlu: actingAs() melewati login dan menyuntikkan user langsung ke guard, sehingga tes tidak melihat
 * hash password di sesi, cookie "remember", maupun perilaku middleware auth.session. Padahal bug "admin ter-logout
 * setelah ganti password" hanya muncul di alur nyata. Kelas ini menyimpan cookie per peramban (jadi dua instance =
 * dua perangkat dengan sesi terpisah) dan menganggap tiap request sebagai proses PHP baru: guard auth dan store
 * sesi di memori dibuang, sehingga satu-satunya yang menghubungkan request adalah cookie, persis seperti produksi.
 *
 * Wajib memanggil siapkanSesiFile() di beforeEach: driver sesi bawaan tes ("array") hanya hidup di memori,
 * sedangkan di sini sesi harus bertahan antar request walau store-nya dibuang.
 */
class PerambanSimulasi
{
    /** @var array<string, string> nilai cookie apa adanya dari Set-Cookie (sudah terenkripsi) */
    private array $cookies = [];

    public function __construct(private readonly TestCase $uji) {}

    /** Pindahkan sesi ke file di folder sementara; kembalikan foldernya supaya bisa dibersihkan. */
    public static function siapkanSesiFile(): string
    {
        $folder = sys_get_temp_dir().'/sesi-uji-'.bin2hex(random_bytes(6));
        mkdir($folder, 0777, true);
        config(['session.driver' => 'file', 'session.files' => $folder]);

        return $folder;
    }

    public static function bersihkanSesiFile(string $folder): void
    {
        foreach (glob($folder.'/*') ?: [] as $berkas) {
            @unlink($berkas);
        }
        @rmdir($folder);
    }

    public function kirim(string $metode, string $uri, array $data = [], ?string $dari = null): TestResponse
    {
        // Request baru = proses baru: tanpa ini guard menyimpan user dari request sebelumnya dan tes jadi palsu.
        // Singleton yang menyimpan store sesi juga harus dibuang: guard auth dan redirector mengambil store dari
        // container (bukan dari manager). Tanpa ini guard membaca isi sesi request sebelumnya (user "masuk" tanpa
        // cookie) dan flash error/status redirect jatuh ke store lama sehingga tidak pernah sampai ke sesi.
        Auth::forgetGuards();
        app('session')->forgetDrivers();
        app()->forgetInstance('session.store');
        app()->forgetInstance('redirect');
        // Cookie antrean (mis. cookie remember baru milik perangkat A) tidak boleh ikut terkirim ke perangkat B.
        app('cookie')->flushQueuedCookies();

        $server = $dari ? ['HTTP_REFERER' => url($dari)] : [];
        $respons = $this->uji->call($metode, $uri, $data, $this->cookies, [], $server);
        $this->simpanCookie($respons);

        return $respons;
    }

    public function get(string $uri): TestResponse
    {
        return $this->kirim('GET', $uri);
    }

    public function put(string $uri, array $data, ?string $dari = null): TestResponse
    {
        return $this->kirim('PUT', $uri, $data, $dari);
    }

    public function post(string $uri, array $data = []): TestResponse
    {
        return $this->kirim('POST', $uri, $data);
    }

    /**
     * Login lewat form SAJA, tanpa membuka halaman apa pun sesudahnya (tidak mengikuti redirect). Meniru perangkat
     * yang sudah login tetapi belum pernah menyentuh halaman terproteksi: dulu hash password belum ada di sesinya.
     */
    public function loginSaja(User $user, bool $ingat = false, string $password = 'password'): TestResponse
    {
        $login = $this->post('/login', array_filter([
            'email' => $user->email,
            'password' => $password,
            'remember' => $ingat ? 'on' : null,
        ]));
        $login->assertSessionHasNoErrors();

        return $login;
    }

    /** Login lewat form, lalu satu request ke $halaman supaya auth.session menyimpan hash password di sesi ini. */
    public function masuk(User $user, string $halaman, bool $ingat = false, string $password = 'password'): static
    {
        $this->loginSaja($user, $ingat, $password);

        $this->get($halaman)->assertOk();

        return $this;
    }

    /** Sesi kedaluwarsa di server/peramban ditutup, tetapi cookie "remember" (jika ada) tetap dibawa. */
    public function sesiBerakhir(): static
    {
        unset($this->cookies[config('session.cookie')]);

        return $this;
    }

    public function punyaCookieIngat(): bool
    {
        return isset($this->cookies[$this->namaCookieIngat()]);
    }

    public function cookieIngat(): ?string
    {
        return $this->cookies[$this->namaCookieIngat()] ?? null;
    }

    private function namaCookieIngat(): string
    {
        return Auth::guard('web')->getRecallerName();
    }

    private function simpanCookie(TestResponse $respons): void
    {
        foreach ($respons->baseResponse->headers->getCookies() as $cookie) {
            $kedaluwarsa = $cookie->getExpiresTime() !== 0 && $cookie->getExpiresTime() < time();

            if ($kedaluwarsa || $cookie->getValue() === null || $cookie->getValue() === '') {
                unset($this->cookies[$cookie->getName()]);

                continue;
            }

            $this->cookies[$cookie->getName()] = $cookie->getValue();
        }
    }
}
