<?php

namespace App\Services\Fms;

/**
 * Hitungan hasil satu putaran command FMS (kirim, periksa status, pencocokan, prune) untuk keluaran satu baris dan untuk
 * tes. Hanya angka dan satu penanda "berhenti karena": tidak memuat data pesanan atau peserta.
 */
final class FmsRingkasan
{
    /** Sebab putaran berhenti sebelum selesai (nilai $berhenti). */
    public const BERHENTI_NONAKTIF = 'nonaktif';

    /** Sakelar email (FMS_EMAIL_ENABLED) mati: pengirim email berhenti sebelum menyentuh apa pun. */
    public const BERHENTI_EMAIL_MATI = 'email_mati';

    public const BERHENTI_SIRKUIT = 'sirkuit';

    public const BERHENTI_ANGGARAN = 'anggaran';

    public const BERHENTI_GALAT = 'galat';

    /** @var array<string, int> */
    private array $hitung = [];

    public ?string $berhenti = null;

    /** Waktu sirkuit terbuka kembali ditutup (diisi saat berhenti karena sirkuit), format ISO. */
    public ?string $sirkuitSampai = null;

    public function tambah(string $kunci, int $jumlah = 1): void
    {
        $this->hitung[$kunci] = ($this->hitung[$kunci] ?? 0) + $jumlah;
    }

    public function dapat(string $kunci): int
    {
        return $this->hitung[$kunci] ?? 0;
    }

    /** @return array<string, int> */
    public function semua(): array
    {
        return $this->hitung;
    }

    /** Satu baris untuk keluaran command. */
    public function teks(string $judul): string
    {
        $bagian = [];

        foreach ($this->hitung as $kunci => $jumlah) {
            $bagian[] = $kunci.'='.$jumlah;
        }

        $baris = $judul.': '.($bagian === [] ? 'tidak ada pekerjaan' : implode(', ', $bagian));

        if ($this->berhenti !== null) {
            $baris .= ' (berhenti: '.$this->berhenti.($this->sirkuitSampai !== null ? ' sampai '.$this->sirkuitSampai : '').')';
        }

        return $baris;
    }
}
