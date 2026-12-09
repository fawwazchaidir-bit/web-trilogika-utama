<?php

namespace App\Exports;

use App\Exports\Sheets\PembayaranSheet;
use App\Exports\Sheets\PendaftarSheet;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/**
 * Ekspor pendaftar (tombol Export di daftar PBK dan webinar). Satu berkas dengan dua sheet:
 *  - "Pendaftar"  : pesanan yang dibuat pada rentang tanggal (kolom lama + ringkasan pembayaran di ujung);
 *  - "Pembayaran" : satu baris per pembayaran yang DITERIMA pada rentang tanggal (dibayar_at), untuk rekap keuangan.
 *
 * Kelas ini tetap menjadi objek yang diunduh (kontrak lama: Excel::download(new PesanProgramExport(...))). collection()
 * dan headings() dipertahankan untuk pembaca sheet Pendaftar (tes dan skrip lama); penulisan berkas memakai sheets().
 */
class PesanProgramExport implements WithMultipleSheets
{
    protected $startDate;

    protected $endDate;

    public function __construct($startDate, $endDate)
    {
        $this->startDate = $startDate;
        $this->endDate = $endDate;
    }

    /** @return array<int, object> */
    public function sheets(): array
    {
        return [
            $this->sheetPendaftar(),
            new PembayaranSheet($this->startDate, $this->endDate),
        ];
    }

    public function sheetPendaftar(): PendaftarSheet
    {
        return new PendaftarSheet($this->startDate, $this->endDate);
    }

    /** Baris sheet Pendaftar sebagai array berkunci. */
    public function collection(): Collection
    {
        return $this->sheetPendaftar()->collection();
    }

    /** Judul kolom sheet Pendaftar. */
    public function headings(): array
    {
        return PendaftarSheet::HEADINGS;
    }
}
