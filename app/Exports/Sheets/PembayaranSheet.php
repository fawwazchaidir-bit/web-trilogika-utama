<?php

namespace App\Exports\Sheets;

use App\Models\PembayaranPesanan;
use App\Support\AmankanSelExcel;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithTitle;

/**
 * Sheet "Pembayaran": satu baris per pembayaran (DP, pelunasan, penuh, refund), untuk rekap keuangan bulanan. Filter
 * tanggal memakai dibayar_at (kapan uang diterima), BUKAN tanggal pesanan dibuat, sama dengan dasar omzet di dashboard.
 *
 * Semua baris ikut, termasuk yang di-void (kolom Status "Dibatalkan" beserta alasannya) dan pembayaran pesanan yang
 * sudah di-soft-delete; kolom "Nilai Omzet" bernilai bertanda (refund negatif, void 0), jadi menjumlahkannya menghasilkan
 * angka yang sama dengan kartu Omzet di dashboard untuk rentang yang sama.
 *
 * WithStrictNullComparison: angka 0 (Nilai Omzet pembayaran yang di-void, Biaya Layanan tanpa biaya) harus tertulis sebagai 0,
 * bukan sel kosong; perilaku bawaan maatwebsite menyamakan 0 dengan kosong.
 *
 * Dibaca per potongan dengan relasi di-eager-load (pesanan, program, pencatat): tanpa N+1 dan tanpa memuat semua baris.
 */
class PembayaranSheet implements FromQuery, WithHeadings, WithMapping, WithStrictNullComparison, WithTitle
{
    public const HEADINGS = [
        'Order ID',
        'Order ID Midtrans',
        'Nama',
        'Program',
        'Jenis',
        'Nominal',
        'Biaya Layanan',
        'Metode',
        'Sumber',
        'Tanggal Bayar',
        'No Kwitansi',
        'Dicatat Oleh',
        'Status',
        'Alasan Batal',
        'Perlu Rekonsiliasi',
        'Nilai Omzet',
    ];

    public function __construct(protected $startDate, protected $endDate) {}

    public function title(): string
    {
        return 'Pembayaran';
    }

    public function query(): Builder
    {
        return PembayaranPesanan::query()
            ->with(['pesanan:id,order_id,nama,id_program', 'pesanan.program:id,title', 'pencatat:id,name'])
            ->whereBetween('dibayar_at', [
                Carbon::parse($this->startDate)->startOfDay(),
                Carbon::parse($this->endDate)->endOfDay(),
            ])
            ->orderBy('dibayar_at')
            ->orderBy('id');
    }

    public function headings(): array
    {
        return self::HEADINGS;
    }

    /** @return list<mixed> */
    public function map($row): array
    {
        return array_values(AmankanSelExcel::baris($this->baris($row)));
    }

    /** @return array<string, mixed> */
    public function baris(PembayaranPesanan $b): array
    {
        return [
            'order_id' => $b->pesanan?->order_id,
            'order_id_midtrans' => $b->midtrans_order_id,
            'nama' => $b->pesanan?->nama,
            'program' => $b->pesanan?->program?->title ?? '-',
            'jenis' => $b->jenis,
            'nominal' => (int) $b->nominal,
            'biaya_layanan' => (int) $b->admin_fee,
            'metode' => $b->metode,
            'sumber' => $b->sumber,
            'tanggal_bayar' => $b->dibayar_at,
            'no_kwitansi' => $b->no_kwitansi,
            'dicatat_oleh' => $b->pencatat?->name,
            'status' => $b->isVoid() ? 'Dibatalkan' : 'Berlaku',
            'alasan_batal' => $b->alasan_batal,
            // Sama dengan daftar di halaman rekonsiliasi (PembayaranPesanan::menungguRekonsiliasi): baris void tidak dihitung
            'perlu_rekonsiliasi' => $b->perlu_rekonsiliasi && ! $b->isVoid() ? 'Ya' : 'Tidak',
            'nilai_omzet' => $b->isVoid() ? 0 : $b->nilai_bersih,
        ];
    }
}
