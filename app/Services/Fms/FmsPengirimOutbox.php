<?php

namespace App\Services\Fms;

use App\Models\FmsOutbox;
use App\Models\FmsOutboxPercobaan;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * Pengirim outbox FMS (dipanggil command fms:kirim-outbox tiap menit). Mengirim baris yang jatuh tempo satu per satu ke
 * POST /participant-payments, mengklasifikasi respons (FmsKlasifikasi), dan menjadwalkan ulang sesuai backoff. Tidak ada
 * HTTP di jalur webhook: seluruh pengiriman terjadi di sini, di command terjadwal.
 *
 * KLAIM tanpa SKIP LOCKED: UPDATE ... WHERE bersyarat (compare-and-swap) yang mengubah PENDING/FAILED_RETRYABLE (jatuh
 * tempo) atau SENDING (lease habis) menjadi SENDING dengan locked_until = sekarang + LEASE_MENIT dan percobaan + 1. Hanya
 * pemanggil yang melihat "1 baris berubah" yang berhak mengirim; dua command yang berpapasan tidak pernah mengirim baris
 * yang sama dua kali. Proses yang mati di tengah kirim meninggalkan SENDING yang lease-nya habis lalu dipulihkan: kirim
 * ulang memakai kunci idempotensi dan badan yang SAMA, jadi FMS memutar jawaban lama (200/201) alih-alih mencatat ganda.
 * Hasil ditulis dengan syarat yang sama (status SENDING dan nilai percobaan saat klaim): bila lease sudah diambil proses
 * lain, hasil ini dibuang.
 *
 * KUNCI IDEMPOTENSI: percobaan pertama dan SEMUA retry otomatis memakai kunci yang sama (wp:<externalId>) dan badan beku
 * yang sama; hanya nonce dan tanda tangan yang baru tiap percobaan (FmsClient). Kunci baru (wp:<externalId>:r<n>) hanya
 * untuk kirim ulang manual (FmsKirimUlang) dan satu kali untuk CONCURRENT_DUPLICATE.
 *
 * BACKOFF: kegagalan sementara ke-n menunggu 1 menit, 5 menit, 15 menit, 1 jam, lalu 6 jam berulang (+-10%), tidak
 * kurang dari Retry-After. Retry otomatis berhenti setelah FMS_RETRY_HARI (7) sejak percobaan pertama dengan kunci itu
 * (selaras retensi kunci idempotensi FMS) dan baris menjadi NEEDS_ADMIN/RETRY_HABIS.
 *
 * SAKELAR SIRKUIT (FmsSirkuit): respons tingkat sistem (401/403/429/503/URL salah) atau tiga kegagalan koneksi beruntun
 * menghentikan SELURUH batch dan menunda 15 menit; baris yang sedang dikerjakan dijadwalkan ulang tanpa menghabiskan
 * urutan backoff-nya. Ini melindungi web dari terkunci oleh blokir IP FMS (20 gagal-otentikasi per 5 menit).
 *
 * PRIVASI: riwayat dan log hanya memuat uuid pesanan, status HTTP, reason, X-Request-Id, dan durasi. Tidak pernah badan
 * permintaan/balasan, header otentikasi, rahasia, atau pesan bebas dari FMS.
 */
final class FmsPengirimOutbox
{
    /** Lama lease klaim (menit): jauh di atas batas waktu satu panggilan (5 + 15 detik), tetapi cukup pendek untuk pemulihan. */
    public const LEASE_MENIT = 5;

    public function __construct(
        private FmsKonfigurasi $konfigurasi,
        private FmsKlasifikasi $klasifikasi,
        private FmsBackoff $backoff,
        private FmsSirkuit $sirkuit,
        private FmsPraCek $praCek,
        private FmsOutboxPenulis $penulis,
    ) {}

    /**
     * Satu putaran: kirim paling banyak $limit baris yang jatuh tempo dalam $anggaranDetik. Berhenti lebih awal bila
     * fitur mati, sirkuit terbuka, anggaran waktu habis, atau terjadi galat program.
     */
    public function jalankan(int $limit, int $anggaranDetik, ?FmsClient $klien = null): FmsRingkasan
    {
        $ringkasan = new FmsRingkasan;

        if (! $this->konfigurasi->aktif()) {
            $ringkasan->berhenti = FmsRingkasan::BERHENTI_NONAKTIF;

            return $ringkasan;
        }

        if ($this->tahanKarenaSirkuit($ringkasan)) {
            return $ringkasan;
        }

        $klien ??= FmsClient::dariKonfigurasi($this->konfigurasi);
        $batas = Carbon::now()->addSeconds(max(1, $anggaranDetik));

        foreach ($this->kandidat(max(1, $limit)) as $id) {
            if (Carbon::now()->greaterThanOrEqualTo($batas)) {
                $ringkasan->berhenti = FmsRingkasan::BERHENTI_ANGGARAN;
                break;
            }

            if ($this->tahanKarenaSirkuit($ringkasan)) {
                break;
            }

            $baris = $this->klaim($id);

            if ($baris === null) {
                $ringkasan->tambah('dilewati');

                continue;
            }

            $ringkasan->tambah('diklaim');

            try {
                $this->proses($baris, $klien, $ringkasan);
            } catch (Throwable $e) {
                $this->lepaskanSetelahGalat($baris, $e);
                $ringkasan->tambah('galat');
                $ringkasan->berhenti = FmsRingkasan::BERHENTI_GALAT;
                break;
            }
        }

        return $ringkasan;
    }

    /** Id baris yang jatuh tempo, yang paling lama menunggu lebih dulu. */
    private function kandidat(int $limit): array
    {
        return FmsOutbox::query()
            ->where(fn (Builder $q) => $this->jatuhTempo($q, Carbon::now()))
            ->orderBy('next_attempt_at')
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id')
            ->all();
    }

    /**
     * Syarat "boleh dikerjakan sekarang": PENDING/FAILED_RETRYABLE yang jadwalnya sudah tiba, atau SENDING yang lease-nya
     * sudah habis (prosesnya mati). Dipakai daftar kandidat dan klaim agar keduanya tidak pernah berbeda pendapat.
     */
    private function jatuhTempo(Builder $q, CarbonInterface $sekarang): Builder
    {
        return $q->where(function (Builder $q) use ($sekarang) {
            $q->whereIn('status_sinkron', [FmsOutbox::PENDING, FmsOutbox::FAILED_RETRYABLE])
                ->where(fn (Builder $q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', $sekarang));
        })->orWhere(function (Builder $q) use ($sekarang) {
            $q->where('status_sinkron', FmsOutbox::SENDING)
                ->where(fn (Builder $q) => $q->whereNull('locked_until')->orWhere('locked_until', '<', $sekarang));
        });
    }

    /** Klaim atomik (compare-and-swap). Mengembalikan baris bila pemanggil menang, null bila sudah diambil pihak lain. */
    private function klaim(int $id): ?FmsOutbox
    {
        $sekarang = Carbon::now();

        $menang = FmsOutbox::query()
            ->whereKey($id)
            ->where(fn (Builder $q) => $this->jatuhTempo($q, $sekarang))
            ->update([
                'status_sinkron' => FmsOutbox::SENDING,
                'locked_until' => $sekarang->copy()->addMinutes(self::LEASE_MENIT),
                'percobaan' => DB::raw('percobaan + 1'),
            ]);

        return $menang === 1 ? FmsOutbox::query()->find($id) : null;
    }

    private function proses(FmsOutbox $baris, FmsClient $klien, FmsRingkasan $ringkasan): void
    {
        // Syarat tulis hasil: baris masih milik klaim ini (status SENDING dan nilai percobaan saat klaim).
        $milik = ['status_sinkron' => FmsOutbox::SENDING, 'percobaan' => $baris->percobaan];

        $alasanLewati = $this->praCek->alasanTidakDikirim($baris);

        if ($alasanLewati !== null) {
            $this->abaikan($baris, $milik, $alasanLewati, FmsAlasan::pesan($alasanLewati), $ringkasan);

            return;
        }

        if ($baris->payload === null) {
            $this->perluAdmin($baris, $milik, FmsPayloadHasil::DATA_TIDAK_LENGKAP, FmsAlasan::pesan(FmsPayloadHasil::DATA_TIDAK_LENGKAP), null, $ringkasan);

            return;
        }

        if ($baris->payload_sha256 !== null && ! hash_equals((string) $baris->payload_sha256, hash('sha256', $baris->payload))) {
            $this->perluAdmin($baris, $milik, FmsAlasan::PAYLOAD_RUSAK, FmsAlasan::pesan(FmsAlasan::PAYLOAD_RUSAK), null, $ringkasan);

            return;
        }

        try {
            $respons = $klien->kirimPembayaran($baris->payload, (string) $baris->idempotency_key);
        } catch (InvalidArgumentException) {
            $this->perluAdmin($baris, $milik, FmsAlasan::KUNCI_TIDAK_VALID, FmsAlasan::pesan(FmsAlasan::KUNCI_TIDAK_VALID), null, $ringkasan);

            return;
        }

        $keputusan = $this->klasifikasi->nilai($respons, $baris->alasan);
        $this->catatRiwayat($baris, $respons, $keputusan);

        $bukaSirkuit = $keputusan->sirkuit ? ($keputusan->alasan ?? 'SISTEM') : null;

        if ($this->sirkuit->catatKoneksi($keputusan->koneksiGagal) && $bukaSirkuit === null) {
            $bukaSirkuit = 'KONEKSI_GAGAL_BERUNTUN';
        }

        $sirkuitSampai = $bukaSirkuit !== null ? $this->bukaSirkuit($bukaSirkuit, $respons) : null;

        match ($keputusan->jenis) {
            FmsKeputusan::SUKSES => $this->terkirim($baris, $milik, $respons, $ringkasan),
            FmsKeputusan::KUNCI_BARU => $this->pindahKunci($baris, $milik, $respons, $keputusan, $ringkasan),
            FmsKeputusan::COBA_LAGI => $this->cobaLagi($baris, $milik, $respons, $keputusan, $sirkuitSampai, $ringkasan),
            FmsKeputusan::ABAIKAN => $this->abaikan($baris, $milik, (string) $keputusan->alasan, (string) $keputusan->pesan, $ringkasan, $respons),
            default => $this->perluAdmin($baris, $milik, (string) $keputusan->alasan, (string) $keputusan->pesan, $respons, $ringkasan),
        };
    }

    /** @param  array<string, mixed>  $milik */
    private function terkirim(FmsOutbox $baris, array $milik, FmsResponse $respons, FmsRingkasan $ringkasan): void
    {
        $invoice = $respons->data()['invoice'] ?? null;

        if ($this->penulis->tandaiTerkirim($baris, $milik, is_array($invoice) ? $invoice : null, $respons->requestId, $respons->status)) {
            $ringkasan->tambah('terkirim');
        } else {
            $ringkasan->tambah('dibuang');
        }
    }

    /**
     * CONCURRENT_DUPLICATE: yang menang sudah mencatat pembayarannya; kirim ulang SEKALI dengan kunci wp:<externalId>:r<n>
     * setelah beberapa detik (jawaban kunci lama tersimpan di FMS 7 hari, jadi kunci yang sama pasti memutar galat itu).
     * Tidak menghabiskan urutan backoff.
     *
     * @param  array<string, mixed>  $milik
     */
    private function pindahKunci(FmsOutbox $baris, array $milik, FmsResponse $respons, FmsKeputusan $keputusan, FmsRingkasan $ringkasan): void
    {
        $urutan = $baris->resend_seq + 1;

        $berhasil = $this->penulis->ubahBila($baris->getKey(), $milik, [
            'status_sinkron' => FmsOutbox::FAILED_RETRYABLE,
            'resend_seq' => $urutan,
            'idempotency_key' => mb_substr(FmsOutbox::kunciIdempotensi($baris->event_id, $urutan), 0, 128),
            'percobaan' => max(0, $baris->percobaan - 1),
            'alasan' => $keputusan->alasan,
            'pesan_terakhir' => $keputusan->pesan,
            'locked_until' => null,
            'next_attempt_at' => Carbon::now()->addSeconds($this->backoff->jitterTetap((int) $keputusan->jedaTetapDetik)),
            'last_http_status' => $respons->status,
            'fms_request_id' => $respons->requestId,
        ]);

        $ringkasan->tambah($berhasil ? 'kunci_baru' : 'dibuang');
    }

    /**
     * Gangguan sementara: jadwalkan ulang dengan kunci SAMA. Urutan: batas percobaan untuk balasan tak dikenal, batas
     * waktu retry (RETRY_HABIS), lalu jadwal (sirkuit, atau backoff dengan Retry-After).
     *
     * @param  array<string, mixed>  $milik
     */
    private function cobaLagi(FmsOutbox $baris, array $milik, FmsResponse $respons, FmsKeputusan $keputusan, ?CarbonInterface $sirkuitSampai, FmsRingkasan $ringkasan): void
    {
        if ($keputusan->batasPercobaan !== null && $baris->percobaan >= $keputusan->batasPercobaan) {
            $this->perluAdmin($baris, $milik, (string) $keputusan->alasan, FmsAlasan::pesan($keputusan->alasan), $respons, $ringkasan);

            return;
        }

        if ($this->jendelaRetryHabis($baris)) {
            $pesan = mb_substr(FmsAlasan::pesan(FmsAlasan::RETRY_HABIS).' Penyebab terakhir: '.$keputusan->alasan.'.', 0, 500);
            $this->perluAdmin($baris, $milik, FmsAlasan::RETRY_HABIS, $pesan, $respons, $ringkasan);

            return;
        }

        $percobaan = $keputusan->hitungPercobaan ? $baris->percobaan : max(0, $baris->percobaan - 1);
        $jeda = $this->backoff->jeda(max(1, $percobaan), $keputusan->retryAfterDetik);
        $jadwal = Carbon::now()->addSeconds($jeda);

        // Sirkuit terbuka: baris ini tidak boleh dicoba lagi sebelum sirkuit tertutup.
        if ($sirkuitSampai !== null && $sirkuitSampai->greaterThan($jadwal)) {
            $jadwal = Carbon::instance($sirkuitSampai);
        }

        $berhasil = $this->penulis->ubahBila($baris->getKey(), $milik, [
            'status_sinkron' => FmsOutbox::FAILED_RETRYABLE,
            'percobaan' => $percobaan,
            'alasan' => $keputusan->alasan,
            'pesan_terakhir' => $keputusan->pesan,
            'locked_until' => null,
            'next_attempt_at' => $jadwal,
            'last_http_status' => $respons->status,
            'fms_request_id' => $respons->requestId,
        ]);

        $ringkasan->tambah($berhasil ? 'dicoba_lagi' : 'dibuang');
    }

    /**
     * @param  array<string, mixed>  $milik
     */
    private function perluAdmin(FmsOutbox $baris, array $milik, string $alasan, string $pesan, ?FmsResponse $respons, FmsRingkasan $ringkasan): void
    {
        $berhasil = $this->penulis->ubahBila($baris->getKey(), $milik, [
            'status_sinkron' => FmsOutbox::NEEDS_ADMIN,
            'alasan' => FmsAlasan::bersihkanKode($alasan) ?? 'TIDAK_DIKETAHUI',
            'pesan_terakhir' => mb_substr($pesan, 0, 500),
            'locked_until' => null,
            // Dipakai fms:periksa-status sebagai jadwal pemeriksaan berikutnya (kosong = segera).
            'next_attempt_at' => null,
            'last_http_status' => $respons?->status,
            'fms_request_id' => $respons?->requestId,
        ]);

        if ($berhasil) {
            $ringkasan->tambah('perlu_admin');
            $this->laporkan('FMS: pembayaran perlu tindakan admin; pengiriman otomatis berhenti.', $baris, $alasan, $respons);
        } else {
            $ringkasan->tambah('dibuang');
        }
    }

    /**
     * @param  array<string, mixed>  $milik
     */
    private function abaikan(FmsOutbox $baris, array $milik, string $alasan, string $pesan, FmsRingkasan $ringkasan, ?FmsResponse $respons = null): void
    {
        $berhasil = $this->penulis->ubahBila($baris->getKey(), $milik, [
            'status_sinkron' => FmsOutbox::IGNORED,
            'alasan' => FmsAlasan::bersihkanKode($alasan) ?? 'TIDAK_DIKETAHUI',
            'pesan_terakhir' => mb_substr($pesan, 0, 500),
            'locked_until' => null,
            'next_attempt_at' => null,
            'last_http_status' => $respons?->status,
            'fms_request_id' => $respons?->requestId,
        ]);

        $ringkasan->tambah($berhasil ? 'diabaikan' : 'dibuang');
    }

    /**
     * Retry otomatis hanya berlaku FMS_RETRY_HARI sejak percobaan POST pertama dengan KUNCI yang sedang dipakai (kunci
     * baru memulai jendela baru; hasil disimpan FMS per kunci selama 7 hari). Baris yang belum pernah dikirim memakai
     * waktu pembuatannya. Dihitung dari riwayat, jadi kirim ulang manual tidak langsung kedaluwarsa karena baris lama.
     */
    private function jendelaRetryHabis(FmsOutbox $baris): bool
    {
        $hari = max(1, (int) config('fms.retry_hari', 7));

        $pertama = FmsOutboxPercobaan::query()
            ->where('fms_outbox_id', $baris->getKey())
            ->where('tipe', FmsOutboxPercobaan::TIPE_POST)
            ->where('idempotency_key', $baris->idempotency_key)
            ->min('created_at');

        $awal = $pertama !== null ? Carbon::parse($pertama) : $baris->created_at;

        return $awal !== null && Carbon::now()->greaterThanOrEqualTo($awal->copy()->addDays($hari));
    }

    private function catatRiwayat(FmsOutbox $baris, FmsResponse $respons, FmsKeputusan $keputusan): void
    {
        $ringkas = match (true) {
            $respons->jaringanGagal => 'Tidak ada jawaban (jaringan)',
            $keputusan->sukses() => 'Berhasil (HTTP '.$respons->status.')'.($respons->replay ? ', jawaban lama diputar ulang' : ''),
            default => 'HTTP '.$respons->status.($keputusan->alasan !== null ? ' '.$keputusan->alasan : ''),
        };

        $catatan = new FmsOutboxPercobaan;
        $catatan->forceFill([
            'fms_outbox_id' => $baris->getKey(),
            'tipe' => FmsOutboxPercobaan::TIPE_POST,
            'idempotency_key' => $baris->idempotency_key,
            'http_status' => $respons->status,
            'kode' => FmsAlasan::bersihkanKode($respons->code),
            'reason' => FmsAlasan::bersihkanKode($respons->reason),
            'fms_request_id' => $respons->requestId,
            'durasi_ms' => $respons->durasiMs,
            'ringkasan' => mb_substr($ringkas, 0, 300),
            'oleh' => null,
        ])->save();

        Log::info('FMS: percobaan kirim pembayaran.', [
            'order_uuid' => (string) $baris->order_uuid,
            'http' => $respons->status,
            'reason' => FmsAlasan::bersihkanKode($respons->reason) ?? FmsAlasan::bersihkanKode($respons->code),
            'request_id' => $respons->requestId,
            'durasi_ms' => $respons->durasiMs,
        ]);
    }

    private function tahanKarenaSirkuit(FmsRingkasan $ringkasan): bool
    {
        $sampai = $this->sirkuit->sampai();

        if ($sampai === null) {
            return false;
        }

        $ringkasan->berhenti = FmsRingkasan::BERHENTI_SIRKUIT;
        $ringkasan->sirkuitSampai = $sampai->toIso8601String();

        return true;
    }

    /** Buka sirkuit dan catat SATU peringatan (tanpa rahasia dan tanpa badan). */
    private function bukaSirkuit(string $sebab, FmsResponse $respons): CarbonInterface
    {
        $sampai = $this->sirkuit->buka($sebab, $respons->retryAfter);

        $konteks = [
            'sebab' => $sebab,
            'http' => $respons->status,
            'request_id' => $respons->requestId,
            'ditutup_pada' => $sampai->toIso8601String(),
        ];

        // TIMESTAMP_SKEW memuat jam server FMS: selisihnya membantu admin memperbaiki jam server web.
        $jamFms = $respons->json['error']['serverTime'] ?? null;

        if ($sebab === 'TIMESTAMP_SKEW' && is_int($jamFms)) {
            $konteks['selisih_jam_detik'] = $jamFms - Carbon::now()->getTimestamp();
        }

        Log::warning('FMS: sakelar sirkuit dibuka; seluruh pengiriman dihentikan sementara.', $konteks);

        return $sampai;
    }

    private function laporkan(string $pesan, FmsOutbox $baris, string $alasan, ?FmsResponse $respons): void
    {
        Log::warning($pesan, [
            'order_uuid' => (string) $baris->order_uuid,
            'alasan' => FmsAlasan::bersihkanKode($alasan),
            'http' => $respons?->status,
            'request_id' => $respons?->requestId,
        ]);
    }

    /**
     * Galat program tak terduga di tengah baris: lepaskan lease supaya baris tidak macet di SENDING sampai lease habis,
     * jadwalkan lagi dengan jeda lima menit, dan laporkan tanpa pesan galat (dapat memuat nilai bind/data pribadi).
     */
    private function lepaskanSetelahGalat(FmsOutbox $baris, Throwable $e): void
    {
        try {
            $this->penulis->ubahBila($baris->getKey(), ['status_sinkron' => FmsOutbox::SENDING, 'percobaan' => $baris->percobaan], [
                'status_sinkron' => FmsOutbox::FAILED_RETRYABLE,
                'alasan' => 'GALAT_PROGRAM',
                'pesan_terakhir' => 'Galat program saat mengirim; dicoba lagi otomatis. Bila berulang, laporkan ke pengembang.',
                'locked_until' => null,
                'next_attempt_at' => Carbon::now()->addMinutes(5),
            ]);

            Log::error('FMS: galat program saat mengirim satu baris outbox; putaran dihentikan.', [
                'order_uuid' => (string) $baris->order_uuid,
                'exception' => $e::class,
            ]);
        } catch (Throwable) {
            // Tidak ada lagi tempat melapor; lease habis dalam LEASE_MENIT dan baris dipulihkan.
        }
    }
}
