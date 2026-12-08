<?php

namespace App\Support;

use Illuminate\Support\Facades\Hash;
use Throwable;

/**
 * Daftar password bawaan LAMA yang dulu tertulis di UserSeeder (kini sudah publik di
 * riwayat git, jadi dianggap bocor). Disimpan hanya untuk dicocokkan; BUKAN rahasia
 * dan tidak boleh dipakai lagi sebagai password.
 */
final class LeakedDefaultPasswords
{
    /** @var array<int, string> */
    private const PASSWORDS = [
        'Superpasswd3logi',
        'passwd3logi',
        'password',
    ];

    /**
     * Password yang sangat umum dan mudah ditebak. Ikut ditolak saat user memasang password baru,
     * bersama daftar bawaan lama di atas. Dibandingkan tanpa membedakan huruf besar/kecil.
     *
     * @var array<int, string>
     */
    private const COMMON = [
        'password123', 'password1', 'password12', 'passw0rd', 'p@ssw0rd', 'qwerty123', 'qwerty12',
        'admin123', 'admin1234', 'administrator1', 'letmein123', 'welcome123', 'abc12345', 'abcd1234',
        '12345678', '123456789', '1234567890', '11111111', '00000000', 'iloveyou1', 'trilogika',
        'trilogika123', 'trilogika1', 'trilogikaedutama', 'trilogikaedutama1', 'edutama123', 'superadmin1',
        // Pola papan ketik selang-seling huruf-angka: huruf dan angkanya bercampur sehingga tidak tertangkap
        // aturan "kata dasar + ekor". Daftar ini dikurasi; pola baru yang ditemukan ditambahkan di sini.
        '1q2w3e4r', '1q2w3e4r5t', '1q2w3e4r5t6y', '1q2w3e', 'q1w2e3r4', 'q1w2e3r4t5', '1qaz2wsx', '1qaz2wsx3edc',
        '1qazxsw2', 'zaq12wsx', 'zaq1xsw2', 'zaq1@wsx', '1qaz@wsx', 'qazwsx123', '123qweasd', '123qweasdzxc',
        '1234qwer', '123qwe123', 'qwe123qwe', 'asd123asd',
    ];

    /**
     * Kata dasar yang pertama dicoba penebak. Password yang hanya berupa salah satu kata ini ditambah angka/simbol
     * di belakang (Trilogika2026, Qwerty12345, P@ssw0rd!) ikut ditolak, karena daftar COMMON di atas tidak mungkin
     * mencakup semua kombinasi tahun/angka. Hanya cocok bila SELURUH password = kata dasar + ekor angka/simbol,
     * jadi frasa panjang yang kebetulan memuat kata ini (Kopi-Admin-Susu-77x) tetap lolos.
     * Ditulis huruf kecil, tanpa pemisah, dan tanpa leetspeak (lihat kataDasar()).
     *
     * @var array<int, string>
     */
    private const COMMON_BASES = [
        'password', 'passwd', 'pass', 'qwerty', 'qwertyuiop', 'asdfgh', 'asdfghjkl', 'zxcvbn', 'zxcvbnm',
        'admin', 'administrator', 'superadmin', 'root', 'user', 'test', 'login', 'welcome', 'letmein', 'iloveyou',
        'monkey', 'dragon', 'master', 'secret', 'abc', 'abcd', 'abcde', 'abcdef',
        'rahasia', 'indonesia', 'bismillah', 'sayang',
        'qwer', 'asdf', 'zxcv', 'qazwsx', 'zaqxsw',
        // Nama peran/lembaga: orang cenderung memakai peran mereka sendiri sebagai password.
        'alumni', 'peserta', 'siswa', 'mahasiswa', 'student', 'guest', 'member', 'tamu',
        'trilogika', 'trilogikaedutama', 'edutama', 'alumnitrilogika', 'trilogikaalumni',
    ];

    /**
     * Penggantian leetspeak yang umum. Angka 1 ambigu (i atau l), jadi dicoba dua-duanya (lihat LEET_SATU).
     * Hanya dipakai untuk mencocokkan kata dasar; password aslinya tidak diubah.
     */
    private const LEET = ['@' => 'a', '4' => 'a', '0' => 'o', '$' => 's', '5' => 's', '3' => 'e', '7' => 't', '!' => 'i'];

    /** @var array<int, string> Arti angka 1 yang dicoba: i (adm1n) atau l (1etmein). */
    private const LEET_SATU = ['i', 'l'];

    /** Deretan angka berurutan (naik/turun) sepanjang 4 yang ikut dianggap pola mudah ditebak. */
    private const DERETAN_ANGKA = [
        '0123', '1234', '2345', '3456', '4567', '5678', '6789',
        '3210', '4321', '5432', '6543', '7654', '8765', '9876',
    ];

    /** Email akun yang dulu dibuat oleh UserSeeder. */
    public const SEEDED_EMAILS = [
        'superadmin@trilogika.id',
        'trilogikaedutamayk@gmail.com',
        'test@gmail.com',
    ];

    /**
     * True bila password (teks asli) ada di daftar bawaan lama atau daftar umum, atau berpola
     * kata dasar umum + angka/simbol (lihat COMMON_BASES). Dipakai saat validasi password baru, sebelum di-hash.
     */
    public static function isLeaked(?string $plain): bool
    {
        if (! is_string($plain) || $plain === '') {
            return false;
        }

        $kecil = mb_strtolower($plain);

        foreach (array_merge(self::PASSWORDS, self::COMMON) as $dilarang) {
            if (hash_equals(mb_strtolower($dilarang), $kecil)) {
                return true;
            }
        }

        if (self::sedikitHurufDenganDeretanAngka($kecil)) {
            return true;
        }

        foreach (self::kandidatKataDasar($kecil) as $kata) {
            if (in_array($kata, self::COMMON_BASES, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Bentuk-bentuk kata dasar yang mungkin dari password: buang ekor angka/simbol, ganti leetspeak (@ 4 0 $ 5 3 7 ! 1),
     * lalu buang pemisah (spasi . _ -). "P@ssw0rd2026!" -> "password", "Trilogika-Edutama-2026" -> "trilogikaedutama",
     * "Pa55word123" -> "password".
     *
     * Ekor dibuang seluruhnya DAN dengan menyisakan 1-2 karakter pertamanya, karena kata dasar bisa berakhir dengan
     * karakter leetspeak ("Welc0m3" = welcome; "Tr1l0g1k42026" = trilogika + 2026, di mana "4" bagian dari katanya).
     * Hanya ekor yang dibuang; angka di tengah dipertahankan supaya "Pass2026word" tidak ikut tertolak.
     *
     * @return array<int, string>
     */
    private static function kandidatKataDasar(string $kecil): array
    {
        if (! preg_match('/^(.*?)([^\p{L}]*)$/su', $kecil, $bagian)) {
            return [];
        }

        [, $kepala, $ekor] = $bagian;
        $kandidat = [];

        foreach ([0, 1, 2] as $sisa) {
            $calon = $kepala.mb_substr($ekor, 0, $sisa);
            if ($calon === '' || ($sisa > 0 && mb_strlen($ekor) < $sisa)) {
                continue;
            }

            foreach (self::LEET_SATU as $artiSatu) {
                $tanpaLeet = strtr($calon, self::LEET + ['1' => $artiSatu]);
                $kandidat[] = (string) preg_replace('/[\s._-]+/u', '', $tanpaLeet);
            }
        }

        return array_values(array_unique($kandidat));
    }

    /**
     * Password dengan paling banyak 2 huruf dan deretan angka berurutan/berulang (Aa123456, 12345678a, Aa11111111).
     * Panjangnya memenuhi 8 karakter hanya berkat angka yang mudah ditebak, jadi sebenarnya sama lemahnya dengan 12345678.
     * Frasa yang banyak hurufnya (Kopi-Susu-1234-Enak) tidak kena.
     */
    private static function sedikitHurufDenganDeretanAngka(string $kecil): bool
    {
        $jumlahHuruf = mb_strlen((string) preg_replace('/[^\p{L}]+/u', '', $kecil));
        if ($jumlahHuruf > 2) {
            return false;
        }

        if (preg_match('/(\d)\1{3,}/', $kecil)) {
            return true;
        }

        foreach (self::DERETAN_ANGKA as $deretan) {
            if (str_contains($kecil, $deretan)) {
                return true;
            }
        }

        return false;
    }

    public static function matches(?string $hash): bool
    {
        if (! is_string($hash) || $hash === '') {
            return false;
        }

        foreach (self::PASSWORDS as $password) {
            try {
                if (Hash::check($password, $hash)) {
                    return true;
                }
            } catch (Throwable) {
                // Hash dengan algoritma tak dikenal: tidak bisa dicocokkan, anggap bukan default.
                return false;
            }
        }

        return false;
    }
}
