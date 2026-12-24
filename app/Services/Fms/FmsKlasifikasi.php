<?php

namespace App\Services\Fms;

/**
 * Peta respons POST /participant-payments menjadi keputusan (FmsKeputusan). MURNI: tanpa database, jam, jaringan, atau
 * log, supaya setiap kode dan reason di kontrak FMS v1.2 (§3 kode respons, §7 katalog error, §17.7 ringkasan tindakan)
 * dapat diuji dalam satu tabel.
 *
 * Penanda penolakan = `reason` bila ada, selain itu `code`: kontrak menulis IDEMPOTENCY_IN_PROGRESS sebagai reason dari
 * code CONFLICT, sedangkan lapisan mesin FMS mengirimnya sebagai code (machine-route.ts); keduanya diterima.
 *
 * Ringkasan aturan (urutan pemeriksaan = urutan di bawah):
 *   tidak ada jawaban (status 0)            -> COBA_LAGI (hitung koneksi gagal)
 *   200 / 201 (berbadan invoice)            -> SUKSES (replay kunci sama juga 200/201)
 *   401, 403                                -> COBA_LAGI + SIRKUIT, tidak menghabiskan percobaan (HMAC, jam, nonce, IP, scope)
 *   429                                     -> COBA_LAGI + SIRKUIT, hormati Retry-After
 *   503                                     -> COBA_LAGI + SIRKUIT (mis. INTEGRATION_DISABLED)
 *   5xx lain, 408, 425                      -> COBA_LAGI dengan backoff, kunci SAMA
 *   409 IDEMPOTENCY_IN_PROGRESS             -> COBA_LAGI, kunci SAMA, hormati Retry-After
 *   409 CONCURRENT_DUPLICATE                -> KUNCI_BARU sekali (kunci :r<n>); bila sudah pernah, COBA_LAGI biasa
 *   422 BEFORE_GO_LIVE                      -> ABAIKAN (IGNORED)
 *   409/422 dengan salah satu dari 18 reason -> PERLU_ADMIN (reason disimpan; v1.2: FRAUD_NOT_ACCEPTED dan TAX_PROFILE_MISMATCH,
 *                                              keduanya permanen: berhenti retry otomatis. Sejak K6 Opsi 2 web menahan capture
 *                                              yang bukan accept sebelum dikirim, jadi FRAUD_NOT_ACCEPTED tinggal jaring pengaman)
 *   422 IDEMPOTENCY_KEY_REUSED, 422 VALIDATION tanpa reason, 400, 413, 409 INVOICE_NOT_ISSUED / CLIENT_INACTIVE
 *                                           -> PERLU_ADMIN (anggap bug klien; hanya PATH fieldErrors yang disimpan)
 *   4xx dengan reason yang tidak dikenal    -> PERLU_ADMIN (kontrak: perlakukan sebagai 4xx permanen)
 *   3xx, 404, 405 pada POST                 -> COBA_LAGI + SIRKUIT (URL/konfigurasi salah; semua baris akan gagal sama)
 *   lainnya                                 -> COBA_LAGI, paling banyak 3 percobaan lalu PERLU_ADMIN
 *
 * Teks bebas dari FMS (error.message) TIDAK PERNAH dipakai: pesan untuk admin berasal dari katalog FmsAlasan, supaya
 * tidak ada data pribadi yang menumpang masuk ke kolom outbox atau halaman admin.
 */
final class FmsKlasifikasi
{
    /** Jeda tetap sebelum mengirim ulang dengan kunci baru setelah CONCURRENT_DUPLICATE (yang menang sudah mencatat). */
    public const JEDA_KUNCI_BARU_DETIK = 15;

    /** Batas percobaan untuk balasan yang tidak dikenal sama sekali. */
    public const BATAS_RESPONS_TIDAK_DIKENAL = 3;

    /**
     * @param  string|null  $alasanSebelumnya  alasan kegagalan percobaan sebelumnya pada baris ini (menentukan apakah
     *                                         CONCURRENT_DUPLICATE sudah pernah ditangani dengan kunci baru)
     */
    public function nilai(FmsResponse $respons, ?string $alasanSebelumnya = null): FmsKeputusan
    {
        if ($respons->jaringanGagal || $respons->status === 0) {
            return new FmsKeputusan(
                FmsKeputusan::COBA_LAGI,
                'JARINGAN',
                'Tidak ada jawaban dari FMS (timeout atau koneksi gagal); dicoba lagi otomatis dengan kunci yang sama.',
                koneksiGagal: true,
            );
        }

        $status = $respons->status;
        $penanda = FmsAlasan::bersihkanKode($respons->reason) ?? FmsAlasan::bersihkanKode($respons->code);

        if ($respons->berhasil()) {
            return $this->sukses($respons);
        }

        if ($status === 401 || $status === 403) {
            return $this->sirkuit(
                $penanda ?? 'AUTH_FAILED',
                'FMS menolak otentikasi atau izin (HTTP '.$status.($penanda !== null ? ' '.$penanda : '').'). Periksa FMS_KEY_ID, FMS_SECRET, jam server (NTP), IP keluar server, dan scope kredensial di FMS. Pengiriman ditunda sementara.',
                $respons,
            );
        }

        if ($status === 429) {
            return $this->sirkuit('RATE_LIMITED', 'FMS membatasi laju permintaan (HTTP 429). Pengiriman ditunda sementara lalu dilanjutkan otomatis.', $respons);
        }

        if ($status === 503) {
            return $this->sirkuit($penanda ?? 'LAYANAN_TIDAK_TERSEDIA', 'FMS tidak tersedia atau integrasinya dimatikan di server FMS (HTTP 503). Pengiriman ditunda sementara lalu dilanjutkan otomatis.', $respons);
        }

        if ($status >= 500 || $status === 408 || $status === 425) {
            return new FmsKeputusan(
                FmsKeputusan::COBA_LAGI,
                'HTTP_'.$status,
                'Gangguan sementara di FMS (HTTP '.$status.'); dicoba lagi otomatis dengan kunci yang sama.',
                retryAfterDetik: $respons->retryAfter,
            );
        }

        if ($status === 409 && $penanda === 'IDEMPOTENCY_IN_PROGRESS') {
            return new FmsKeputusan(
                FmsKeputusan::COBA_LAGI,
                'IDEMPOTENCY_IN_PROGRESS',
                'FMS masih memproses permintaan dengan kunci yang sama; dicoba lagi otomatis.',
                retryAfterDetik: $respons->retryAfter,
            );
        }

        if ($status === 409 && $penanda === 'CONCURRENT_DUPLICATE') {
            if ($alasanSebelumnya === 'CONCURRENT_DUPLICATE') {
                // Sudah sekali memakai kunci baru; yang menang belum selesai mencatat, jadi tunggu dengan backoff biasa.
                return new FmsKeputusan(
                    FmsKeputusan::COBA_LAGI,
                    'CONCURRENT_DUPLICATE',
                    'FMS menerima dua permintaan bersamaan untuk pesanan ini dan masih memprosesnya; dicoba lagi otomatis.',
                    retryAfterDetik: $respons->retryAfter,
                );
            }

            return new FmsKeputusan(
                FmsKeputusan::KUNCI_BARU,
                'CONCURRENT_DUPLICATE',
                'FMS menerima dua permintaan bersamaan untuk pesanan ini; dikirim ulang sekali dengan kunci baru.',
                hitungPercobaan: false,
                jedaTetapDetik: self::JEDA_KUNCI_BARU_DETIK,
            );
        }

        if ($status === 422 && $penanda === FmsAlasan::BEFORE_GO_LIVE) {
            return new FmsKeputusan(
                FmsKeputusan::ABAIKAN,
                FmsAlasan::BEFORE_GO_LIVE,
                FmsAlasan::pesan(FmsAlasan::BEFORE_GO_LIVE),
            );
        }

        if (($status === 409 || $status === 422) && FmsAlasan::pengecualianFms($penanda)) {
            return new FmsKeputusan(FmsKeputusan::PERLU_ADMIN, $penanda, FmsAlasan::pesan($penanda));
        }

        if ($status === 422 && $penanda === FmsAlasan::IDEMPOTENCY_KEY_REUSED) {
            return new FmsKeputusan(FmsKeputusan::PERLU_ADMIN, $penanda, FmsAlasan::pesan($penanda));
        }

        if ($status === 422 && ($penanda === FmsAlasan::VALIDATION || $penanda === null)) {
            return new FmsKeputusan(FmsKeputusan::PERLU_ADMIN, FmsAlasan::VALIDATION, $this->pesanValidasi($respons));
        }

        if ($status === 409 && in_array($penanda, [FmsAlasan::INVOICE_NOT_ISSUED, FmsAlasan::CLIENT_INACTIVE], true)) {
            return new FmsKeputusan(FmsKeputusan::PERLU_ADMIN, $penanda, FmsAlasan::pesan($penanda));
        }

        if ($status === 413) {
            return new FmsKeputusan(FmsKeputusan::PERLU_ADMIN, FmsAlasan::PAYLOAD_TOO_LARGE, FmsAlasan::pesan(FmsAlasan::PAYLOAD_TOO_LARGE));
        }

        if ($status === 400) {
            $kode = FmsAlasan::dikenal($penanda) ? $penanda : FmsAlasan::BAD_REQUEST;

            return new FmsKeputusan(FmsKeputusan::PERLU_ADMIN, $kode, FmsAlasan::pesan($kode));
        }

        if (($status >= 300 && $status < 400) || $status === 404 || $status === 405) {
            return $this->sirkuit(
                'KONFIGURASI_URL',
                'FMS menjawab HTTP '.$status.' pada alamat pengiriman: kemungkinan FMS_BASE_URL salah (harus origin tanpa path dan tanpa pengalihan). Pengiriman ditunda sementara.',
                $respons,
            );
        }

        if ($status >= 400 && $status < 500 && $penanda !== null) {
            // Kontrak: reason yang tidak dikenal web = 4xx permanen; tampilkan kodenya apa adanya (sudah dibersihkan).
            return new FmsKeputusan(FmsKeputusan::PERLU_ADMIN, $penanda, FmsAlasan::pesan($penanda));
        }

        return new FmsKeputusan(
            FmsKeputusan::COBA_LAGI,
            FmsAlasan::RESPONS_TIDAK_DIKENAL,
            'FMS menjawab HTTP '.$status.' yang tidak dikenali web; dicoba lagi beberapa kali lalu menunggu admin.',
            retryAfterDetik: $respons->retryAfter,
            batasPercobaan: self::BATAS_RESPONS_TIDAK_DIKENAL,
        );
    }

    /** 200/201 hanya dianggap sukses bila badannya memuat invoice; badan lain (mis. halaman proxy) tidak boleh menutup baris. */
    private function sukses(FmsResponse $respons): FmsKeputusan
    {
        $invoice = $respons->data()['invoice'] ?? null;

        if (is_array($invoice) && self::adaNomor($invoice['number'] ?? null)) {
            return new FmsKeputusan(FmsKeputusan::SUKSES);
        }

        return new FmsKeputusan(
            FmsKeputusan::COBA_LAGI,
            FmsAlasan::RESPONS_TIDAK_DIKENAL,
            'FMS menjawab sukses (HTTP '.$respons->status.') tetapi tanpa data invoice; dicoba lagi (kunci yang sama memutar jawaban tersimpan).',
            retryAfterDetik: $respons->retryAfter,
            batasPercobaan: self::BATAS_RESPONS_TIDAK_DIKENAL,
        );
    }

    private static function adaNomor(mixed $nomor): bool
    {
        return (is_string($nomor) || is_int($nomor)) && trim((string) $nomor) !== '';
    }

    private function sirkuit(string $alasan, string $pesan, FmsResponse $respons): FmsKeputusan
    {
        return new FmsKeputusan(
            FmsKeputusan::COBA_LAGI,
            $alasan,
            $pesan,
            sirkuit: true,
            hitungPercobaan: false,
            retryAfterDetik: $respons->retryAfter,
        );
    }

    /** Pesan VALIDATION memuat HANYA path field yang ditolak (bukan nilainya), dibersihkan ke karakter aman. */
    private function pesanValidasi(FmsResponse $respons): string
    {
        $jalur = [];

        foreach ($respons->jalurFieldErrors as $path) {
            $bersih = preg_replace('/[^A-Za-z0-9_.\[\]-]/', '', (string) $path);

            if ($bersih !== null && $bersih !== '') {
                $jalur[] = $bersih;
            }
        }

        $dasar = FmsAlasan::pesan(FmsAlasan::VALIDATION);

        return $jalur === [] ? $dasar : mb_substr('Bagian yang ditolak: '.implode(', ', $jalur).'. '.$dasar, 0, 500);
    }
}
