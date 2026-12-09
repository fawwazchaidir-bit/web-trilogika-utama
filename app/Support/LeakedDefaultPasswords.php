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
        // Kata yang selalu ada di daftar tebakan teratas dan sering dipakai sebagai pembuka "kata + angka".
        'hello', 'halo', 'testing', 'tester', 'sunshine', 'princess', 'football', 'baseball', 'soccer', 'shadow',
        'superman', 'batman', 'freedom', 'whatever', 'computer', 'internet', 'changeme', 'default', 'system',
        'cheese', 'flower', 'summer', 'winter', 'starwars', 'pokemon', 'trustno', 'ninja',
        'sandi', 'katasandi', 'kunci', 'cinta', 'kamu', 'aku', 'selamat', 'selamatdatang', 'semangat', 'bahagia',
        'sukses', 'mantap', 'jakarta', 'garuda', 'merdeka',
    ];

    /**
     * Kata penyambung yang tidak cukup umum untuk ditolak sendirian, tetapi lazim dipakai merangkai kata dasar
     * (Superpassword1, Ilovealumni1, Welcome-to-Trilogika-1). Hanya berlaku di dalam rangkaian (lihat rangkaianKataUmum()):
     * rangkaian wajib memuat sedikitnya satu kata dari COMMON_BASES, jadi "My-New-Love-9" tidak ikut tertolak.
     *
     * @var array<int, string>
     */
    private const KATA_SAMBUNG = [
        'ilove', 'love', 'my', 'to', 'the', 'is', 'you', 'me', 'super', 'mega', 'new', 'for', 'and', 'of', 'in',
        'aku', 'saya', 'ini', 'dan', 'di', 'ke', 'world',
    ];

    /** Rangkaian kata umum paling banyak sepanjang ini; lebih dari itu bukan lagi "kata umum yang disambung". */
    private const MAKS_KATA_RANGKAIAN = 4;

    /** Panjang minimum potongan baris papan ketik yang dianggap pola (qwert, asdfg). Lebih pendek terlalu sering kebetulan. */
    private const MIN_POTONGAN_PAPAN_KETIK = 5;

    /**
     * Baris papan ketik beserta kebalikannya. Password yang hanya berupa potongan lurus dari salah satunya
     * (Qwertyui1, Asdfghj12, Poiuytre12) sama lemahnya dengan "qwerty", walau potongannya tidak ada di COMMON_BASES.
     *
     * @var array<int, string>
     */
    private const BARIS_PAPAN_KETIK = [
        'qwertyuiop', 'asdfghjkl', 'zxcvbnm', 'qazwsxedcrfvtgbyhnujmikolp',
        'poiuytrewq', 'lkjhgfdsa', 'mnbvcxz', 'plokimjunhybgtvfrcdexswzaq',
    ];

    /**
     * Penggantian leetspeak yang umum. Angka 1 ambigu (i atau l), jadi dicoba dua-duanya (lihat LEET_SATU).
     * Hanya dipakai untuk mencocokkan kata dasar; password aslinya tidak diubah.
     */
    private const LEET = ['@' => 'a', '4' => 'a', '0' => 'o', '$' => 's', '5' => 's', '3' => 'e', '7' => 't', '!' => 'i'];

    /** @var array<int, string> Simbol di LEET yang juga bisa berarti pemisah antarkata (Admin@Trilogika1). */
    private const LEET_SIMBOL = ['@', '$', '!'];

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
            if (in_array($kata, self::COMMON_BASES, true)
                || self::potonganBarisPapanKetik($kata)
                || self::rangkaianKataUmum($kata)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Bentuk-bentuk kata dasar yang mungkin dari password: buang ekor angka/simbol, ganti leetspeak (@ 4 0 $ 5 3 7 ! 1),
     * lalu buang pemisah (semua simbol dan spasi). "P@ssw0rd2026!" -> "password", "Trilogika-Edutama-2026" -> "trilogikaedutama",
     * "Pa55word123" -> "password".
     *
     * Simbol @ $ ! ambigu: huruf (P@ssword) atau pemisah (Admin@Trilogika). Keduanya dicoba, sama seperti angka 1.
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
                foreach ([true, false] as $simbolSebagaiHuruf) {
                    $peta = $simbolSebagaiHuruf ? self::LEET : array_diff_key(self::LEET, array_flip(self::LEET_SIMBOL));
                    $tanpaLeet = strtr($calon, $peta + ['1' => $artiSatu]);
                    $kandidat[] = (string) preg_replace('/[^\p{L}\p{N}]+/u', '', $tanpaLeet);
                }
            }
        }

        return array_values(array_unique($kandidat));
    }

    /**
     * True bila seluruh kata dasar adalah potongan lurus (>= 5 huruf) dari satu baris papan ketik, ke kanan atau kiri.
     * Hanya cocok bila SELURUH kandidat = potongan baris, jadi "Qwertyuix2026" atau "Qwerty-Kopi-Pagi-5" tetap lolos.
     */
    private static function potonganBarisPapanKetik(string $kata): bool
    {
        if (strlen($kata) < self::MIN_POTONGAN_PAPAN_KETIK || ! preg_match('/^[a-z]+$/', $kata)) {
            return false;
        }

        foreach (self::BARIS_PAPAN_KETIK as $baris) {
            if (str_contains($baris, $kata)) {
                return true;
            }
        }

        return false;
    }

    /**
     * True bila seluruh kata dasar tersusun HANYA dari kata umum yang disambung (Superpassword -> super + password,
     * Welcometotrilogika -> welcome + to + trilogika), paling banyak MAKS_KATA_RANGKAIAN kata dan sedikitnya satu di
     * antaranya kata dasar (COMMON_BASES, bukan sekadar penyambung). Daftar COMMON/COMMON_BASES tidak mungkin
     * memuat semua gabungan dua-tiga kata umum, tetapi gabungannya sama mudah ditebak dengan kata-kata penyusunnya.
     *
     * Hanya cocok bila SELURUH kandidat habis tersusun; satu kata di luar daftar (Kopi-Admin-Susu) membuatnya lolos.
     * Dihitung dengan program dinamis per posisi, jadi tidak ada ledakan kombinasi.
     */
    private static function rangkaianKataUmum(string $kata): bool
    {
        $panjang = strlen($kata);
        $kataDasar = array_flip(self::COMMON_BASES);
        $kataSambung = array_flip(self::KATA_SAMBUNG);
        $terpanjang = max(array_map('strlen', array_merge(self::COMMON_BASES, self::KATA_SAMBUNG)));

        // Satu kata utuh sudah dicek terpisah; rangkaian yang terlalu panjang pasti melebihi batas jumlah kata.
        if ($panjang < 4 || $panjang > self::MAKS_KATA_RANGKAIAN * $terpanjang || ! preg_match('/^[a-z]+$/', $kata)) {
            return false;
        }

        // $paling[$i][$punyaKataDasar] = jumlah kata paling sedikit untuk menyusun $i huruf pertama
        $paling = array_fill(0, $panjang + 1, [PHP_INT_MAX, PHP_INT_MAX]);
        $paling[0][0] = 0;

        for ($i = 0; $i < $panjang; $i++) {
            foreach ([0, 1] as $punya) {
                if ($paling[$i][$punya] >= self::MAKS_KATA_RANGKAIAN) {
                    continue;
                }

                for ($lebar = 1; $lebar <= min($terpanjang, $panjang - $i); $lebar++) {
                    $potong = substr($kata, $i, $lebar);
                    $jenis = isset($kataDasar[$potong]) ? 1 : (isset($kataSambung[$potong]) ? $punya : null);

                    if ($jenis !== null) {
                        $paling[$i + $lebar][$jenis] = min($paling[$i + $lebar][$jenis], $paling[$i][$punya] + 1);
                    }
                }
            }
        }

        return $paling[$panjang][1] <= self::MAKS_KATA_RANGKAIAN;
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
