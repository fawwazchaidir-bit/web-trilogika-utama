<?php

namespace App\Services\Fms;

use App\Mail\InvoicePesertaMail;
use App\Models\FmsOutbox;
use App\Models\FmsOutboxPercobaan;
use App\Models\PembayaranPesanan;
use App\Models\PesanProgram;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mime\Exception\RfcComplianceException;
use Throwable;

/**
 * Pengirim email invoice/kwitansi ke peserta (command fms:kirim-email, tiap menit). Mengerjakan baris yang SUDAH tercatat
 * di FMS (status_sinkron = SENT) dan emailnya belum terkirim: mengambil PDF terkini dari FMS, memverifikasinya, lalu
 * mengirimnya sebagai lampiran lewat InvoicePesertaMail. PDF TIDAK disimpan di database maupun disk; yang disimpan hanya
 * nomor dokumen, jenis dokumen, ukuran, dan sha256-nya di riwayat percobaan.
 *
 * DUA STATE MACHINE TERPISAH: kegagalan SMTP atau PDF hanya mengubah kolom email_* (status_email, email_percobaan,
 * email_next_attempt_at, ...) dan TIDAK PERNAH menyentuh status_sinkron: invoice di FMS tidak ikut "gagal" hanya karena
 * email peserta bermasalah. Pengiriman ke FMS ada di FmsPengirimOutbox dan tidak bergantung pada kelas ini.
 *
 * SAKELAR: berjalan hanya bila FMS aktif (FmsKonfigurasi::aktif) DAN FMS_EMAIL_ENABLED=true (bawaan false sampai uji staging
 * lulus; templat email sudah disetujui pemilik pada 22 Des 2026). Baris yang berstatus email kosong (sinkron SENT saat sakelar email masih mati)
 * tidak pernah diambil: menyalakan sakelar kelak tidak membanjiri peserta dengan email lama.
 *
 * AT-LEAST-ONCE, BUKAN EXACTLY-ONCE. Pencegah email ganda ada dua lapis: (1) klaim atomik (UPDATE bersyarat, lihat
 * FmsOutboxPenulis::klaimEmail) sehingga dua command yang berpapasan tidak pernah mengirim baris yang sama, dan (2)
 * email_sent_at yang tertulis tepat setelah SMTP menerima email; baris yang email_sent_at-nya terisi tidak pernah
 * diklaim lagi. Celah yang diterima dan SENGAJA tidak ditutup: bila proses mati TEPAT setelah SMTP menerima email dan
 * sebelum email_sent_at tertulis, lease klaim habis (LEASE_MENIT) dan email dikirim sekali lagi. Menutup celah itu
 * butuh transaksi dua fase dengan SMTP, yang tidak ada. Admin yang sengaja menekan "Kirim ulang email" menghapus
 * email_sent_at lebih dulu (FmsPenanganan::kirimUlangEmail), dan tombol itu meminta konfirmasi.
 *
 * KEGAGALAN: gangguan sementara (SMTP gagal, FMS belum menjawab, PDF rusak) dijadwalkan ulang dengan FmsBackoff yang sama
 * (1 menit, 5 menit, 15 menit, 1 jam, lalu 6 jam) hingga MAKS_PERCOBAAN kali, lalu status_email = NEEDS_ADMIN. Alamat
 * email peserta yang tidak sah atau kosong tidak pernah dikirimi dan langsung NEEDS_ADMIN (perlu "Perbaiki email
 * peserta" lalu "Kirim ulang email"). Pembayaran yang sudah di-void atau di-refund penuh sebelum email terkirim tidak
 * diemail (DILEWATI): email "pembayaran Anda telah kami terima" untuk uang yang tidak ada akan menyesatkan.
 *
 * Respons tingkat sistem dari FMS saat mengambil PDF (401/403/429/503, tiga kegagalan koneksi beruntun) membuka sakelar
 * sirkuit yang SAMA dengan pengirim sinkron: seluruh batch berhenti dan baris yang sedang dikerjakan dijadwalkan ulang
 * tanpa menghabiskan percobaan.
 *
 * GALAT PROGRAM TAK TERDUGA (keputusan pemilik R-8, F-2; pola yang sama dengan FmsPengirimOutbox): bug pada SATU baris
 * (pra-cek, pemuatan pesanan, riwayat PDF gagal ditulis, dan sebagainya; kegagalan SMTP dan penyusunan isi email sudah punya
 * jalur sendiri di atas) tidak boleh menahan email peserta lain dan tidak boleh dicoba selamanya tanpa terlihat.
 *  - Per baris: galat ke-1 dan ke-2 menjadwalkan email lagi lima menit kemudian (FAILED_RETRYABLE); galat ke-3 BERUNTUN
 *    menjadikan status_email NEEDS_ADMIN ("Email perlu tindakan", sudah termasuk scopePerluTindakan, badge, dan filter) dengan
 *    teks FmsAlasan::PESAN_GALAT_PROGRAM_EMAIL. Putaran LANJUT ke baris berikutnya; setelah FmsAlasan::MAKS_GALAT_PER_PUTARAN
 *    galat program dalam satu putaran, putaran BERHENTI dan baris sisanya tidak disentuh.
 *  - Email tidak punya kolom alasan dan migrasi tidak dibuat, jadi hitungan beruntun disimpan sebagai penanda terstruktur di
 *    AWAL email_pesan_terakhir ("GALAT_PROGRAM_<n>: ...", lihat FmsAlasan::pesanGalatEmailKe dan hitungGalatEmail; diurai ketat).
 *    Hasil lain apa pun (sukses, gangguan sementara, dilewati, perlu tindakan, sirkuit) dan tombol "Kirim ulang email" menimpa
 *    pesan itu, sehingga rangkaian terputus sendiri. email_percobaan dikembalikan (galat program bukan percobaan kirim), jadi
 *    batas MAKS_PERCOBAAN untuk kegagalan SMTP/PDF tidak tercemar.
 *  - Galat INFRASTRUKTUR (database putus, deadlock; FmsGalatInfrastruktur dan AuditLog::mematikanTransaksi) menghentikan
 *    putaran dan baris dilepas tanpa dihitung. Bila pencatatan galat itu sendiri gagal, putaran juga berhenti.
 *
 * PRIVASI: log dan riwayat hanya memuat uuid pesanan, jenis dokumen, status HTTP, request id, durasi, ukuran, dan sha256.
 * Tidak pernah alamat email, nama, isi PDF, ataupun pesan galat SMTP (pesan itu dapat memuat alamat penerima).
 */
final class FmsPengirimEmail
{
    /** Lama lease klaim (menit): di atas batas waktu PDF (30 dtk) ditambah satu pengiriman SMTP, cukup pendek untuk pemulihan. */
    public const LEASE_MENIT = 5;

    /** Setelah sekian percobaan gagal, status_email menjadi NEEDS_ADMIN (dengan backoff 1m, 5m, 15m, 1j, 6j... sekitar 1 hari). */
    public const MAKS_PERCOBAAN = 8;

    public function __construct(
        private FmsKonfigurasi $konfigurasi,
        private FmsBackoff $backoff,
        private FmsSirkuit $sirkuit,
        private FmsPraCek $praCek,
        private FmsOutboxPenulis $penulis,
    ) {}

    /**
     * Satu putaran: kirim paling banyak $limit email yang jatuh tempo dalam $anggaranDetik. Berhenti lebih awal bila fitur
     * atau sakelar email mati, sirkuit terbuka, anggaran waktu habis, terjadi galat infrastruktur, atau sudah
     * MAKS_GALAT_PER_PUTARAN galat program dalam putaran ini. Galat program pada satu baris selebihnya tidak menghentikan putaran.
     */
    public function jalankan(int $limit, int $anggaranDetik, ?FmsClient $klien = null): FmsRingkasan
    {
        $ringkasan = new FmsRingkasan;

        if (! $this->konfigurasi->aktif()) {
            $ringkasan->berhenti = FmsRingkasan::BERHENTI_NONAKTIF;

            return $ringkasan;
        }

        if (! $this->konfigurasi->emailDiaktifkan()) {
            $ringkasan->berhenti = FmsRingkasan::BERHENTI_EMAIL_MATI;

            return $ringkasan;
        }

        if ($this->tahanKarenaSirkuit($ringkasan)) {
            return $ringkasan;
        }

        $klien ??= FmsClient::dariKonfigurasi($this->konfigurasi);
        $batas = Carbon::now()->addSeconds(max(1, $anggaranDetik));
        $galatProgram = 0;

        foreach ($this->kandidat(max(1, $limit)) as $id) {
            if (Carbon::now()->greaterThanOrEqualTo($batas)) {
                $ringkasan->berhenti = FmsRingkasan::BERHENTI_ANGGARAN;
                break;
            }

            if ($this->tahanKarenaSirkuit($ringkasan)) {
                break;
            }

            if (! $this->penulis->klaimEmail($id, Carbon::now(), self::LEASE_MENIT)) {
                $ringkasan->tambah('dilewati');

                continue;
            }

            $baris = FmsOutbox::query()->find($id);

            if ($baris === null) {
                continue;
            }

            $ringkasan->tambah('diklaim');

            try {
                if (! $this->proses($baris, $klien, $ringkasan)) {
                    break;
                }
            } catch (Throwable $e) {
                $ringkasan->tambah('galat');

                if (! $this->tanganiGalat($baris, $e, $ringkasan)) {
                    $ringkasan->berhenti = FmsRingkasan::BERHENTI_GALAT;
                    break;
                }

                if (++$galatProgram >= FmsAlasan::MAKS_GALAT_PER_PUTARAN) {
                    $ringkasan->berhenti = FmsRingkasan::BERHENTI_GALAT;
                    $this->laporkanBatasPutaran($galatProgram);
                    break;
                }
            }
        }

        return $ringkasan;
    }

    /** Id baris yang jatuh tempo, yang paling lama menunggu lebih dulu. */
    private function kandidat(int $limit): array
    {
        return FmsOutbox::query()
            ->emailJatuhTempo(Carbon::now())
            ->orderBy('email_next_attempt_at')
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id')
            ->all();
    }

    /**
     * Kerjakan satu baris yang sudah diklaim. Mengembalikan false bila seluruh putaran harus berhenti (sirkuit terbuka).
     */
    private function proses(FmsOutbox $baris, FmsClient $klien, FmsRingkasan $ringkasan): bool
    {
        // Syarat tulis hasil: baris masih milik klaim ini (status SENDING dan nilai email_percobaan saat klaim).
        $milik = ['status_email' => FmsOutbox::SENDING, 'email_percobaan' => $baris->email_percobaan];

        $alasan = $this->praCek->alasanTidakDikirim($baris);

        if ($alasan !== null) {
            $this->lewati($baris, $milik, 'Email tidak dikirim: '.FmsAlasan::pesan($alasan), $ringkasan);

            return true;
        }

        $pesanan = PesanProgram::withTrashed()->with(['program', 'schedule'])->find($baris->pesan_program_id);
        $buku = PembayaranPesanan::query()->find($baris->pembayaran_pesanan_id);

        if ($pesanan === null || $buku === null) {
            $this->perluAdmin($baris, $milik, 'Pesanan atau pembayaran sumber tidak ditemukan; email tidak dapat disusun.', $ringkasan);

            return true;
        }

        $alamat = FmsPayloadBuilder::normalkanEmail((string) $pesanan->email);

        if ($alamat === null) {
            $this->perluAdmin($baris, $milik, 'Email peserta kosong atau tidak sah, jadi email tidak dikirim. Perbaiki email peserta (super-admin), lalu pilih "Kirim ulang email".', $ringkasan);

            return true;
        }

        $hasil = $klien->ambilPdf((string) $baris->order_uuid);
        $respons = $hasil->respons;

        $bukaSirkuit = FmsSirkuit::sebabDariRespons($respons);

        if ($this->sirkuit->catatKoneksi($respons->jaringanGagal) && $bukaSirkuit === null) {
            $bukaSirkuit = 'KONEKSI_GAGAL_BERUNTUN';
        }

        if ($bukaSirkuit !== null) {
            return $this->tundaKarenaSirkuit($baris, $milik, $respons, $bukaSirkuit, $ringkasan);
        }

        if (! $hasil->berhasil()) {
            $this->penulis->catatRiwayat($baris, FmsOutboxPercobaan::TIPE_PDF, $respons, 'PDF gagal: '.($hasil->galat ?? '?').($respons->status > 0 ? ' (HTTP '.$respons->status.')' : ''));
            $this->gagalSementara($baris, $milik, $this->pesanPdf($hasil), $respons->retryAfter, $ringkasan);

            return true;
        }

        $pdf = $hasil->pdf;
        $this->penulis->catatRiwayat($baris, FmsOutboxPercobaan::TIPE_PDF, $respons, 'PDF diterima: '.$pdf->jenisDokumen.', '.$pdf->ukuran().' byte');

        try {
            $isi = FmsEmailIsi::dari($pesanan, $buku, $pdf, $baris->fms_invoice_number);
            Mail::to($alamat)->send(new InvoicePesertaMail($isi, $pdf));
        } catch (RfcComplianceException) {
            // Alamat lolos aturan FMS tetapi ditolak aturan RFC pengirim email: permanen, bukan gangguan sementara.
            $this->perluAdmin($baris, $milik, 'Alamat email peserta ditolak pengirim email (format tidak memenuhi standar). Perbaiki email peserta, lalu pilih "Kirim ulang email".', $ringkasan);

            return true;
        } catch (Throwable $e) {
            // Pesan galat transport SMTP dapat memuat alamat penerima: hanya nama kelasnya yang dicatat.
            Log::warning('FMS: email invoice gagal dikirim; akan dicoba lagi.', [
                'order_uuid' => (string) $baris->order_uuid,
                'exception' => $e::class,
            ]);
            $this->penulis->catatRiwayat($baris, FmsOutboxPercobaan::TIPE_EMAIL, null, 'Email gagal dikirim ('.class_basename($e).')');
            $this->gagalSementara($baris, $milik, 'Pengiriman email gagal ('.class_basename($e).').', null, $ringkasan);

            return true;
        }

        $berhasil = $this->penulis->ubahBila($baris->getKey(), $milik, [
            'status_email' => FmsOutbox::SENT,
            'email_sent_at' => Carbon::now(),
            'email_dokumen' => $pdf->jenisDokumen,
            'email_next_attempt_at' => null,
            'email_locked_until' => null,
            'email_pesan_terakhir' => null,
        ]);

        $this->penulis->catatRiwayat(
            $baris,
            FmsOutboxPercobaan::TIPE_EMAIL,
            null,
            'Email terkirim: '.$pdf->jenisDokumen.($pdf->nomorInvoice !== null ? ' '.$pdf->nomorInvoice : '').'; '.$pdf->ukuran().' byte; sha256 '.$pdf->sha256,
        );

        Log::info('FMS: email invoice terkirim ke peserta.', [
            'order_uuid' => (string) $baris->order_uuid,
            'dokumen' => $pdf->jenisDokumen,
            'request_id' => $respons->requestId,
        ]);

        if ($berhasil) {
            $ringkasan->tambah('terkirim');
        } else {
            // Lease sudah diambil proses lain selagi email dikirim: mungkin ganda (at-least-once), dilaporkan.
            $ringkasan->tambah('dibuang');
            Log::warning('FMS: email sudah terkirim tetapi klaim baris sudah diambil proses lain; kemungkinan email ganda.', ['order_uuid' => (string) $baris->order_uuid]);
        }

        return true;
    }

    /** Pesan untuk admin dari hasil PDF yang gagal (tanpa pesan bebas dari FMS). */
    private function pesanPdf(FmsPdfHasil $hasil): string
    {
        return match ($hasil->galat) {
            FmsPdfHasil::BELUM_ADA => 'Dokumen belum tersedia di FMS (HTTP 404); dicoba lagi otomatis.',
            FmsPdfHasil::RUSAK => 'PDF dari FMS tidak lolos verifikasi ('.$hasil->detail.'); dicoba lagi otomatis.',
            default => 'PDF belum dapat diambil dari FMS ('.($hasil->respons->jaringanGagal ? 'tidak ada jawaban' : 'HTTP '.$hasil->respons->status).'); dicoba lagi otomatis.',
        };
    }

    /**
     * Gangguan sementara: jadwalkan ulang dengan backoff (tidak lebih cepat dari Retry-After), atau NEEDS_ADMIN bila sudah
     * MAKS_PERCOBAAN kali. Hanya kolom email_* yang berubah.
     *
     * @param  array<string, mixed>  $milik
     */
    private function gagalSementara(FmsOutbox $baris, array $milik, string $pesan, ?int $retryAfter, FmsRingkasan $ringkasan): void
    {
        if ($baris->email_percobaan >= self::MAKS_PERCOBAAN) {
            $this->perluAdmin($baris, $milik, mb_substr($pesan, 0, 300).' Pengiriman otomatis dihentikan setelah '.self::MAKS_PERCOBAAN.' percobaan.', $ringkasan);

            return;
        }

        $jadwal = Carbon::now()->addSeconds($this->backoff->jeda(max(1, $baris->email_percobaan), $retryAfter));

        $berhasil = $this->penulis->ubahBila($baris->getKey(), $milik, [
            'status_email' => FmsOutbox::FAILED_RETRYABLE,
            'email_pesan_terakhir' => mb_substr($pesan, 0, 500),
            'email_next_attempt_at' => $jadwal,
            'email_locked_until' => null,
        ]);

        $ringkasan->tambah($berhasil ? 'dicoba_lagi' : 'dibuang');
    }

    /**
     * Sirkuit terbuka saat mengambil PDF: baris dijadwalkan ulang SETELAH sirkuit tertutup dan percobaannya dikembalikan
     * (kegagalan tingkat sistem bukan salah baris ini). Putaran berhenti.
     *
     * @param  array<string, mixed>  $milik
     */
    private function tundaKarenaSirkuit(FmsOutbox $baris, array $milik, FmsResponse $respons, string $sebab, FmsRingkasan $ringkasan): bool
    {
        $sampai = $this->sirkuit->buka($sebab, $respons->retryAfter);

        Log::warning('FMS: sakelar sirkuit dibuka saat mengambil PDF untuk email; pengiriman email dihentikan sementara.', [
            'sebab' => $sebab,
            'http' => $respons->status,
            'request_id' => $respons->requestId,
            'ditutup_pada' => $sampai->toIso8601String(),
        ]);

        $this->penulis->catatRiwayat($baris, FmsOutboxPercobaan::TIPE_PDF, $respons, 'PDF tidak dapat diambil: '.$sebab);

        $berhasil = $this->penulis->ubahBila($baris->getKey(), $milik, [
            'status_email' => FmsOutbox::FAILED_RETRYABLE,
            'email_percobaan' => max(0, $baris->email_percobaan - 1),
            'email_pesan_terakhir' => mb_substr(FmsAlasan::pesan($sebab), 0, 500),
            'email_next_attempt_at' => Carbon::instance($sampai),
            'email_locked_until' => null,
        ]);

        $ringkasan->tambah($berhasil ? 'ditunda_sirkuit' : 'dibuang');
        $ringkasan->berhenti = FmsRingkasan::BERHENTI_SIRKUIT;
        $ringkasan->sirkuitSampai = $sampai->toIso8601String();

        return false;
    }

    /**
     * Email sengaja tidak dikirim (pembayaran sumber sudah dibatalkan atau dikembalikan penuh): DILEWATI. Admin masih dapat
     * memakai "Kirim ulang email" bila ternyata perlu.
     *
     * @param  array<string, mixed>  $milik
     */
    private function lewati(FmsOutbox $baris, array $milik, string $pesan, FmsRingkasan $ringkasan): void
    {
        $berhasil = $this->penulis->ubahBila($baris->getKey(), $milik, [
            'status_email' => FmsOutbox::EMAIL_DILEWATI,
            'email_pesan_terakhir' => mb_substr($pesan, 0, 500),
            'email_next_attempt_at' => null,
            'email_locked_until' => null,
        ]);

        $ringkasan->tambah($berhasil ? 'dilewati_sengaja' : 'dibuang');
    }

    /**
     * Berhenti sampai admin bertindak (NEEDS_ADMIN): alamat tidak sah, data sumber hilang, atau percobaan habis. status_sinkron
     * tidak disentuh.
     *
     * @param  array<string, mixed>  $milik
     */
    private function perluAdmin(FmsOutbox $baris, array $milik, string $pesan, FmsRingkasan $ringkasan): void
    {
        $berhasil = $this->penulis->ubahBila($baris->getKey(), $milik, [
            'status_email' => FmsOutbox::NEEDS_ADMIN,
            'email_pesan_terakhir' => mb_substr($pesan, 0, 500),
            'email_next_attempt_at' => null,
            'email_locked_until' => null,
        ]);

        if ($berhasil) {
            $ringkasan->tambah('perlu_admin');
            Log::warning('FMS: email peserta perlu tindakan admin; pengiriman otomatis berhenti.', ['order_uuid' => (string) $baris->order_uuid]);
        } else {
            $ringkasan->tambah('dibuang');
        }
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

    /**
     * Galat tak terduga di tengah satu baris. Mengembalikan true bila putaran boleh lanjut ke baris berikutnya (galat
     * program: sudah dihitung pada baris ini), false bila harus berhenti (galat infrastruktur, atau pencatatan galat itu
     * sendiri gagal sehingga database patut dicurigai). Tidak pernah melempar dan tidak pernah mencatat pesan pengecualian
     * (dapat memuat alamat penerima atau nilai bind).
     */
    private function tanganiGalat(FmsOutbox $baris, Throwable $e, FmsRingkasan $ringkasan): bool
    {
        $infrastruktur = FmsGalatInfrastruktur::menghentikanPutaran($e);
        $galatKe = 0;
        $lanjut = ! $infrastruktur;

        try {
            if ($infrastruktur) {
                $this->lepaskanTanpaHitung($baris);
            } else {
                $galatKe = $this->hitungGalatProgram($baris, $ringkasan);
            }
        } catch (Throwable) {
            // Mencatat saja gagal: database sendiri bermasalah. Baris tetap SENDING dan dipulihkan setelah lease habis.
            $lanjut = false;
        }

        $pesan = match (true) {
            $infrastruktur => 'FMS: galat infrastruktur saat mengirim satu email; putaran dihentikan, baris tidak dihitung sebagai galat program.',
            ! $lanjut => 'FMS: galat program saat mengirim satu email, dan pencatatan galat itu gagal; putaran dihentikan.',
            $galatKe >= FmsAlasan::MAKS_GALAT_PROGRAM => 'FMS: galat program beruntun pada satu email mencapai batas; email perlu tindakan admin, putaran dilanjutkan.',
            default => 'FMS: galat program saat mengirim satu email; putaran dilanjutkan ke baris berikutnya.',
        };

        try {
            Log::error($pesan, [
                'order_uuid' => (string) $baris->order_uuid,
                'exception' => $e::class,
                'galat_beruntun' => $galatKe,
            ]);
        } catch (Throwable) {
            // Tidak ada lagi tempat melapor.
        }

        return $lanjut;
    }

    /**
     * Galat program pada satu email: tambahkan hitungan beruntun (dibaca dari penanda di awal email_pesan_terakhir saat
     * klaim, lihat FmsAlasan::hitungGalatEmail). Di bawah batas: FAILED_RETRYABLE dengan penanda GALAT_PROGRAM_<n>, dicoba lagi
     * lima menit kemudian. Pada batas: NEEDS_ADMIN dengan teks akhir, lease dilepas, tanpa jadwal. email_percobaan dikembalikan
     * ke nilai sebelum klaim. Ditulis dengan syarat yang sama dengan hasil lain (SENDING dan nilai email_percobaan saat klaim):
     * bila lease sudah diambil proses lain, tidak ada yang berubah. Hanya kolom email_* yang berubah (status_sinkron tidak
     * disentuh). Mengembalikan galat beruntun ke-n (0 bila penulisan dibuang karena klaim sudah milik proses lain).
     */
    private function hitungGalatProgram(FmsOutbox $baris, FmsRingkasan $ringkasan): int
    {
        $ke = FmsAlasan::hitungGalatEmail($baris->email_pesan_terakhir) + 1;
        $habis = $ke >= FmsAlasan::MAKS_GALAT_PROGRAM;
        $milik = ['status_email' => FmsOutbox::SENDING, 'email_percobaan' => $baris->email_percobaan];

        $kolom = [
            'email_percobaan' => max(0, $baris->email_percobaan - 1),
            'email_locked_until' => null,
        ];

        if ($habis) {
            $kolom += [
                'status_email' => FmsOutbox::NEEDS_ADMIN,
                'email_pesan_terakhir' => mb_substr(FmsAlasan::PESAN_GALAT_PROGRAM_EMAIL, 0, 500),
                'email_next_attempt_at' => null,
            ];
        } else {
            $kolom += [
                'status_email' => FmsOutbox::FAILED_RETRYABLE,
                'email_pesan_terakhir' => mb_substr(FmsAlasan::pesanGalatEmailKe($ke), 0, 500),
                'email_next_attempt_at' => Carbon::now()->addMinutes(FmsAlasan::JEDA_GALAT_PROGRAM_MENIT),
            ];
        }

        if (! $this->penulis->ubahBila($baris->getKey(), $milik, $kolom)) {
            return 0;
        }

        if ($habis) {
            $ringkasan->tambah('perlu_admin');
        }

        return $ke;
    }

    /**
     * Galat infrastruktur: lepaskan klaim tanpa menghitung. email_percobaan dikembalikan dan lease dilepas, status_email tetap
     * SENDING; baris SENDING tanpa lease langsung jatuh tempo lagi (FmsOutbox::scopeEmailJatuhTempo), jadi putaran berikutnya
     * mencobanya segera. Penanda galat program tidak disentuh. Bila database memang mati, penulisan ini ikut gagal dan baris
     * dipulihkan oleh habisnya lease (LEASE_MENIT).
     */
    private function lepaskanTanpaHitung(FmsOutbox $baris): void
    {
        $this->penulis->ubahBila($baris->getKey(), ['status_email' => FmsOutbox::SENDING, 'email_percobaan' => $baris->email_percobaan], [
            'email_percobaan' => max(0, $baris->email_percobaan - 1),
            'email_locked_until' => null,
        ]);
    }

    /** Satu peringatan saat putaran dihentikan oleh batas galat program per putaran (tanpa data baris). */
    private function laporkanBatasPutaran(int $jumlah): void
    {
        try {
            Log::warning('FMS: putaran kirim-email dihentikan karena galat program berulang dalam satu putaran; baris sisanya menunggu putaran berikutnya.', [
                'galat_program' => $jumlah,
            ]);
        } catch (Throwable) {
            // Tidak ada lagi tempat melapor.
        }
    }
}
