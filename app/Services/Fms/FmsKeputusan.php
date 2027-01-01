<?php

namespace App\Services\Fms;

/**
 * Keputusan hasil FmsKlasifikasi atas satu respons FMS: apa yang harus dilakukan pengirim terhadap baris outbox.
 * Nilai murni (tanpa database, jam, atau log) sehingga tabel klasifikasi dapat diuji penuh.
 *
 * Jenis:
 *  - SUKSES      : 200/201; baris menjadi SENT.
 *  - COBA_LAGI   : gangguan sementara; baris FAILED_RETRYABLE, kunci idempotensi SAMA, jadwal ulang dengan backoff.
 *  - KUNCI_BARU  : 409 CONCURRENT_DUPLICATE (sekali): kunci naik ke wp:<externalId>:r<n>, coba lagi setelah beberapa detik.
 *  - PERLU_ADMIN : penolakan permanen; baris NEEDS_ADMIN, berhenti retry otomatis.
 *  - ABAIKAN     : 422 BEFORE_GO_LIVE; baris IGNORED (tidak masuk Pengecualian FMS).
 *
 * Bidang bantu untuk COBA_LAGI:
 *  - $sirkuit          : buka sakelar sirkuit (hentikan seluruh batch dan tunda 15 menit); dipakai 401/403/503/429.
 *  - $hitungPercobaan  : false = respons ini tidak menghabiskan satu urutan backoff (penolakan tingkat sistem seperti
 *                        otentikasi atau batas laju yang terjadi sebelum FMS memproses apa pun).
 *  - $jedaTetapDetik   : jeda tetap menggantikan backoff (mis. 15 detik untuk CONCURRENT_DUPLICATE).
 *  - $retryAfterDetik  : Retry-After dari FMS; jeda tidak boleh lebih pendek.
 *  - $koneksiGagal     : tidak ada jawaban sama sekali (timeout/DNS/TLS); dihitung untuk tiga-gagal-beruntun.
 *  - $batasPercobaan   : bila terisi dan percobaan sudah mencapainya, baris menjadi NEEDS_ADMIN (RETRY_HABIS) alih-alih
 *                        dicoba lagi (untuk balasan yang tidak dikenal).
 */
final class FmsKeputusan
{
    public const SUKSES = 'SUKSES';

    public const COBA_LAGI = 'COBA_LAGI';

    public const KUNCI_BARU = 'KUNCI_BARU';

    public const PERLU_ADMIN = 'PERLU_ADMIN';

    public const ABAIKAN = 'ABAIKAN';

    public function __construct(
        public readonly string $jenis,
        public readonly ?string $alasan = null,
        public readonly ?string $pesan = null,
        public readonly bool $sirkuit = false,
        public readonly bool $hitungPercobaan = true,
        public readonly ?int $jedaTetapDetik = null,
        public readonly ?int $retryAfterDetik = null,
        public readonly bool $koneksiGagal = false,
        public readonly ?int $batasPercobaan = null,
    ) {}

    public function sukses(): bool
    {
        return $this->jenis === self::SUKSES;
    }

    public function cobaLagi(): bool
    {
        return $this->jenis === self::COBA_LAGI;
    }

    public function kunciBaru(): bool
    {
        return $this->jenis === self::KUNCI_BARU;
    }

    public function perluAdmin(): bool
    {
        return $this->jenis === self::PERLU_ADMIN;
    }

    public function abaikan(): bool
    {
        return $this->jenis === self::ABAIKAN;
    }
}
