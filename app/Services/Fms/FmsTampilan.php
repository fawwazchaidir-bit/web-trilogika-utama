<?php

namespace App\Services\Fms;

use App\Models\FmsOutbox;
use App\Models\PesanProgram;
use Illuminate\Support\Str;

/**
 * Bahan tampilan sinkron FMS di halaman admin: apakah UI FMS terlihat, label dan warna lencana, dan lencana kolom "FMS" di
 * daftar pendaftar. Hanya membaca dan menyusun teks; tidak pernah menulis.
 *
 * KETERLIHATAN: UI FMS di daftar pendaftar (kolom, filter), sidebar, dan halaman "Sinkron FMS" hanya muncul bila sakelar
 * FMS_ENABLED menyala dan tabel outbox sudah ada. Dengan bawaan (mati) halaman admin tampil persis seperti sebelum
 * integrasi ada dan tidak menjalankan satu query tambahan pun. Panel di detail pesanan lebih longgar: tampil juga bila
 * pesanan itu punya baris outbox walau sakelar sudah dimatikan (lihat FmsPanel), supaya riwayatnya tidak hilang dari mata.
 *
 * Semua keluaran HTML di sini berisi hanya teks dari konstanta dan kode alasan yang sudah dibersihkan (A-Z0-9_), dan tetap
 * di-escape dengan e(): tidak ada isian pengguna yang masuk ke HTML mentah (nama, email, dan alasan bebas tidak dipakai).
 */
final class FmsTampilan
{
    /** @var array<string, array{0: string, 1: string}> status sinkron => [label, kelas lencana] */
    public const SINKRON = [
        FmsOutbox::PENDING => ['Menunggu kirim', 'bg-secondary'],
        FmsOutbox::SENDING => ['Sedang dikirim', 'bg-info text-dark'],
        FmsOutbox::SENT => ['Invoice terbit', 'bg-success'],
        FmsOutbox::FAILED_RETRYABLE => ['Mencoba lagi', 'bg-warning text-dark'],
        FmsOutbox::NEEDS_ADMIN => ['Perlu tindakan', 'bg-danger'],
        FmsOutbox::IGNORED => ['Diabaikan', 'text-bg-light border'],
        FmsOutbox::DISMISSED => ['Ditangani manual', 'bg-light-primary text-primary border border-primary'],
    ];

    /** @var array<string, array{0: string, 1: string}> status email => [label, kelas lencana] */
    public const EMAIL = [
        FmsOutbox::PENDING => ['Email menunggu kirim', 'bg-secondary'],
        FmsOutbox::SENDING => ['Email sedang dikirim', 'bg-info text-dark'],
        FmsOutbox::SENT => ['Email terkirim', 'bg-success'],
        FmsOutbox::FAILED_RETRYABLE => ['Email mencoba lagi', 'bg-warning text-dark'],
        FmsOutbox::NEEDS_ADMIN => ['Email perlu tindakan', 'bg-danger'],
        FmsOutbox::EMAIL_DILEWATI => ['Email tidak dikirim', 'text-bg-light border'],
    ];

    /** Nilai filter daftar pendaftar (?fms=) => label pilihan. */
    public const FILTER = [
        'perlu_tindakan' => 'Perlu tindakan',
        'mencoba_lagi' => 'Mencoba lagi',
        'menunggu' => 'Menunggu kirim',
        'terkirim' => 'Invoice terbit',
    ];

    /**
     * Apakah UI FMS daftar (kolom, filter, menu sidebar) tampil? Sakelar nyala DAN tabel ada. Nol query bila sakelar mati.
     */
    public static function terlihat(): bool
    {
        return (new FmsKonfigurasi)->diaktifkan() && FmsOutbox::tabelAda();
    }

    /** @return array{0: string, 1: string} [label, kelas] */
    public static function sinkron(?string $status): array
    {
        return self::SINKRON[$status] ?? [(string) $status, 'text-bg-light border'];
    }

    /** @return array{0: string, 1: string}|null [label, kelas]; null bila email belum relevan (status kosong) */
    public static function email(?string $status): ?array
    {
        return $status === null ? null : (self::EMAIL[$status] ?? [$status, 'text-bg-light border']);
    }

    /** Kalimat siapa yang dapat memperbaiki sebuah alasan (FmsAlasan::PERBAIKI_*), untuk panel admin. */
    public static function siapaMemperbaiki(?string $perbaikan): string
    {
        return match ($perbaikan) {
            FmsAlasan::PERBAIKI_FMS => 'Finance atau Administrator di FMS (lalu "Proses ulang")',
            FmsAlasan::PERBAIKI_WEB => 'admin web (data pesanan atau buku pembayaran)',
            FmsAlasan::PERBAIKI_WEB_ATAU_FMS => 'admin web atau Finance, sesuai keadaannya',
            FmsAlasan::PERBAIKI_MANUAL => 'Finance, di luar jalur otomatis',
            default => 'pengembang (sertakan X-Request-Id)',
        };
    }

    /** Lencana HTML satu status (label dan kelas dari konstanta; aman sebagai HTML mentah). */
    public static function lencana(string $label, string $kelas, ?string $judul = null): string
    {
        return '<span class="badge '.e($kelas).'"'.($judul !== null && $judul !== '' ? ' title="'.e($judul).'"' : '').'>'.e($label).'</span>';
    }

    /**
     * Lencana kolom "FMS" di daftar pendaftar untuk satu pesanan (satu baris outbox pada praktiknya; bila lebih, yang paling
     * mendesak yang tampil). Pesanan tanpa baris outbox (gratis, manual, sebelum go-live) menampilkan "-". Lencana menaut ke
     * panel FMS di halaman detail. Relasi fmsOutbox HARUS sudah di-eager-load oleh pemanggil.
     */
    public static function lencanaDaftar(PesanProgram $pesanan): string
    {
        $baris = $pesanan->relationLoaded('fmsOutbox') ? $pesanan->fmsOutbox : collect();

        if ($baris->isEmpty()) {
            return '<span class="text-muted">-</span>';
        }

        $terpilih = $baris->sortBy(fn (FmsOutbox $b) => self::prioritas($b))->first();
        $emailMacet = $terpilih->status_sinkron === FmsOutbox::SENT && $terpilih->status_email === FmsOutbox::NEEDS_ADMIN;

        if ($emailMacet) {
            [$label, $kelas] = self::SINKRON[FmsOutbox::NEEDS_ADMIN];
            $judul = 'Invoice sudah tercatat di FMS, tetapi email ke peserta belum terkirim.';
        } else {
            [$label, $kelas] = self::sinkron($terpilih->status_sinkron);
            $judul = in_array($terpilih->status_sinkron, [FmsOutbox::NEEDS_ADMIN, FmsOutbox::FAILED_RETRYABLE, FmsOutbox::IGNORED], true) && $terpilih->alasan !== null
                ? Str::limit(FmsAlasan::pesan($terpilih->alasan), 180)
                : null;
        }

        return '<a href="'.e(route('admin.pesan-program.show', $pesanan->getKey()).'#panel-fms').'" class="text-decoration-none">'.self::lencana($label, $kelas, $judul).'</a>';
    }

    /** Urutan mendesak: makin kecil makin utama (perlu tindakan, mencoba lagi, menunggu, terbit, diabaikan, ditangani manual). */
    private static function prioritas(FmsOutbox $baris): int
    {
        if ($baris->status_sinkron === FmsOutbox::SENT && $baris->status_email === FmsOutbox::NEEDS_ADMIN) {
            return 0;
        }

        return match ($baris->status_sinkron) {
            FmsOutbox::NEEDS_ADMIN => 0,
            FmsOutbox::FAILED_RETRYABLE => 1,
            FmsOutbox::PENDING, FmsOutbox::SENDING => 2,
            FmsOutbox::SENT => 3,
            FmsOutbox::IGNORED => 4,
            default => 5,
        };
    }
}
